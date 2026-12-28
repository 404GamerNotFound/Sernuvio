<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\WebsiteServerRepository;

/**
 * Erzeugt die Webserver-Konfiguration einer Webseite, legt sie im Ablageordner
 * ab und ruft den privilegierten Helfer auf, der sie anwendet.
 *
 * Sernuvio selbst schreibt nie in die echte Webserver-Konfiguration. Es
 * schreibt ausschließlich in den Ablageordner; alles Weitere macht der Helfer,
 * der seine Pfade aus einer Datei liest, die der Webserver-Benutzer nicht
 * verändern kann.
 */
final class VhostManager
{
    /** Erste Zeile jeder erzeugten Datei. Daran erkennt der Helfer sie wieder. */
    public const MARKER = '# sernuvio:managed';

    public const STATUS_MISSING = 'missing';
    public const STATUS_CURRENT = 'current';
    public const STATUS_OUTDATED = 'outdated';

    /** @param array<string, mixed> $website */
    public function render(array $website, ?int $proxyOriginPort = null): string
    {
        $domain = (string) $website['domain'];
        $documentRoot = (string) $website['document_root'];
        $wafModus = Waf::normalize($website['waf_mode'] ?? null);

        if (!Hosting::isValidHostname($domain)) {
            throw new RuntimeException(t('msg.ungueltige_domain', ['v1' => $domain]));
        }

        if (!Hosting::isValidPath($documentRoot) || WebsiteSqlite::overlapsDocumentRoot($documentRoot)) {
            throw new RuntimeException(t('msg.ungueltiges_dokumentenverzeichnis', ['v1' => $documentRoot]));
        }
        if ($proxyOriginPort !== null && ($proxyOriginPort < 1 || $proxyOriginPort > 65535 || (int) ($website['id'] ?? 0) <= 0)) {
            throw new RuntimeException(t('msg.ungueltiger_port_oder_fehlende_webseiten_i'));
        }

        $aliases = Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain);
        $routing = (new RoutingManager())->forVhost($website);
        $isolated = SiteIsolation::enabled($website);
        // Isoliert: eigener Dienst. Eigener Pool: Socket des Pools. Sonst der gemeinsame Socket.
        if ($isolated) {
            $fpmSocket = SiteIsolation::socket($website);
        } elseif (FpmPool::enabled($website)) {
            $fpmSocket = FpmPool::socket($website);
        } else {
            $fpmSocket = Hosting::fpmSocket((string) ($website['php_version'] ?? ''));
        }

        if (!Hosting::isValidPath($fpmSocket)) {
            throw new RuntimeException(t('msg.ungueltiger_fpm_socket', ['v1' => $fpmSocket]));
        }

        // Webstamm in einem Unterordner (Laravel: public/), nur isoliert: dort liegt
        // der Prüfpfad für Let's Encrypt getrennt (acmeRoot). Die Vorlage liest
        // $documentRoot aus diesem Gültigkeitsbereich (extract mit EXTR_SKIP).
        $webDir = (string) ($website['web_dir'] ?? '');
        if ($isolated && $webDir !== '' && PhpApp::validWebDir($webDir)) {
            $documentRoot = rtrim($documentRoot, '/') . '/' . $webDir;
        }

        $data = [
            'marker' => self::MARKER,
            'domain' => $domain,
            'aliases' => $aliases,
            'serverNames' => implode(' ', array_merge([$domain], $aliases)),
            'documentRoot' => rtrim($documentRoot, '/'),
            'fpmSocket' => $fpmSocket,
            'isolated' => $isolated,
            'acmeRoot' => AcmeCheck::webroot($website),
            'phpIndex' => $isolated && is_file($documentRoot . '/index.php'),
            'drupal' => ($website['installing_cms'] ?? '') === 'drupal'
                || is_file($documentRoot . '/core/lib/Drupal.php'),
            'ssl' => $proxyOriginPort === null && (bool) ($website['ssl_enabled'] ?? false),
            'httpPort' => $proxyOriginPort ?? 80,
            'proxyHealthPath' => $proxyOriginPort === null ? '' : ClusterRuntime::siteHealthPath((int) $website['id']),
            'sslCertificate' => Hosting::sslCertificate($domain),
            'sslCertificateKey' => Hosting::sslCertificateKey($domain),
            'suspended' => (string) ($website['status'] ?? 'active') === 'suspended',
            'http2' => (string) App::config('hosting.nginx_http2', 'listen'),
            // ModSecurity nur bei eingerichteter Regeldatei; "wafAus" schaltet
            // es an Apache-Seiten gezielt ab, wenn es global geladen ist.
            'waf' => $proxyOriginPort === null && $wafModus !== Waf::OFF && Waf::installed($wafModus),
            'wafBlock' => $proxyOriginPort === null && $wafModus === Waf::BLOCK && Waf::installed($wafModus),
            'wafAus' => $proxyOriginPort === null && $wafModus === Waf::OFF && Waf::installed(),
            'wafRegeln' => Waf::rulesFile($wafModus),
            // Ein "listen [::]" auf einem System ohne IPv6 lässt nginx gar
            // nicht mehr starten. Die Einstellung kann es abschalten, das
            // System kann es unmöglich machen — beides zählt.
            'ipv6' => (bool) App::config('hosting.ipv6', true) && self::systemHasIpv6(),

            // Protokolle je Webseite statt in /var/log: nur so darf der
            // Webserver-Benutzer sie lesen und die Oberfläche sie zeigen.
            'logDir' => $proxyOriginPort === null && LogManager::isEnabled() ? LogManager::dir($domain) : '',

            // Geschützte Verzeichnisse. Was die Prüfung nicht besteht, fällt
            // weg: lieber ein Ordner ohne Schutz als ein Webserver, der nicht
            // mehr startet.
            'protections' => $this->protections($website),

            // Weiterleitungen und Hotlink-Schutz. Die Prüfung gegen geschützte
            // Pfade steckt in RoutingManager::forVhost().
            'redirects' => $routing['redirects'],
            'hotlink' => $routing['hotlink'],
            'errorPages' => $routing['errorPages'],
            'errorDir' => $routing['errorDir'],

            // Node.js-Anwendung: eingeschaltet heißt, alles geht an 127.0.0.1:<port>.
            // Nur für isolierte Webseiten, Port aus dem Bereich in node.ini.
            // Node.js-Anwendung oder Docker-Container: höchstens einer von beiden läuft
            'nodePort' => NodeApps::proxyPort($website) ?: DockerApps::proxyPort($website),

            // IP- und Bot-Sperre der Webseite (BotBlocker); leer heißt: nichts gesperrt
            'blocking' => BotBlocker::forVhost($website),

            // robots.txt, die Sernuvio ausliefert, und X-Robots-Tag: noindex (RobotsTxt)
            'robots' => RobotsTxt::forVhost($website) + ['mail' => MailSetup::forVhost($website), 'dav' => MailSetup::dav($website)],
            'securityHeaders' => SecurityHeaders::forVhost($website),

            // WordPress-Härtung: wp-config.php, readme, PHP in uploads, xmlrpc.php (WordPress)
            'wordpress' => WordPress::forVhost($website),

            // Pfade, die ein Plugin (meist ein CMS) nie ausgeliefert haben will
            'denied' => Plugins::denied($website, rtrim($documentRoot, '/')),

            // Seiten-Cache von nginx (PageCache) und Vorschau ohne DNS (SitePreview);
            // beides nur auf dem Server, der die Webseite ausliefert, nicht für den Knoten-Ursprung
            'cache' => $proxyOriginPort === null ? PageCache::forVhost($website) : ['enabled' => false, 'minutes' => 0, 'gen' => 0],
            'preview' => $proxyOriginPort === null
                ? SitePreview::forVhost($website, (bool) ($website['ssl_enabled'] ?? false)) : null,

            // Wartungsmodus: 503 für alle außer der eigenen Adressliste (MaintenanceMode).
            // Nur für die ausliefernde Webseite, nicht für das Knoten-Ursprungsziel.
            'maintenance' => $proxyOriginPort === null ? MaintenanceMode::forVhost($website) : ['enabled' => false, 'ips' => []],
        ];

        $template = App::root() . '/resources/vhost/' . Hosting::webserver() . '.php';
        if (!is_file($template)) {
            throw new RuntimeException(t('msg.vorlage_nicht_gefunden', ['v1' => $template]));
        }

        extract($data, EXTR_SKIP);
        ob_start();
        require $template;
        $config = (string) ob_get_clean();

        // Mehrfache Leerzeilen zusammenfassen, damit die Ausgabe unabhängig von
        // den Verzweigungen in der Vorlage immer gleich aussieht
        return rtrim((string) preg_replace("/\n{3,}/", "\n\n", $config)) . "\n";
    }

    /**
     * Ob die Zertifikatsdateien da sind. Liefert 'unknown', wenn PHP das
     * Verzeichnis nicht lesen darf — bei Let's Encrypt ist /etc/letsencrypt/live
     * üblicherweise nur für root zugänglich, ein fehlender Treffer wäre dort
     * also kein Beweis.
     *
     * @param array<string, mixed> $website
     * @return array{state: string, path: string}
     */
    /**
     * Die geschützten Verzeichnisse einer Webseite, fertig für die Vorlage.
     *
     * @param array<string, mixed> $website
     * @return list<array{path: string, realm: string, file: string, root: bool}>
     */
    private function protections(array $website): array
    {
        $id = (int) ($website['id'] ?? 0);

        if ($id <= 0 || !ProtectionManager::isEnabled()) {
            return [];
        }

        return (new ProtectionManager())->locations(
            $website,
            (new ProtectionRepository())->forWebsite($id)
        );
    }

    /** Hat dieses System überhaupt IPv6? Ohne das scheitert "listen [::]". */
    public static function systemHasIpv6(): bool
    {
        return is_readable('/proc/net/if_inet6')
            && trim((string) @file_get_contents('/proc/net/if_inet6')) !== '';
    }

    public function certificateState(array $website): array
    {
        if (!(bool) ($website['ssl_enabled'] ?? false)) {
            return ['state' => 'off', 'path' => ''];
        }

        $path = Hosting::sslCertificate((string) $website['domain']);
        if (is_file($path)) {
            return ['state' => 'ok', 'path' => $path];
        }

        // Ist schon das übergeordnete Verzeichnis unlesbar, können wir nichts sagen
        $directory = dirname($path);
        if (!is_dir($directory) && !is_readable(dirname($directory))) {
            return ['state' => 'unknown', 'path' => $path];
        }

        return ['state' => 'missing', 'path' => $path];
    }

    /**
     * Ist der PHP-FPM-Socket vorhanden, auf den die Konfiguration zeigen wird?
     * Fehlt er, liefert der Webserver später 502, obwohl die Konfiguration gültig ist.
     *
     * @param array<string, mixed> $website
     * @return array{state: string, path: string}
     */
    public function fpmSocketState(array $website): array
    {
        $path = SiteIsolation::enabled($website)
            ? SiteIsolation::socket($website)
            : Hosting::fpmSocket((string) ($website['php_version'] ?? ''));

        if (file_exists($path)) {
            return ['state' => 'ok', 'path' => $path];
        }

        // Verzeichnis nicht lesbar: dann lässt sich nichts sagen
        if (!is_readable(dirname($path))) {
            return ['state' => 'unknown', 'path' => $path];
        }

        return ['state' => 'missing', 'path' => $path];
    }

    public function fileName(string $domain): string
    {
        if (!Hosting::isValidHostname($domain)) {
            throw new RuntimeException(t('msg.ungueltige_domain', ['v1' => $domain]));
        }

        return $domain . '.conf';
    }

    public function stagedPath(string $domain): string
    {
        return Hosting::stagingDir() . '/' . $this->fileName($domain);
    }

    /** @param array<string, mixed> $website */
    public function write(array $website): void
    {
        if (ClusterRuntime::enabled() && (new WebsiteServerRepository())->forWebsite((int) ($website['id'] ?? 0)) !== []) {
            throw new RuntimeException(t('cluster.use_export'));
        }

        $config = $this->render($website);

        $directory = Hosting::stagingDir();

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException(t('msg.ablageordner_konnte_nicht_angelegt_werden', ['v1' => $directory]));
        }

        $path = $this->stagedPath((string) $website['domain']);
        if (file_put_contents($path, $config, LOCK_EX) === false) {
            throw new RuntimeException(t('msg.konfiguration_konnte_nicht_geschrieben_wer', ['v1' => $path]));
        }

        chmod($path, 0640);
    }

    public function remove(string $domain): bool
    {
        $path = $this->stagedPath($domain);

        return is_file($path) && unlink($path);
    }

    /** @param array<string, mixed> $website */
    public function status(array $website): string
    {
        $path = $this->stagedPath((string) $website['domain']);
        if (!is_file($path)) {
            return self::STATUS_MISSING;
        }

        return file_get_contents($path) === $this->render($website)
            ? self::STATUS_CURRENT
            : self::STATUS_OUTDATED;
    }

    /**
     * Eine Webseite ohne eigene PHP-Version bleibt bei der, mit der sie gerade läuft.
     *
     * Beim Neuschreiben gälte sonst die Vorgabe von heute. Die kann inzwischen eine neuere sein, und die Webseite wechselte
     * das PHP, ohne dass es jemand wollte. Der bisherige Stand wird deshalb an der Webseite festgehalten.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    private function keepPhp(array $website): array
    {
        if ((string) ($website['php_version'] ?? '') !== '' || SiteIsolation::enabled($website) || FpmPool::enabled($website)) {
            return $website;
        }
        $bisher = Hosting::versionInConfig((string) @file_get_contents($this->stagedPath((string) $website['domain'])));
        if ($bisher !== '' && $bisher !== Hosting::phpVersion('')) {
            (new \Sernuvio\Repositories\WebsiteRepository())->updatePhp((int) $website['id'], $bisher, false);
            $website['php_version'] = $bisher;
        }

        return $website;
    }

    /**
     * Alle verwalteten Webseiten dieses Servers neu schreiben und einmal
     * anwenden — nach einer Änderung, die jede betrifft (Vorschau-Domain).
     * Mit $staged stattdessen alle, für die schon eine Datei abgelegt ist, also
     * auch bereitgestellte Webseiten (Umzug der Protokolle).
     *
     * @return array{count: int, ok: bool, output: string}
     */
    public static function rewriteAll(bool $staged = false): array
    {
        $vhost = new self();
        $anzahl = 0;
        $fehler = [];

        foreach ((new \Sernuvio\Repositories\WebsiteRepository())->all() as $website) {
            if ($staged ? ($website['hosting_server_id'] !== null || !is_file(Hosting::stagingDir() . '/' . $website['domain'] . '.conf'))
                : (!(bool) $website['vhost_managed'] || HostedSite::validKey($website['hosting_key'] ?? null))) {
                continue;
            }
            try {
                $vhost->write($vhost->keepPhp($website));
                $anzahl++;
            } catch (RuntimeException $e) {
                $fehler[] = $website['domain'] . ': ' . $e->getMessage();
            }
        }

        if ($anzahl === 0) {
            return ['count' => 0, 'ok' => $fehler === [], 'output' => implode("\n", $fehler)];
        }

        $ergebnis = $vhost->apply();

        return ['count' => $anzahl, 'ok' => $ergebnis['ok'] && $fehler === [],
            'output' => trim(implode("\n", $fehler) . "\n" . $ergebnis['output'])];
    }

    /**
     * Konfiguration einer verwalteten Webseite neu schreiben, anwenden und das
     * Ergebnis als Meldung hinterlassen — die Strecke, die jede Einstellung
     * braucht, die im Webserver landet (Weiterleitungen, Schutz, Sperre,
     * robots.txt, WordPress-Härtung).
     *
     * Nicht verwaltete Webseiten bekommen keine Datei; ist `$notManaged` ein
     * Sprachschlüssel, erscheint er als Hinweis.
     *
     * @param array<string, mixed> $website
     * @return bool ob angewendet wurde und der Webserver es angenommen hat
     */
    public static function refreshWithFlash(array $website, string $notManaged = ''): bool
    {
        if (!(bool) ($website['vhost_managed'] ?? false)) {
            if ($notManaged !== '') {
                Flash::set('info', t($notManaged));
            }

            return false;
        }

        try {
            $vhost = new self();
            $vhost->write($website);
            $ergebnis = $vhost->apply();
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());

            return false;
        }

        if (!$ergebnis['ok']) {
            Flash::set('error', t('flash.vhost_failed'));
            if ($ergebnis['output'] !== '') {
                Flash::set('output', mb_substr($ergebnis['output'], 0, 2000));
            }
        }

        return $ergebnis['ok'];
    }

    /**
     * Ruft den Helfer auf, der die abgelegten Dateien in die echte
     * Webserver-Konfiguration übernimmt, sie testet und den Dienst neu lädt.
     *
     * @return array{ok: bool, output: string}
     */
    public function apply(): array
    {
        $command = trim((string) App::config('hosting.apply_command', ''));
        if ($command === '') {
            return ['ok' => false, 'output' => t('msg.kein_befehl_konfiguriert_hosting_apply_com')];
        }

        // Über ProcessRunner: beide Leitungen gleichzeitig gelesen (vorher erst
        // stdout, dann stderr — eine volle stderr-Leitung hätte das Anwenden
        // hängen lassen) und mit Frist.
        $ergebnis = ProcessRunner::run(['/bin/sh', '-c', $command], null,
            ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'], 300, 262144,
            t('msg.befehl_konnte_nicht_gestartet_werden', ['v1' => $command]));

        if ($ergebnis['code'] === 0) {
            Plugins::emit('vhost.applied');
        }

        $ausgabe = trim($ergebnis['output']);
        if ($ergebnis['code'] !== 0 && str_contains($ausgabe, 'Read-only file system')) {
            $ausgabe = t('vhost.read_only') . "\n\n" . $ausgabe;
        }

        return ['ok' => $ergebnis['code'] === 0, 'output' => $ausgabe];
    }
}
