<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDOException;
use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Liest die Zugriffsprotokolle der Webseiten dieses Servers und schickt neue Zeilen an Matomo.
 *
 * Läuft auf jedem Server mit Webseiten, auch auf Knoten (siehe Analytics). Je Datei merkt sich
 * die Datenbank dieses Servers Inode und Position (analytics_offsets): gelesen wird nur, was
 * seit dem letzten Lauf dazukam, und nur bis zum letzten Zeilenende. Wurde die Datei gedreht
 * (anderer Inode), wird erst der Rest der alten Datei (access.log.1) gelesen, dann die neue.
 * Die Position rückt erst vor, wenn Matomo die Zeilen angenommen hat.
 *
 * Statt des Python-Skripts von Matomo (import_logs.py) eigener Code: läuft überall, wo Sernuvio
 * läuft, braucht kein Python und keine Kopie von Matomo auf den Knoten. Gezählt wird, was
 * import_logs.py in der Vorgabe zählt: Seitenaufrufe mit Antwort 200 oder 304, Downloads, ohne
 * statische Dateien, ohne Bots, ohne Umleitungen und Fehler.
 */
final class AnalyticsImport
{
    /** So viele Zeilen je Webseite und Lauf; der nächste Lauf macht weiter. */
    public const MAX_LINES = 50000;
    /** So viele Aufrufe je Anfrage an Matomo. */
    public const BATCH = 200;

    private const STATIC = ['css', 'js', 'mjs', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico',
        'bmp', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'json', 'xml', 'txt', 'webmanifest'];
    private const DOWNLOAD = ['pdf', 'zip', 'gz', 'tgz', 'rar', '7z', 'tar', 'doc', 'docx', 'xls', 'xlsx', 'ppt',
        'pptx', 'odt', 'ods', 'odp', 'csv', 'rtf', 'epub', 'mp3', 'wav', 'ogg', 'mp4', 'mov', 'avi', 'mkv',
        'webm', 'exe', 'msi', 'dmg', 'pkg', 'deb', 'rpm', 'apk', 'iso'];
    private const BOT = '/bot\b|bot\/|crawl|spider|slurp|facebookexternalhit|embedly|preview|curl\/|wget|python-|go-http|java\/|'
        . 'libwww|httpclient|okhttp|axios|node-fetch|headless|lighthouse|pingdom|uptime|monitor|scanner|nikto|sqlmap|'
        . 'zgrab|masscan|nmap|semrush|ahrefs|mj12|dotbot|petalbot|bytespider|gptbot|chatgpt|claude|anthropic|ccbot|'
        . 'perplexity|amazonbot|applebot|yandex|baidu|seznam|sogou|feedfetcher|feedly|wordpress\/|wp-cron/i';
    private const SKIP_PATHS = '#^/(\.well-known/|wp-cron\.php|xmlrpc\.php|wp-admin/admin-ajax\.php|wp-json/|wp-login\.php|'
        . 'robots\.txt|favicon\.ico|sitemap|_sernuvio/|\.sernuvio-errors/)#i';

    private string $url;
    private string $token;
    /** @var array<string, int> Domain => Matomo-Seite, für Server ohne eigene Zuordnung */
    private array $sites = [];

    public function __construct(?array $config = null)
    {
        $config ??= Analytics::config();
        if ($config === null) {
            throw new RuntimeException(t('analytics.not_configured'));
        }
        $this->url = $config['import_url'];
        $this->token = $config['import_token'];
    }

    /**
     * Ein Durchgang über alle Webseiten, die hier liegen.
     *
     * @return array{sites: int, lines: int, tracked: int, errors: list<string>}
     */
    public function run(): array
    {
        $ergebnis = ['sites' => 0, 'lines' => 0, 'tracked' => 0, 'errors' => []];
        $protokolle = new LogManager();
        foreach ((new WebsiteRepository())->all() as $website) {
            // Webseiten auf einem Knoten liest der Knoten selbst
            if ((int) ($website['hosting_server_id'] ?? 0) > 0 || (string) ($website['domain'] ?? '') === '') {
                continue;
            }
            $pfad = $protokolle->path($website, 'access');
            if ($pfad === null || !is_file($pfad) || !is_readable($pfad)) {
                continue;
            }
            try {
                $idSite = $this->siteFor($website);
                if ($idSite === null) {
                    continue;
                }
                [$zeilen, $erfasst] = $this->importFile($website, $idSite, $pfad);
                $ergebnis['sites']++;
                $ergebnis['lines'] += $zeilen;
                $ergebnis['tracked'] += $erfasst;
            } catch (Throwable $fehler) {
                $ergebnis['errors'][] = $website['domain'] . ': ' . $fehler->getMessage();
            }
        }

        return $ergebnis;
    }

    /** Matomo-Seite einer Webseite: auf dem Hauptserver aus der Datenbank, sonst über Matomo nach Domain. */
    private function siteFor(array $website): ?int
    {
        $id = (int) ($website['analytics_site_id'] ?? 0);
        if ($id > 0) {
            return $id;
        }
        $domain = strtolower((string) $website['domain']);
        if (!array_key_exists($domain, $this->sites)) {
            $antwort = json_decode(Analytics::post($this->url . 'index.php?module=API&format=json&method=SitesManager.getSitesIdFromSiteUrl',
                http_build_query(['url' => 'https://' . $domain, 'token_auth' => $this->token]),
                'application/x-www-form-urlencoded'), true);
            $treffer = is_array($antwort) ? (int) ($antwort[0]['idsite'] ?? 0) : 0;
            // Noch nicht angelegt: der Hauptserver legt die Seite beim nächsten Abgleich an
            $this->sites[$domain] = $treffer;
        }

        return $this->sites[$domain] > 0 ? $this->sites[$domain] : null;
    }

    /** @return array{0: int, 1: int} gelesene Zeilen, an Matomo übergebene Aufrufe */
    private function importFile(array $website, int $idSite, string $pfad): array
    {
        clearstatcache(true, $pfad);
        $stat = @stat($pfad);
        if ($stat === false) {
            return [0, 0];
        }
        $stand = $this->offset($pfad);
        // Die Protokollzeilen nennen keinen Host; der gehört zur Datei
        $basis = ((bool) ($website['ssl_enabled'] ?? false) ? 'https://' : 'http://') . strtolower((string) $website['domain']);

        $zeilen = 0;
        $erfasst = 0;
        // Gedreht: erst den Rest der alten Datei
        if ($stand !== null && $stand['inode'] !== (int) $stat['ino']) {
            $alt = $pfad . '.1';
            $altStat = @stat($alt);
            if ($altStat !== false && (int) $altStat['ino'] === $stand['inode'] && is_readable($alt)) {
                [$z, $e] = $this->readFrom($alt, $stand['position'], $idSite, $basis, null);
                $zeilen += $z;
                $erfasst += $e;
            }
            $stand = null;
        }
        $position = $stand['position'] ?? 0;
        if ($position > (int) $stat['size']) {
            // Abgeschnitten (von Hand geleert): von vorn
            $position = 0;
        }
        [$z, $e] = $this->readFrom($pfad, $position, $idSite, $basis, (int) $stat['ino']);

        return [$zeilen + $z, $erfasst + $e];
    }

    /**
     * Liest ab einer Position bis zum letzten vollständigen Zeilenende und schickt die Aufrufe.
     * Ist $inode gesetzt, wird der neue Stand gespeichert.
     *
     * @return array{0: int, 1: int}
     */
    private function readFrom(string $pfad, int $position, int $idSite, string $basis, ?int $inode): array
    {
        $griff = LogManager::open($pfad);
        if ($griff === null) {
            return [0, 0];
        }
        $zeilen = 0;
        $erfasst = 0;
        $stapel = [];
        try {
            fseek($griff, $position);
            while ($zeilen < self::MAX_LINES && ($zeile = fgets($griff, 65536)) !== false) {
                if (!str_ends_with($zeile, "\n")) {
                    // Halbe Zeile am Ende: beim nächsten Lauf vollständig
                    break;
                }
                $zeilen++;
                $position += strlen($zeile);
                $aufruf = self::request($zeile, $idSite, $basis);
                if ($aufruf !== null) {
                    $stapel[] = $aufruf;
                }
                if (count($stapel) >= self::BATCH) {
                    $erfasst += $this->send($stapel);
                    $stapel = [];
                    if ($inode !== null) {
                        $this->saveOffset($pfad, $inode, $position);
                    }
                }
            }
            if ($stapel !== []) {
                $erfasst += $this->send($stapel);
            }
            if ($inode !== null) {
                $this->saveOffset($pfad, $inode, $position);
            }
        } finally {
            fclose($griff);
        }

        return [$zeilen, $erfasst];
    }

    /**
     * Eine Zeile im Format "combined" (nginx und Apache) als Tracking-Aufruf, oder null, wenn sie
     * nicht zählt. Öffentlich und rein, damit die Tests die Regeln prüfen können.
     */
    public static function request(string $zeile, int $idSite, string $basis): ?string
    {
        if (preg_match('/^(\S+) \S+ \S+ \[([^\]]+)\] "([A-Z]+) (\S+) [^"]*" (\d{3}) \S+ "((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)"/', $zeile, $m) !== 1) {
            return null;
        }
        [, $ip, $zeit, $methode, $pfad, $status, $verweis, $agent] = $m;
        if ($methode !== 'GET' || !in_array((int) $status, [200, 304], true)) {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false || $agent === '' || $agent === '-' || preg_match(self::BOT, $agent) === 1) {
            return null;
        }
        if ($pfad === '' || $pfad[0] !== '/' || preg_match(self::SKIP_PATHS, $pfad) === 1 || strlen($pfad) > 2000) {
            return null;
        }
        $datum = \DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $zeit);
        if ($datum === false) {
            return null;
        }

        $endung = strtolower(pathinfo((string) parse_url($pfad, PHP_URL_PATH), PATHINFO_EXTENSION));
        $download = in_array($endung, self::DOWNLOAD, true);
        if (!$download && in_array($endung, self::STATIC, true)) {
            return null;
        }

        $url = $basis . $pfad;
        $parameter = [
            'idsite' => $idSite,
            'rec' => 1,
            'apiv' => 1,
            'url' => $url,
            'cip' => $ip,
            'cdt' => $datum->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'ua' => stripcslashes($agent),
            'send_image' => 0,
        ];
        if ($verweis !== '' && $verweis !== '-') {
            $parameter['urlref'] = stripcslashes($verweis);
        }
        if ($download) {
            $parameter['download'] = $url;
        }

        return '?' . http_build_query($parameter);
    }

    /** @param list<string> $stapel */
    private function send(array $stapel): int
    {
        $antwort = Analytics::post($this->url . 'matomo.php',
            json_encode(['requests' => $stapel, 'token_auth' => $this->token], JSON_UNESCAPED_SLASHES),
            'application/json', 60);
        $daten = json_decode($antwort, true);
        if (!is_array($daten) || ($daten['status'] ?? '') !== 'success') {
            throw new RuntimeException(t('analytics.import_rejected') . ' ' . mb_substr(trim($antwort), 0, 200));
        }

        return (int) ($daten['tracked'] ?? count($stapel));
    }

    /** @return array{inode: int, position: int}|null */
    private function offset(string $pfad): ?array
    {
        try {
            $abfrage = Database::connection()->prepare('SELECT inode, position FROM analytics_offsets WHERE path = ?');
            $abfrage->execute([$pfad]);
            $zeile = $abfrage->fetch();
        } catch (PDOException) {
            throw new RuntimeException(t('analytics.migration_missing'));
        }

        return is_array($zeile) ? ['inode' => (int) $zeile['inode'], 'position' => (int) $zeile['position']] : null;
    }

    /** Webseite gelöscht: Lesemarken ihrer Protokolle entfernen. */
    public static function forget(string $domain): void
    {
        $ordner = LogManager::dir($domain) . '/';
        Database::connection()->prepare('DELETE FROM analytics_offsets WHERE substr(path, 1, ?) = ?')->execute([strlen($ordner), $ordner]);
    }

    private function saveOffset(string $pfad, int $inode, int $position): void
    {
        Database::connection()->prepare(
            'INSERT INTO analytics_offsets (path, inode, position, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(path) DO UPDATE SET inode = excluded.inode, position = excluded.position, updated_at = excluded.updated_at'
        )->execute([$pfad, $inode, $position, gmdate('Y-m-d H:i:s')]);
    }
}
