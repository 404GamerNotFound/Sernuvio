<?php
/**
 * nginx-Server-Block. Alle Werte sind vorher durch Hosting::isValidHostname()
 * beziehungsweise Hosting::isValidPath() geprüft und werden unverändert eingesetzt.
 *
 * @var string $marker
 * @var string $domain
 * @var string $serverNames
 * @var string $documentRoot
 * @var string $fpmSocket
 * @var bool $drupal
 * @var bool $ssl
 * @var int $httpPort
 * @var string $proxyHealthPath
 * @var string $sslCertificate
 * @var string $sslCertificateKey
 * @var bool $suspended
 * @var string $http2
 * @var bool $ipv6
 * @var string $logDir  leer = Protokolle bleiben beim Webserver
 * @var bool $waf  ModSecurity an; blockiert wird, wenn $wafRegeln die Datei des Blockmodus ist
 * @var bool $wafAus  ModSecurity ausdrücklich aus
 * @var string $wafRegeln  Regeldatei von ModSecurity
 * @var list<array{path: string, realm: string, file: string, root: bool}> $protections
 * @var list<array{path: string, target: string, code: int}> $redirects
 * @var ?array{hosts: list<string>} $hotlink  null = Hotlink-Schutz aus
 * @var list<int> $errorPages  eigene Fehlerseiten, nur Codes mit vorhandener Datei
 * @var string $errorDir  Ordner der Fehlerseiten
 * @var int $nodePort  Node.js-Anwendung auf 127.0.0.1:<port>; 0 = keine
 * @var array{agents: string, ips: list<string>} $blocking  IP- und Bot-Sperre (BotBlocker)
 * @var array{serve: bool, noindex: bool} $robots  robots.txt aus dem Fehlerseiten-Ordner, X-Robots-Tag (RobotsTxt)
 * @var array{harden: bool, xmlrpc: bool} $wordpress  WordPress-Härtung (Core\WordPress)
 * @var array{enabled: bool, minutes: int, gen: int} $cache  Seiten-Cache von nginx (Core\PageCache)
 * @var ?array{host: string, domain: string, https: bool, cert: string, key: string, target: string} $preview  Vorschau ohne DNS (Core\SitePreview)
 * @var array{enabled: bool, ips: list<string>} $maintenance  Wartungsmodus: 503 für alle außer den gelisteten Adressen (Core\MaintenanceMode)
 */

// Ältere Aufrufer kennen die beiden Werte nicht: dann ohne Weitergabe und ohne Sperre
$nodePort ??= 0;
$blocking ??= ['agents' => '', 'ips' => []];
$robots ??= ['serve' => false, 'noindex' => false];
$wordpress ??= ['harden' => false, 'xmlrpc' => false];
$cache ??= ['enabled' => false, 'minutes' => 0, 'gen' => 0];
$preview ??= null;
$denied ??= ['paths' => '', 'in' => '', 'ext' => ''];
$maintenance ??= ['enabled' => false, 'ips' => []];
// Gecacht wird nur ohne Passwortschutz für die ganze Webseite: sonst teilten
// sich alle Angemeldeten eine Fassung, und das ist hier nicht gewollt.
$cacheAn = ($cache['enabled'] ?? false) && !$suspended
    && array_filter($protections, static fn (array $s): bool => $s['root']) === [];

// Jede nicht leere Zeile um eine Ebene einrücken
$indent = static fn (string $text, string $raum = '    '): string => implode("\n", array_map(
    static fn (string $line): string => $line === '' ? '' : $raum . $line,
    explode("\n", $text)
));

// Passwortschutz: '/' schützt die ganze Webseite und gehört deshalb in die
// vorhandenen Blöcke; jeder andere Pfad bekommt einen eigenen.
$rootAuth = '';
$extra = [];

foreach ($protections as $schutz) {
    if ($schutz['root']) {
        $rootAuth = "auth_basic \"{$schutz['realm']}\";\nauth_basic_user_file {$schutz['file']};";

        continue;
    }

    $extra[] = $schutz;
}

$securityHeaders ??= [];
// Alle add_header der Server-Phase. Eine location mit eigenem add_header erbt
// sie nicht — deshalb wiederholt der Seiten-Cache sie im PHP-Block (X-Cache).
$serverHeader = [];
if ($robots['noindex'] ?? false) {
    $serverHeader[] = 'add_header X-Robots-Tag "noindex, nofollow" always;';
}
foreach ($securityHeaders as $kopf) {
    $serverHeader[] = \Sernuvio\Core\SecurityHeaders::nginx($kopf);
}

// Die PHP-Behandlung wird mehrfach gebraucht: im Server-Block und in jedem
// geschützten Verzeichnis. Ein Präfix-Block (^~) gewinnt gegen den regulären
// Ausdruck — ohne eigene Kopie liefe PHP dort als Quelltext aus.
$proxyHttps = $proxyHealthPath === '' ? '' : 'fastcgi_param HTTPS $sernuvio_forwarded_https;';
$php = static function (string $auth = '') use ($fpmSocket, $indent, $proxyHttps, $cacheAn, $cache, $serverHeader): string {
    $zeilen = [
        'location ~ \.php$ {',
        '    try_files $uri =404;',
        '    fastcgi_split_path_info ^(.+\.php)(/.+)$;',
        '    fastcgi_pass unix:' . $fpmSocket . ';',
        '    fastcgi_index index.php;',
        '    include fastcgi_params;',
        '    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;',
        '    fastcgi_param PATH_INFO $fastcgi_path_info;',
    ];
    // Seiten-Cache nur im offenen PHP-Block, nicht in geschützten Verzeichnissen.
    // Die Generation im Schlüssel ist das Leeren: wird sie erhöht, trifft kein
    // alter Eintrag mehr, und die alten laufen über inactive aus.
    if ($cacheAn && $auth === '') {
        $zeilen[] = '    fastcgi_cache sernuvio;';
        $zeilen[] = '    fastcgi_cache_key "$scheme$request_method$host$request_uri:' . (int) $cache['gen'] . '";';
        $zeilen[] = '    fastcgi_cache_valid 200 301 302 ' . (int) $cache['minutes'] . 'm;';
        $zeilen[] = '    fastcgi_cache_bypass $sv_nocache;';
        $zeilen[] = '    fastcgi_no_cache $sv_nocache;';
        $zeilen[] = '    fastcgi_cache_use_stale error timeout updating http_500 http_503;';
        $zeilen[] = '    fastcgi_cache_lock on;';
        $zeilen[] = '    add_header X-Cache $upstream_cache_status;';
        foreach ($serverHeader as $kopf) {
            $zeilen[] = '    ' . $kopf;
        }
    }
    if ($proxyHttps !== '') {
        $zeilen[] = '    ' . $proxyHttps;
    }

    if ($auth !== '') {
        $zeilen[] = rtrim($indent($auth));
    }

    $zeilen[] = '}';

    return implode("\n", $zeilen);
};

// Der Rückfall auf index.php, ohne neue Zuordnung: was hier landet, bleibt
// in diesem Block und behält dessen Schutz.
$front = static function () use ($documentRoot, $fpmSocket, $proxyHttps): string {
    return implode("\n", array_filter([
        'fastcgi_pass unix:' . $fpmSocket . ';',
        'include fastcgi_params;',
        'fastcgi_param SCRIPT_FILENAME ' . $documentRoot . '/index.php;',
        'fastcgi_param SCRIPT_NAME /index.php;',
        $proxyHttps,
    ]));
};

// Der eigentliche Inhalt eines Server-Blocks, ohne Einrückung.
// Eigene Fehlerseiten. Die Orte sind intern: direkt aufrufen lassen sie sich nicht.
$fehlerseiten = static function () use ($errorPages, $errorDir): array {
    $zeilen = [];
    foreach ($errorPages as $code) {
        $zeilen[] = 'error_page ' . $code . ' /.sernuvio-errors/' . $code . '.html;';
    }
    foreach ($errorPages as $code) {
        $zeilen[] = '';
        $zeilen[] = 'location = /.sernuvio-errors/' . $code . '.html {';
        $zeilen[] = '    internal;';
        $zeilen[] = '    alias ' . $errorDir . '/' . $code . '.html;';
        $zeilen[] = '}';
    }

    return $zeilen;
};

// IP- und Bot-Sperre: in der Server-Phase, vor jedem location-Block. deny gilt
// für jede location, die keine eigenen allow/deny-Regeln hat.
$sperre = static function () use ($blocking): array {
    $zeilen = [];
    foreach ((array) ($blocking['ips'] ?? []) as $netz) {
        $zeilen[] = 'deny ' . $netz . ';';
    }
    if (($blocking['agents'] ?? '') !== '') {
        $zeilen[] = 'if ($http_user_agent ~* "' . $blocking['agents'] . '") { return 403; }';
    }

    return $zeilen;
};

// Wartungsmodus: alle außer den gelisteten Adressen bekommen die eigene
// Fehlerseite für den Code 503 (ErrorPageManager, hier schon angelegt, sobald
// eingeschaltet wird — siehe Core\MaintenanceMode::save()). "deny all" am Ende
// wirkt wie bei der IP-Sperre serverweit; eine erlaubte Adresse gewinnt, egal
// in welcher Reihenfolge die beiden Listen hier stehen. Ohne eigene 503-Seite
// bleibt nur "deny all" — Besucher sehen dann die eingebaute Fehlerseite von nginx.
$wartung = static function () use ($maintenance, $errorPages): array {
    if (!($maintenance['enabled'] ?? false)) {
        return [];
    }
    $zeilen = [];
    foreach ((array) ($maintenance['ips'] ?? []) as $netz) {
        $zeilen[] = 'allow ' . $netz . ';';
    }
    $zeilen[] = 'deny all;';
    if (in_array(503, $errorPages, true)) {
        $zeilen[] = 'error_page 403 =503 /.sernuvio-errors/503.html;';
    }

    return $zeilen;
};

// robots.txt und X-Robots-Tag. Die Datei liegt neben den Fehlerseiten; eine
// exakte location gewinnt gegen jede andere, auch vor einer Node.js-Anwendung.
// add_header in der Server-Phase: keine location setzt eigene, also erben alle.
$robotsZeilen = static function () use ($robots, $errorDir, $serverHeader): array {
    $zeilen = $serverHeader;
    if ($robots['serve'] ?? false) {
        $zeilen[] = '';
        $zeilen[] = 'location = /robots.txt {';
        $zeilen[] = '    alias ' . $errorDir . '/robots.txt;';
        $zeilen[] = '}';
    }
    // Einrichtung von Mailprogrammen (Core\MailSetup). Outlook fragt per POST, das nginx für Dateien ablehnt: daher error_page
    if ($robots['mail'] ?? false) {
        $zeilen[] = '';
        $zeilen[] = 'location = /.well-known/autoconfig/mail/config-v1.1.xml {';
        $zeilen[] = '    alias ' . $errorDir . '/mail-autoconfig.xml;';
        $zeilen[] = '}';
        foreach (['/autodiscover/autodiscover.xml', '/Autodiscover/Autodiscover.xml'] as $pfad) {
            $zeilen[] = 'location = ' . $pfad . ' {';
            $zeilen[] = '    error_page 405 =200 $uri;';
            $zeilen[] = '    alias ' . $errorDir . '/mail-autodiscover.xml;';
            $zeilen[] = '}';
        }
    }
    // Kalender und Kontakte der Postfächer (deploy/calendar.sh). Nur mit HTTPS: Geräte schicken das Kennwort jedes Mal mit
    if ($robots['dav'] ?? false) {
        array_push($zeilen, '', 'location ^~ /.well-known/dav/ {', '    proxy_pass http://127.0.0.1:5232/;', '    proxy_set_header Host $host;',
            '    proxy_set_header X-Script-Name /.well-known/dav;', '    client_max_body_size 20m;', '}');
        foreach (['caldav', 'carddav'] as $art) {
            array_push($zeilen, 'location = /.well-known/' . $art . ' {', '    return 301 /.well-known/dav/;', '}');
        }
    }

    return $zeilen;
};

// WordPress-Härtung, in der Server-Phase wie die Drupal-Regeln: so greift sie
// vor jeder Location, auch vor geschützten Verzeichnissen und der PHP-Regel.
$wpZeilen = static function () use ($wordpress, $denied): array {
    $zeilen = [];
    if ($denied['paths'] !== '') {
        $zeilen[] = 'if ($uri ~* ^/(?:' . $denied['paths'] . ')(?:/|$)) { return 404; }';
    }
    if ($denied['in'] !== '') {
        $zeilen[] = 'if ($uri ~* ^/(?:' . $denied['in'] . ')/.*\\.(?:' . $denied['ext'] . ')(?:/|$)) { return 404; }';
    }
    if ($wordpress['harden'] ?? false) {
        $zeilen[] = 'if ($uri ~* ^/(?:wp-config(?:-sample)?\\.php|readme\\.html|license\\.txt)$) { return 404; }';
        $zeilen[] = 'if ($uri ~* ^/wp-content/uploads/.*\\.(?:php[0-9]?|phtml|phar)(?:/|$)) { return 404; }';
        $zeilen[] = 'if ($uri ~* ^/wp-includes/[^/]+\\.php$) { return 404; }';
    }
    if ($wordpress['xmlrpc'] ?? false) {
        $zeilen[] = 'if ($uri ~* ^/xmlrpc\\.php$) { return 403; }';
    }

    return $zeilen;
};

// Wann nicht aus dem Cache: alles außer GET/HEAD, Anfragen mit Parametern,
// angemeldete Besucher und Warenkörbe (an ihren Cookies erkannt) und die
// bekannten Verwaltungs- und Kassenpfade. Antworten mit Set-Cookie oder
// Cache-Control: private speichert nginx ohnehin nicht.
$cacheZeilen = static function () use ($cacheAn): array {
    if (!$cacheAn) {
        return [];
    }

    return [
        'set $sv_nocache 0;',
        'if ($request_method !~ ^(GET|HEAD)$) { set $sv_nocache 1; }',
        'if ($query_string != "") { set $sv_nocache 1; }',
        'if ($http_cookie ~* "(wordpress_logged_in|wp-postpass|comment_author|woocommerce_items_in_cart|woocommerce_cart_hash|PHPSESSID|SESS[a-f0-9]+)") { set $sv_nocache 1; }',
        'if ($request_uri ~* "(/wp-admin/|/wp-login\.php|/xmlrpc\.php|/wp-json/|/wp-cron\.php|/feed/|sitemap(_index)?\.xml|/cart/|/checkout/|/my-account/|/warenkorb/|/kasse/|/mein-konto/)") { set $sv_nocache 1; }',
    ];
};

$body = static function () use ($preview, $cacheZeilen, $wpZeilen, $robotsZeilen, $sperre, $wartung, $documentRoot, $suspended, $drupal, $rootAuth, $extra, $php, $front, $indent, $isolated, $redirects, $hotlink, $serverNames, $fehlerseiten): string {
    if ($suspended) {
        // Im Wartungsmodus gibt es keine PHP- und keine Schutzregeln. Die 503
        // kommt aus einem location-Block: nur dort greift error_page; ein return
        // direkt im Server-Block würde die eigene Fehlerseite umgehen.
        return implode("\n", array_merge($fehlerseiten(), ['location / {', '    return 503;', '}']));
    }

    $zeilen = [
        'root ' . $documentRoot . ';',
        'index index.php index.html;',
    ];

    foreach ($fehlerseiten() as $zeile) {
        $zeilen[] = $zeile;
    }

    // Versteckte Pfade (.git, .env, .svn …) in der Server-Phase sperren, also vor jeder Location:
    // Die Regex-Location weiter unten greift nicht, wenn vorher die PHP-Regel, der Hotlink-Schutz
    // oder ein geschütztes Verzeichnis (^~) passt. 404 statt 403 verrät nicht, dass es den Pfad gibt.
    $zeilen[] = 'if ($uri ~ "/\\.(?!well-known/|sernuvio-errors/)") { return 404; }';
    foreach ($sperre() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($wartung() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($robotsZeilen() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($wpZeilen() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($cacheZeilen() as $zeile) {
        $zeilen[] = $zeile;
    }

    if ($isolated) {
        $zeilen[] = 'disable_symlinks on from=$document_root;';
    }

    if ($drupal) {
        // Check in the server phase so protected path prefixes cannot skip these rules.
        $zeilen[] = 'if ($uri ~* ^/vendor(/|$)) { return 404; }';
        $zeilen[] = 'if ($uri ~* ^/sites/[^/]+/files/config_[^/]+(/|$)) { return 404; }';
        $zeilen[] = 'if ($uri ~* ^/sites/[^/]+/files/.*\.php(/|$)) { return 404; }';
        $zeilen[] = 'if ($uri ~* (\.(engine|inc|install|make|module|phar|profile|po|sh|sql|theme|twig|yml|yaml)(/|$)|~$)) { return 404; }';
    }
    // Weiterleitungen. Ein regulärer Ausdruck statt Präfix, damit /alt nicht
    // auch /altes trifft. Punkte im Pfad sind escaped.
    foreach ($redirects as $weiterleitung) {
        $muster = str_replace('.', '\\.', $weiterleitung['path']);
        $zeilen[] = '';
        $zeilen[] = 'location ~ ^' . $muster . '(/|$) {';
        // Der Query-String wird übernommen, wie Apache es tut — außer das Ziel
        // hat selbst einen. $is_args und $args sind leer ohne Query-String.
        $ziel = $weiterleitung['target'] . (str_contains($weiterleitung['target'], '?') ? '' : '$is_args$args');
        $zeilen[] = '    return ' . $weiterleitung['code'] . ' ' . $ziel . ';';
        $zeilen[] = '}';
    }

    // Hotlink-Schutz: Medien und PDFs nur mit Verweis von den eigenen Hosts.
    // Der Block trägt den Root-Passwortschutz mit, sonst läge er daneben.
    if ($hotlink !== null) {
        // Die Namen stehen ausdrücklich da. Das Schlüsselwort "server_names"
        // kollidiert mit server_name, sobald dieselben Namen auch explizit
        // aufgeführt sind: nginx bricht dann den Start ab.
        // Dubletten wären für nginx ebenfalls ein Startfehler.
        $erlaubt = implode(' ', array_unique(array_merge(explode(' ', $serverNames), $hotlink['hosts'],
            $preview === null ? [] : [$preview['host']])));
        $zeilen[] = '';
        $zeilen[] = 'location ~* \\.(' . \Sernuvio\Core\RoutingManager::HOTLINK_EXTENSIONS . ')$ {';
        $zeilen[] = '    valid_referers none blocked ' . $erlaubt . ';';
        $zeilen[] = '    if ($invalid_referer) { return 403; }';
        if ($rootAuth !== '') {
            $zeilen[] = rtrim($indent($rootAuth));
        }
        $zeilen[] = '    try_files $uri =404;';
        $zeilen[] = '}';
    }

    $zeilen[] = '';
    $zeilen[] = 'location / {';

    if ($rootAuth !== '') {
        $zeilen[] = rtrim($indent($rootAuth));
    }

    $zeilen[] = '    try_files $uri $uri/ /index.php?$query_string;';
    $zeilen[] = '}';
    $zeilen[] = '';
    $zeilen[] = $php($rootAuth);
    $zeilen[] = '';
    $zeilen[] = 'location ~ /\.(?!well-known) {';
    $zeilen[] = '    deny all;';
    $zeilen[] = '}';

    foreach ($extra as $nummer => $schutz) {
        $pfad = $schutz['path'];
        $auth = "auth_basic \"{$schutz['realm']}\";\nauth_basic_user_file {$schutz['file']};";

        // Rückfall für Adressen ohne eigene Datei. Er muss in einem eigenen,
        // ebenfalls geschützten Block enden: ein "/index.php" an dieser
        // Stelle würde die Behandlung neu zuordnen und beim ungeschützten
        // PHP-Block landen — der Schutz wäre für jede hübsche Adresse weg.
        $rueckfall = '@sv_protected_' . $nummer;

        $zeilen[] = '';
        $zeilen[] = '# Geschützt: ' . $pfad;
        $zeilen[] = 'location = ' . $pfad . ' {';
        $zeilen[] = rtrim($indent($auth));
        $zeilen[] = '    try_files $uri $uri/ =404;';
        $zeilen[] = '}';
        $zeilen[] = '';
        $zeilen[] = 'location ^~ ' . $pfad . '/ {';
        $zeilen[] = rtrim($indent($auth));
        $zeilen[] = '';
        $zeilen[] = '    try_files $uri $uri/ ' . $rueckfall . ';';
        $zeilen[] = '';
        $zeilen[] = rtrim($indent($php()));
        $zeilen[] = '}';
        $zeilen[] = '';
        $zeilen[] = 'location ' . $rueckfall . ' {';
        $zeilen[] = rtrim($indent($auth));
        $zeilen[] = rtrim($indent($front()));
        $zeilen[] = '}';
    }

    return implode("\n", $zeilen);
};

// Node.js-Anwendung: alles geht an 127.0.0.1:<port>, außer dem Prüfpfad für
// Zertifikate (eigener Block oben) und den eigenen Fehlerseiten. Weiterleitungen,
// Passwortschutz und Hotlink-Schutz bleiben davor — sie gelten auch hier.
$proxy = static function (string $auth = '') use ($nodePort, $proxyHealthPath): string {
    $zeilen = $auth === '' ? [] : explode("\n", $auth);

    return implode("\n", array_merge($zeilen, [
        'proxy_pass http://127.0.0.1:' . $nodePort . ';',
        'proxy_http_version 1.1;',
        'proxy_set_header Host $host;',
        'proxy_set_header X-Real-IP $remote_addr;',
        'proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;',
        // Hinter dem Hauptserver kommt das Protokoll von dort, sonst von hier
        $proxyHealthPath === '' ? 'proxy_set_header X-Forwarded-Proto $scheme;'
            : 'proxy_set_header X-Forwarded-Proto $http_x_forwarded_proto;',
        'proxy_set_header Upgrade $http_upgrade;',
        'proxy_set_header Connection "upgrade";',
        'proxy_read_timeout 300s;',
        'proxy_redirect off;',
    ]));
};

$nodeBody = static function () use ($preview, $robotsZeilen, $sperre, $wartung, $documentRoot, $rootAuth, $extra, $proxy, $indent, $isolated, $redirects, $hotlink, $serverNames, $fehlerseiten): string {
    $zeilen = ['root ' . $documentRoot . ';'];
    foreach ($fehlerseiten() as $zeile) {
        $zeilen[] = $zeile;
    }
    $zeilen[] = 'if ($uri ~ "/\\.(?!well-known/|sernuvio-errors/)") { return 404; }';
    foreach ($sperre() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($wartung() as $zeile) {
        $zeilen[] = $zeile;
    }
    foreach ($robotsZeilen() as $zeile) {
        $zeilen[] = $zeile;
    }
    if ($isolated) {
        $zeilen[] = 'disable_symlinks on from=$document_root;';
    }
    foreach ($redirects as $weiterleitung) {
        $muster = str_replace('.', '\\.', $weiterleitung['path']);
        $ziel = $weiterleitung['target'] . (str_contains($weiterleitung['target'], '?') ? '' : '$is_args$args');
        $zeilen[] = '';
        $zeilen[] = 'location ~ ^' . $muster . '(/|$) {';
        $zeilen[] = '    return ' . $weiterleitung['code'] . ' ' . $ziel . ';';
        $zeilen[] = '}';
    }
    if ($hotlink !== null) {
        $erlaubt = implode(' ', array_unique(array_merge(explode(' ', $serverNames), $hotlink['hosts'],
            $preview === null ? [] : [$preview['host']])));
        $zeilen[] = '';
        $zeilen[] = 'location ~* \\.(' . \Sernuvio\Core\RoutingManager::HOTLINK_EXTENSIONS . ')$ {';
        $zeilen[] = '    valid_referers none blocked ' . $erlaubt . ';';
        $zeilen[] = '    if ($invalid_referer) { return 403; }';
        $zeilen[] = rtrim($indent($proxy($rootAuth)));
        $zeilen[] = '}';
    }
    $zeilen[] = '';
    $zeilen[] = 'location / {';
    $zeilen[] = rtrim($indent($proxy($rootAuth)));
    $zeilen[] = '}';
    $zeilen[] = '';
    $zeilen[] = 'location ~ /\\.(?!well-known) {';
    $zeilen[] = '    deny all;';
    $zeilen[] = '}';
    foreach ($extra as $schutz) {
        $auth = "auth_basic \"{$schutz['realm']}\";\nauth_basic_user_file {$schutz['file']};";
        $zeilen[] = '';
        $zeilen[] = '# Geschützt: ' . $schutz['path'];
        $zeilen[] = 'location = ' . $schutz['path'] . ' {';
        $zeilen[] = rtrim($indent($proxy($auth)));
        $zeilen[] = '}';
        $zeilen[] = '';
        $zeilen[] = 'location ^~ ' . $schutz['path'] . '/ {';
        $zeilen[] = rtrim($indent($proxy($auth)));
        $zeilen[] = '}';
    }

    return implode("\n", $zeilen);
};

$inhalt = static fn (): string => ($nodePort ?? 0) > 0 && !$suspended ? $nodeBody() : $body();

$listen = $http2 === 'listen' ? ' http2' : '';
?>
<?= $marker ?>

# Erzeugt von Sernuvio für <?= $domain ?>.
# Änderungen an dieser Datei werden beim nächsten Anwenden überschrieben.

server {
    listen <?= $httpPort ?>;
<?php if ($ipv6): ?>
    listen [::]:<?= $httpPort ?>;
<?php endif; ?>
    server_name <?= $serverNames ?>;

<?php if ($proxyHealthPath !== '' && !$suspended): ?>
    set $sernuvio_forwarded_https off;
    if ($http_x_forwarded_proto = https) { set $sernuvio_forwarded_https on; }
    location = <?= $proxyHealthPath ?> {
        access_log off;
        if (!-d <?= $documentRoot ?>) { return 503; }
        return 204;
    }
<?php endif; ?>

<?php if ($waf): ?>
    modsecurity on;
    modsecurity_rules_file <?= $wafRegeln ?>;
<?php endif; ?>

<?php if ($logDir !== ''): ?>
    access_log <?= $logDir ?>/access.log;
    error_log  <?= $logDir ?>/error.log;
<?php else: ?>
    access_log /var/log/nginx/<?= $domain ?>.access.log;
    error_log  /var/log/nginx/<?= $domain ?>.error.log;
<?php endif; ?>

<?php if (!$suspended || $ssl): ?>
    location ^~ /.well-known/acme-challenge/ {
        root <?= $acmeRoot ?>;
        if ($uri !~ "^/\.well-known/acme-challenge/[A-Za-z0-9_-]+$") { return 404; }
        disable_symlinks on from=$document_root;
        try_files $uri =404;
    }

<?php endif; ?>
<?php if ($ssl): ?>
    location / {
        return 301 https://$host$request_uri;
    }
<?php else: ?>
<?= $indent($inhalt()) . "\n" ?>
<?php endif; ?>
}
<?php if ($ssl): ?>

server {
    listen 443 ssl<?= $listen ?>;
<?php if ($ipv6): ?>
    listen [::]:443 ssl<?= $listen ?>;
<?php endif; ?>
<?php if ($http2 === 'directive'): ?>
    http2 on;
<?php endif; ?>
    server_name <?= $serverNames ?>;

    ssl_certificate <?= $sslCertificate ?>;
    ssl_certificate_key <?= $sslCertificateKey ?>;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;

<?php if ($waf): ?>
    modsecurity on;
    modsecurity_rules_file <?= $wafRegeln ?>;
<?php endif; ?>

<?php if ($logDir !== ''): ?>
    access_log <?= $logDir ?>/access.log;
    error_log  <?= $logDir ?>/error.log;
<?php else: ?>
    access_log /var/log/nginx/<?= $domain ?>.access.log;
    error_log  /var/log/nginx/<?= $domain ?>.error.log;
<?php endif; ?>

<?= $indent($inhalt()) . "\n" ?>
}
<?php endif; ?>
<?php if ($preview !== null): ?>

# Vorschau ohne DNS: reicht an die Webseite selbst weiter und schreibt die
# echte Adresse in der Antwort auf die Vorschau um (Core\SitePreview).
server {
    listen 80;
<?php if ($ipv6): ?>
    listen [::]:80;
<?php endif; ?>
<?php if ($preview['https']): ?>
    listen 443 ssl<?= $listen ?>;
<?php if ($ipv6): ?>
    listen [::]:443 ssl<?= $listen ?>;
<?php endif; ?>
<?php if ($http2 === 'directive'): ?>
    http2 on;
<?php endif; ?>
    ssl_certificate <?= $preview['cert'] ?>;
    ssl_certificate_key <?= $preview['key'] ?>;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;
<?php endif; ?>
    server_name <?= $preview['host'] ?>;
    add_header X-Robots-Tag "noindex, nofollow" always;

    location / {
        proxy_pass <?= $preview['target'] ?>://127.0.0.1;
        proxy_http_version 1.1;
        proxy_set_header Host <?= $preview['domain'] ?>;
<?php if ($preview['target'] === 'https'): ?>
        proxy_ssl_server_name on;
        proxy_ssl_name <?= $preview['domain'] ?>;
<?php endif; ?>
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Accept-Encoding "";
        proxy_redirect https://<?= $preview['domain'] ?>/ /;
        proxy_redirect http://<?= $preview['domain'] ?>/ /;
        proxy_redirect https://www.<?= $preview['domain'] ?>/ /;
        proxy_redirect http://www.<?= $preview['domain'] ?>/ /;
        sub_filter_once off;
        sub_filter_types text/css text/xml application/javascript application/json application/rss+xml;
        sub_filter "https://<?= $preview['domain'] ?>" "$scheme://$host";
        sub_filter "http://<?= $preview['domain'] ?>" "$scheme://$host";
        sub_filter "https://www.<?= $preview['domain'] ?>" "$scheme://$host";
        sub_filter "http://www.<?= $preview['domain'] ?>" "$scheme://$host";
        sub_filter "https:\/\/<?= $preview['domain'] ?>" "$scheme:\/\/$host";
        sub_filter "http:\/\/<?= $preview['domain'] ?>" "$scheme:\/\/$host";
    }
}
<?php endif; ?>
