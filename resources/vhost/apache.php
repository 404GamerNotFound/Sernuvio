<?php
/**
 * Apache-VirtualHost. Alle Werte sind vorher durch Hosting::isValidHostname()
 * beziehungsweise Hosting::isValidPath() geprüft und werden unverändert eingesetzt.
 *
 * @var string $marker
 * @var string $domain
 * @var list<string> $aliases
 * @var string $documentRoot
 * @var string $fpmSocket
 * @var bool $ssl
 * @var int $httpPort
 * @var string $proxyHealthPath
 * @var string $sslCertificate
 * @var string $sslCertificateKey
 * @var bool $suspended
 * @var string $logDir  leer = Protokolle bleiben beim Webserver
 * @var bool $waf  ModSecurity an (protokollieren oder blockieren)
 * @var bool $wafBlock  ModSecurity blockiert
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
 * @var ?array{host: string, domain: string, https: bool, cert: string, key: string, target: string} $preview  Vorschau ohne DNS (Core\SitePreview)
 * @var array{enabled: bool, ips: list<string>} $maintenance  Wartungsmodus: 503 für alle außer den gelisteten Adressen (Core\MaintenanceMode)
 */

// Ältere Aufrufer kennen die beiden Werte nicht: dann ohne Weitergabe und ohne Sperre
$nodePort ??= 0;
$blocking ??= ['agents' => '', 'ips' => []];
$robots ??= ['serve' => false, 'noindex' => false];
$wordpress ??= ['harden' => false, 'xmlrpc' => false];
$denied ??= ['paths' => '', 'in' => '', 'ext' => ''];
$preview ??= null;
$maintenance ??= ['enabled' => false, 'ips' => []];
// Der Seiten-Cache ist nginx vorbehalten (Core\PageCache); hier gibt es ihn nicht.
$cache ??= null;

// Der eigentliche Inhalt eines VirtualHost, ohne Einrückung.
// Eigene Fehlerseiten: Adressen unter /.sernuvio-errors zeigen auf den Ordner.
$securityHeaders ??= [];
$fehlerseiten = static function () use ($errorPages, $errorDir, $robots, $securityHeaders): string {
    $robotsDatei = (bool) ($robots['serve'] ?? false);
    $conf = ($robots['noindex'] ?? false) ? "\nHeader always set X-Robots-Tag \"noindex, nofollow\"" : '';
    // Sicherheits-Header je Webseite (Core\SecurityHeaders), feste Zeilen
    foreach ($securityHeaders as $kopf) {
        $conf .= "\n" . \Sernuvio\Core\SecurityHeaders::apache($kopf);
    }
    $mail = (bool) ($robots['mail'] ?? false);
    if ($errorPages === [] && !$robotsDatei && !$mail) {
        return $conf;
    }

    // Der Ordner der Fehlerseiten trägt auch die robots.txt, die Sernuvio ausliefert
    $conf .= "\n\n<Directory \"$errorDir\">\n    Require all granted\n</Directory>";
    if ($robotsDatei) {
        $conf .= "\nAlias \"/robots.txt\" \"$errorDir/robots.txt\"";
    }
    if ($mail) {
        $conf .= "\nAlias \"/.well-known/autoconfig/mail/config-v1.1.xml\" \"$errorDir/mail-autoconfig.xml\""
            . "\nAlias \"/autodiscover/autodiscover.xml\" \"$errorDir/mail-autodiscover.xml\""
            . "\nAlias \"/Autodiscover/Autodiscover.xml\" \"$errorDir/mail-autodiscover.xml\"";
    }
    // Kalender und Kontakte der Postfächer (deploy/calendar.sh). Nur mit HTTPS: Geräte schicken das Kennwort jedes Mal mit
    if ($robots['dav'] ?? false) {
        $conf .= "\nProxyPass \"/.well-known/dav/\" \"http://127.0.0.1:5232/\""
            . "\nRedirectMatch 301 \"^/\\.well-known/(?:caldav|carddav)/?$\" \"/.well-known/dav/\""
            . "\n<Location \"/.well-known/dav/\">\n    RequestHeader set X-Script-Name \"/.well-known/dav\"\n</Location>";
    }
    if ($errorPages === []) {
        return $conf;
    }
    $conf .= "\nAlias \"/.sernuvio-errors/\" \"$errorDir/\"";
    foreach ($errorPages as $code) {
        $conf .= "\nErrorDocument $code /.sernuvio-errors/$code.html";
    }

    return $conf;
};

// IP- und Bot-Sperre: als Rewrite-Regeln direkt nach der Sperre versteckter
// Pfade. Nicht über Require: ein <Directory> mit Passwortschutz ersetzte die
// Sperre (AuthMerging), und umgekehrt hebelte ein <Location> den Schutz aus.
$sperre = static function () use ($blocking): string {
    $conf = '';
    $netze = array_values((array) ($blocking['ips'] ?? []));
    foreach ($netze as $nummer => $netz) {
        $conf .= "\nRewriteCond expr \"-R '$netz'\"" . ($nummer < count($netze) - 1 ? ' [OR]' : '');
    }
    if ($netze !== []) {
        $conf .= "\nRewriteRule ^ - [F]";
    }
    if (($blocking['agents'] ?? '') !== '') {
        $conf .= "\nRewriteCond %{HTTP_USER_AGENT} \"{$blocking['agents']}\" [NC]\nRewriteRule ^ - [F]";
    }

    return $conf;
};

// Wartungsmodus: wie die IP-Sperre über expr "-R", aber umgekehrt — negiert und
// ohne [OR], sodass die Regel nur greift, wenn KEINE der gelisteten Adressen
// passt. [R=503] setzt den Code direkt, ohne Weiterleitung (R mit 4xx/5xx ist
// in Apache kein echtes Redirect); die eigene 503-Seite kommt über das bereits
// gesetzte ErrorDocument aus $fehlerseiten(). Dieselbe Ausnahme für
// .well-known und die eigenen Fehlerseiten wie beim vollständig gesperrten
// Konto oben, sonst liefe die eigene Wartungsseite gegen sich selbst.
$wartung = static function () use ($maintenance): string {
    if (!($maintenance['enabled'] ?? false)) {
        return '';
    }
    $conf = "\nRewriteEngine On";
    foreach ((array) ($maintenance['ips'] ?? []) as $netz) {
        $conf .= "\nRewriteCond expr \"!-R '$netz'\"";
    }
    $conf .= "\nRewriteRule \"^/(?!\\.well-known/|\\.sernuvio-errors/)\" - [R=503,L]";

    return $conf;
};

// WordPress-Härtung als Rewrite-Regeln, aus demselben Grund wie die Sperre:
// ein <Location> mit Passwortschutz hebelte ein Require wieder aus.
$wpRegeln = static function () use ($wordpress, $denied): string {
    $conf = '';
    if ($denied['paths'] !== '') {
        $conf .= "\nRewriteRule \"^/?(?:{$denied['paths']})(?:/|$)\" - [R=404,L,NC]";
    }
    if ($denied['in'] !== '') {
        $conf .= "\nRewriteRule \"^/?(?:{$denied['in']})/.*\\.(?:{$denied['ext']})(?:/|$)\" - [R=404,L,NC]";
    }
    if ($wordpress['harden'] ?? false) {
        $conf .= "\nRewriteRule \"^/?(?:wp-config(?:-sample)?\\.php|readme\\.html|license\\.txt)$\" - [R=404,L,NC]"
            . "\nRewriteRule \"^/?wp-content/uploads/.*\\.(?:php[0-9]?|phtml|phar)(?:/|$)\" - [R=404,L,NC]"
            . "\nRewriteRule \"^/?wp-includes/[^/]+\\.php$\" - [R=404,L,NC]";
    }
    if ($wordpress['xmlrpc'] ?? false) {
        $conf .= "\nRewriteRule \"^/?xmlrpc\\.php$\" - [F,L,NC]";
    }

    return $conf;
};

$body = static function () use ($preview, $wpRegeln, $sperre, $wartung, $documentRoot, $fpmSocket, $suspended, $protections, $isolated, $phpIndex, $redirects, $hotlink, $domain, $aliases, $fehlerseiten): string {
    if ($suspended) {
        // Die Fehlerseite selbst bleibt erreichbar, sonst scheitert sie an der eigenen Regel
        return 'RedirectMatch 503 ^/(?!\.well-known/|\.sernuvio-errors/).*' . $fehlerseiten();
    }

    $options = $isolated
        ? '-Indexes -FollowSymLinks -SymLinksIfOwnerMatch -ExecCGI -Includes'
        : '-Indexes +FollowSymLinks';
    $override = $isolated ? 'None' : 'All';
    $fallback = $phpIndex ? "\n        FallbackResource /index.php" : '';
    $conf = <<<CONF
    DocumentRoot $documentRoot

    <Directory $documentRoot>
        Options $options
        AllowOverride $override$fallback
        Require all granted
    </Directory>

    <FilesMatch \.php\$>
        SetHandler "proxy:unix:$fpmSocket|fcgi://localhost"
    </FilesMatch>

    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>

    <DirectoryMatch "/\.(?!well-known)[^/]+">
        Require all denied
    </DirectoryMatch>

    RewriteEngine On
    RewriteRule "(^|/)\.(?!well-known/|sernuvio-errors/)" - [R=404,L]
    CONF;
    $conf .= $sperre();
    $conf .= $wartung();
    $conf .= $wpRegeln();

    // FilesMatch prüft nur den Dateinamen: /.git/config hieß dort "config" und wurde ausgeliefert,
    // wenn die Ordnersperre fehlte. Sie gilt jetzt für jede Webseite. Die Rewrite-Regel greift vor
    // der Rechteprüfung, sodass auch ein <LocationMatch> mit "Require valid-user" (geschützte
    // Verzeichnisse) versteckte Dateien nicht wieder freigibt.

    // Passwortschutz. Apache schützt über das Verzeichnis, nicht über den
    // Pfad in der Adresse — damit gilt er auch für alles darunter.
    foreach ($protections as $schutz) {
        $ordner = $schutz['root']
            ? $documentRoot
            : rtrim($documentRoot, '/') . $schutz['path'];

        $conf .= "\n\n" . <<<SCHUTZ
    # Geschützt: {$schutz['path']}
    <Directory "$ordner">
        AuthType Basic
        AuthName "{$schutz['realm']}"
        AuthUserFile {$schutz['file']}
        Require valid-user
    </Directory>
    SCHUTZ;

        // Das Verzeichnis deckt ab, was auf der Platte liegt. Eine Anwendung
        // mit hübschen Adressen schreibt aber alles auf ein index.php im
        // Dokumentenverzeichnis um — dann griffe der Schutz nicht mehr.
        // Deshalb zusätzlich über die Adresse.
        if (!$schutz['root']) {
            $pfad = preg_quote($schutz['path'], '#');

            $conf .= "\n\n" . <<<ADRESSE
    <LocationMatch "^$pfad(/|\$)">
        AuthType Basic
        AuthName "{$schutz['realm']}"
        AuthUserFile {$schutz['file']}
        Require valid-user
    </LocationMatch>
    ADRESSE;
        }
    }

    $conf .= $fehlerseiten();

    // Weiterleitungen. RedirectMatch statt Redirect, damit /alt nicht auch
    // /altes trifft.
    foreach (array_values($redirects) as $nummer => $weiterleitung) {
        $muster = preg_quote($weiterleitung['path'], '#');
        $conf .= ($nummer === 0 ? "\n\n" : "\n")
            . "RedirectMatch {$weiterleitung['code']} \"^{$muster}(/|\$)\" \"{$weiterleitung['target']}\"";
    }

    // Hotlink-Schutz. Die Regel steht im VirtualHost; ein Passwortschutz
    // greift bei Apache vor der Auslieferung und bleibt daher wirksam.
    if ($hotlink !== null) {
        $gruppen = [];
        foreach (array_unique(array_merge([$domain], $aliases, $hotlink['hosts'], $preview === null ? [] : [$preview['host']])) as $host) {
            $gruppen[] = str_starts_with($host, '*.')
                ? '(?:[^/]+\.)?' . preg_quote(substr($host, 2), '#')
                : preg_quote($host, '#');
        }
        $hosts = implode('|', $gruppen);
        $endungen = \Sernuvio\Core\RoutingManager::HOTLINK_EXTENSIONS;

        $conf .= "\n\n" . <<<HOTLINK
    RewriteEngine On
    RewriteCond %{HTTP_REFERER} !^\$
    RewriteCond %{HTTP_REFERER} !^https?://(?:$hosts)(?::[0-9]+)?(?:/|\$) [NC]
    RewriteRule \.($endungen)\$ - [F,NC]
    HOTLINK;
    }

    return $conf;
};

// Node.js-Anwendung: alles geht über mod_rewrite [P] an 127.0.0.1:<port>.
// Bewusst mod_rewrite und nicht ProxyPass: ProxyPass greift vor mod_alias, und
// Weiterleitungen (RedirectMatch) liefen dann ins Leere. Deshalb stehen die
// Weiterleitungen hier ebenfalls als Rewrite-Regeln, vor der Weitergabe.
// Der Passwortschutz geht über <Location>: ein <Directory> sieht keine
// weitergereichte Anfrage.
$nodeBody = static function () use ($preview, $sperre, $wartung, $documentRoot, $protections, $isolated, $redirects, $hotlink, $domain, $aliases, $fehlerseiten, $nodePort, $proxyHealthPath): string {
    $options = $isolated
        ? '-Indexes -FollowSymLinks -SymLinksIfOwnerMatch -ExecCGI -Includes'
        : '-Indexes +FollowSymLinks';
    $conf = <<<CONF
    DocumentRoot $documentRoot

    <Directory $documentRoot>
        Options $options
        AllowOverride None
        Require all granted
    </Directory>

    <FilesMatch "^\.">
        Require all denied
    </FilesMatch>

    <DirectoryMatch "/\.(?!well-known)[^/]+">
        Require all denied
    </DirectoryMatch>

    RewriteEngine On
    RewriteRule "(^|/)\.(?!well-known/|sernuvio-errors/)" - [R=404,L]
    CONF;
    $conf .= $sperre();
    $conf .= $wartung();

    foreach ($protections as $schutz) {
        $ort = $schutz['root']
            ? '<Location "/">'
            : '<LocationMatch "^' . preg_quote($schutz['path'], '#') . '(/|$)">';
        $ende = $schutz['root'] ? '</Location>' : '</LocationMatch>';
        $conf .= "\n\n# Geschützt: {$schutz['path']}\n$ort\n    AuthType Basic\n"
            . "    AuthName \"{$schutz['realm']}\"\n    AuthUserFile {$schutz['file']}\n"
            . "    Require valid-user\n$ende";
    }

    $conf .= $fehlerseiten();

    foreach (array_values($redirects) as $nummer => $weiterleitung) {
        $muster = preg_quote($weiterleitung['path'], '#');
        $conf .= ($nummer === 0 ? "\n\n" : "\n")
            . "RewriteRule \"^{$muster}(/|\$)\" \"{$weiterleitung['target']}\" [R={$weiterleitung['code']},L]";
    }

    if ($hotlink !== null) {
        $gruppen = [];
        foreach (array_unique(array_merge([$domain], $aliases, $hotlink['hosts'], $preview === null ? [] : [$preview['host']])) as $host) {
            $gruppen[] = str_starts_with($host, '*.')
                ? '(?:[^/]+\.)?' . preg_quote(substr($host, 2), '#')
                : preg_quote($host, '#');
        }
        $hosts = implode('|', $gruppen);
        $endungen = \Sernuvio\Core\RoutingManager::HOTLINK_EXTENSIONS;
        $conf .= "\n\nRewriteCond %{HTTP_REFERER} !^\$\n"
            . "RewriteCond %{HTTP_REFERER} !^https?://(?:$hosts)(?::[0-9]+)?(?:/|\$) [NC]\n"
            . "RewriteRule \\.($endungen)\$ - [F,NC]";
    }

    $ausnahme = ($robots['mail'] ?? false)
        ? 'RewriteCond %{REQUEST_URI} !^/(?:\.(?:well-known/(?:acme-challenge|autoconfig|dav|caldav|carddav)|sernuvio-errors)/|robots\.txt$|[Aa]utodiscover/)'
        : 'RewriteCond %{REQUEST_URI} !^/(?:\.(?:well-known/acme-challenge|sernuvio-errors)/|robots\.txt$)';
    $conf .= "\n\n# Node.js-Anwendung"
        . "\nProxyPreserveHost On"
        . ($proxyHealthPath === '' ? "\nRequestHeader set X-Forwarded-Proto \"expr=%{REQUEST_SCHEME}\"" : '')
        . "\n$ausnahme"
        . "\nRewriteCond %{HTTP:Upgrade} =websocket [NC]"
        . "\nRewriteRule ^/?(.*)$ ws://127.0.0.1:$nodePort/$1 [P,L]"
        . "\n$ausnahme"
        . "\nRewriteRule ^/?(.*)$ http://127.0.0.1:$nodePort/$1 [P,L]"
        . "\nProxyPassReverse / http://127.0.0.1:$nodePort/";

    return $conf;
};

$inhalt = static fn (): string => ($nodePort ?? 0) > 0 && !$suspended ? $nodeBody() : $body();

// Jede nicht leere Zeile um eine Ebene einrücken
$indent = static fn (string $text): string => implode("\n", array_map(
    static fn (string $line): string => $line === '' ? '' : '    ' . $line,
    explode("\n", $text)
));

$names = '';
foreach ($aliases as $alias) {
    $names .= "    ServerAlias $alias\n";
}
?>
<?= $marker ?>

# Erzeugt von Sernuvio für <?= $domain ?>.
# Änderungen an dieser Datei werden beim nächsten Anwenden überschrieben.

<VirtualHost *:<?= $httpPort ?>>
    ServerName <?= $domain ?>

<?= $names ?>
<?php if ($proxyHealthPath !== '' && !$suspended): ?>
    SetEnvIf X-Forwarded-Proto "^https$" HTTPS=on
    RewriteEngine On
    RewriteCond %{REQUEST_URI} =<?= $proxyHealthPath . "\n" ?>
    RewriteCond <?= $documentRoot ?> !-d
    RewriteRule ^ - [R=503,L]
    RedirectMatch 204 "^<?= $proxyHealthPath ?>$"
<?php endif; ?>
<?php if ($ssl): ?>
    DocumentRoot <?= $documentRoot . "\n" ?>
    RewriteEngine On
    RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
    RewriteRule ^(.*)$ https://%{SERVER_NAME}$1 [R=301,L]
<?php else: ?>
<?= $indent($inhalt()) . "\n" ?>
<?php endif; ?>
<?php if (!$suspended || $ssl): ?>
    # Der Prüfpfad für Zertifikate bleibt über HTTP erreichbar.
    RewriteEngine On
    RewriteRule ^/?\.well-known/acme-challenge/[A-Za-z0-9_-]+$ - [END]
<?php if ($isolated): ?>
    Alias "/.well-known/acme-challenge/" "<?= $acmeRoot ?>/.well-known/acme-challenge/"
<?php endif; ?>
    <LocationMatch "^/\.well-known/acme-challenge/[A-Za-z0-9_-]+$">
        Require all granted
    </LocationMatch>
<?php endif; ?>

<?php if ($waf): ?>
    <IfModule security2_module>
        SecRuleEngine <?= $wafBlock ? 'On' : 'DetectionOnly' ?>

    </IfModule>
<?php elseif ($wafAus): ?>
    <IfModule security2_module>
        SecRuleEngine Off
    </IfModule>
<?php endif; ?>

<?php if ($logDir !== ''): ?>
    ErrorLog <?= $logDir ?>/error.log

    CustomLog <?= $logDir ?>/access.log combined
<?php else: ?>
    ErrorLog ${APACHE_LOG_DIR}/<?= $domain ?>.error.log
    CustomLog ${APACHE_LOG_DIR}/<?= $domain ?>.access.log combined
<?php endif; ?>
</VirtualHost>
<?php if ($ssl): ?>

<VirtualHost *:443>
    ServerName <?= $domain ?>

<?= $names ?>
    SSLEngine on
    SSLCertificateFile <?= $sslCertificate ?>

    SSLCertificateKeyFile <?= $sslCertificateKey ?>

    SSLProtocol -all +TLSv1.2 +TLSv1.3

<?= $indent($inhalt()) . "\n" ?>

<?php if ($waf): ?>
    <IfModule security2_module>
        SecRuleEngine <?= $wafBlock ? 'On' : 'DetectionOnly' ?>

    </IfModule>
<?php elseif ($wafAus): ?>
    <IfModule security2_module>
        SecRuleEngine Off
    </IfModule>
<?php endif; ?>

<?php if ($logDir !== ''): ?>
    ErrorLog <?= $logDir ?>/error.log

    CustomLog <?= $logDir ?>/access.log combined
<?php else: ?>
    ErrorLog ${APACHE_LOG_DIR}/<?= $domain ?>.error.log
    CustomLog ${APACHE_LOG_DIR}/<?= $domain ?>.access.log combined
<?php endif; ?>
</VirtualHost>
<?php endif; ?>

<?php if ($preview !== null):
    $vorschauZiel = $preview['target'] . '://127.0.0.1/';
    $vorschauAdresse = ($preview['https'] ? 'https' : 'http') . '://' . $preview['host'];
    $vorschauBlock = static function () use ($preview, $vorschauZiel, $vorschauAdresse): string {
        $d = $preview['domain'];
        $zeilen = [
            'ServerName ' . $preview['host'],
            'Header always set X-Robots-Tag "noindex, nofollow"',
        ];
        if ($preview['target'] === 'https') {
            $zeilen[] = 'SSLProxyEngine on';
            $zeilen[] = 'SSLProxyVerify none';
            $zeilen[] = 'SSLProxyCheckPeerName off';
            $zeilen[] = 'SSLProxyCheckPeerCN off';
        }
        foreach ([
            'ProxyPreserveHost On',
            'RequestHeader set Host "' . $d . '"',
            'RequestHeader unset Accept-Encoding',
            'RequestHeader set X-Forwarded-Proto "expr=%{REQUEST_SCHEME}"',
            'ProxyPass / ' . $vorschauZiel,
            'ProxyPassReverse / https://' . $d . '/',
            'ProxyPassReverse / http://' . $d . '/',
            'AddOutputFilterByType SUBSTITUTE text/html text/css text/xml application/javascript application/json',
            'Substitute "s|https://' . $d . '|' . $vorschauAdresse . '|ni"',
            'Substitute "s|http://' . $d . '|' . $vorschauAdresse . '|ni"',
            'Substitute "s|https://www.' . $d . '|' . $vorschauAdresse . '|ni"',
            'Substitute "s|http://www.' . $d . '|' . $vorschauAdresse . '|ni"',
        ] as $zeile) {
            $zeilen[] = $zeile;
        }

        return '    ' . implode("\n    ", $zeilen) . "\n";
    };
?>

# Vorschau ohne DNS: reicht an die Webseite selbst weiter und schreibt die
# echte Adresse in der Antwort auf die Vorschau um (Core\SitePreview).
<VirtualHost *:80>
<?= $vorschauBlock() ?>
</VirtualHost>
<?php if ($preview['https']): ?>

<VirtualHost *:443>
<?= $vorschauBlock() ?>
    SSLEngine on
    SSLCertificateFile <?= $preview['cert'] ?>

    SSLCertificateKeyFile <?= $preview['key'] ?>

    SSLProtocol -all +TLSv1.2 +TLSv1.3
</VirtualHost>
<?php endif; ?>
<?php endif; ?>
