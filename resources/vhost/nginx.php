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
 */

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

// Die PHP-Behandlung wird mehrfach gebraucht: im Server-Block und in jedem
// geschützten Verzeichnis. Ein Präfix-Block (^~) gewinnt gegen den regulären
// Ausdruck — ohne eigene Kopie liefe PHP dort als Quelltext aus.
$proxyHttps = $proxyHealthPath === '' ? '' : 'fastcgi_param HTTPS $sernuvio_forwarded_https;';
$php = static function (string $auth = '') use ($fpmSocket, $indent, $proxyHttps): string {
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

$body = static function () use ($documentRoot, $suspended, $drupal, $rootAuth, $extra, $php, $front, $indent, $isolated, $redirects, $hotlink, $serverNames, $fehlerseiten): string {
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
        $erlaubt = implode(' ', array_unique(array_merge(explode(' ', $serverNames), $hotlink['hosts'])));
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
<?= $indent($body()) . "\n" ?>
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

<?= $indent($body()) . "\n" ?>
}
<?php endif; ?>
