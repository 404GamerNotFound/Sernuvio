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
            throw new RuntimeException('Ungültige Domain: ' . $domain);
        }

        if (!Hosting::isValidPath($documentRoot) || WebsiteSqlite::overlapsDocumentRoot($documentRoot)) {
            throw new RuntimeException('Ungültiges Dokumentenverzeichnis: ' . $documentRoot);
        }
        if ($proxyOriginPort !== null && ($proxyOriginPort < 1 || $proxyOriginPort > 65535 || (int) ($website['id'] ?? 0) <= 0)) {
            throw new RuntimeException('Ungültiger Port oder fehlende Webseiten-ID für das Proxy-Ziel.');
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
            throw new RuntimeException('Ungültiger FPM-Socket: ' . $fpmSocket);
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
        ];

        $template = App::root() . '/resources/vhost/' . Hosting::webserver() . '.php';
        if (!is_file($template)) {
            throw new RuntimeException('Vorlage nicht gefunden: ' . $template);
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
            throw new RuntimeException('Ungültige Domain: ' . $domain);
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

        // Den Protokollordner gibt es spätestens jetzt: der Webserver legt ihn
        // nicht selbst an und verweigert sonst den Start.
        if (LogManager::isEnabled()) {
            LogManager::ensureDir((string) $website['domain']);
        }

        $directory = Hosting::stagingDir();

        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException('Ablageordner konnte nicht angelegt werden: ' . $directory);
        }

        $path = $this->stagedPath((string) $website['domain']);
        if (file_put_contents($path, $config, LOCK_EX) === false) {
            throw new RuntimeException('Konfiguration konnte nicht geschrieben werden: ' . $path);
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
     * Ruft den Helfer auf, der die abgelegten Dateien in die echte
     * Webserver-Konfiguration übernimmt, sie testet und den Dienst neu lädt.
     *
     * @return array{ok: bool, output: string}
     */
    public function apply(): array
    {
        $command = trim((string) App::config('hosting.apply_command', ''));
        if ($command === '') {
            return ['ok' => false, 'output' => 'Kein Befehl konfiguriert (hosting.apply_command).'];
        }

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            return ['ok' => false, 'output' => 'Befehl konnte nicht gestartet werden: ' . $command];
        }

        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return ['ok' => $code === 0, 'output' => trim($output)];
    }
}
