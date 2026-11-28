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
 */

// Der eigentliche Inhalt eines VirtualHost, ohne Einrückung.
// Eigene Fehlerseiten: Adressen unter /.sernuvio-errors zeigen auf den Ordner.
$fehlerseiten = static function () use ($errorPages, $errorDir): string {
    if ($errorPages === []) {
        return '';
    }

    $conf = "\n\n<Directory \"$errorDir\">\n    Require all granted\n</Directory>\nAlias \"/.sernuvio-errors/\" \"$errorDir/\"";
    foreach ($errorPages as $code) {
        $conf .= "\nErrorDocument $code /.sernuvio-errors/$code.html";
    }

    return $conf;
};

$body = static function () use ($documentRoot, $fpmSocket, $suspended, $protections, $isolated, $phpIndex, $redirects, $hotlink, $domain, $aliases, $fehlerseiten): string {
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
        foreach (array_unique(array_merge([$domain], $aliases, $hotlink['hosts'])) as $host) {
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
<?= $indent($body()) . "\n" ?>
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

<?= $indent($body()) . "\n" ?>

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
