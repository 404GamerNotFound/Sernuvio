<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Statistik über Matomo.
 *
 * **Aufbau im Verbund.** Matomo läuft genau einmal, auf dem Hauptserver (deploy/analytics.sh,
 * unter /analytics/ auf der Adresse der Oberfläche). Jeder Server — Hauptserver, Hosting-Knoten,
 * Server mit Spiegeln — liest nur die Zugriffsprotokolle der Webseiten, die bei ihm liegen, und
 * schickt sie über die Tracking-Schnittstelle an diese eine Instanz (AnalyticsImport). Die
 * Protokolle verlassen den Server nie als Datei. Bei Lastverteilung auf mehrere Server landen
 * alle Teile in derselben Matomo-Seite.
 *
 * **Zwei Schlüssel.** Die Oberfläche des Hauptservers hat einen Superuser-Schlüssel: sie legt
 * Seiten an und liest Berichte, und gibt ihn nie heraus. Für den Import gibt es ein eigenes
 * Matomo-Konto (sernuvio-import) mit Schreibrecht nur auf die Seiten, die Sernuvio anlegt. Nur
 * dieser Schlüssel geht an Knoten. Gelangt er in falsche Hände, lassen sich Besuche erfinden,
 * aber weder Konten noch Einstellungen ändern.
 *
 * **Konfiguration.** Hauptserver: /etc/sernuvio/analytics.json (root, Gruppe der Oberfläche,
 * 0640, vom Installer). Andere Server: storage/analytics-node.json (0600), geschrieben vom
 * Hauptserver über den signierten Hosting-Kanal oder mit `php bin/analytics.php connect`.
 */
final class Analytics
{
    public const PRIMARY_FILE = '/etc/sernuvio/analytics.json';
    public const IMPORT_LOGIN = 'sernuvio-import';
    private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/D';

    /** @var array<string, mixed>|null|false */
    private static array|null|false $config = false;

    public static function nodeFile(): string
    {
        return App::root() . '/storage/analytics-node.json';
    }

    /**
     * Wirksame Konfiguration: Hauptserver vor Knoten. Null, wenn hier keine Statistik eingerichtet ist.
     *
     * @return array{role: string, api_url: string, token: string, import_url: string, import_token: string, public_path: string}|null
     */
    public static function config(): ?array
    {
        if (self::$config !== false) {
            return self::$config;
        }
        foreach ([self::PRIMARY_FILE => 'primary', self::nodeFile() => 'node'] as $datei => $rolle) {
            $daten = is_readable($datei) ? json_decode((string) file_get_contents($datei), true) : null;
            if (!is_array($daten)) {
                continue;
            }
            $config = self::normalize($daten, $rolle);
            if ($config !== null) {
                return self::$config = $config;
            }
        }

        return self::$config = null;
    }

    /** Für Tests und nach dem Schreiben einer neuen Konfiguration. */
    public static function forget(): void
    {
        self::$config = false;
    }

    /** @param array<string, mixed> $daten */
    public static function normalize(array $daten, string $rolle): ?array
    {
        $importUrl = self::validUrl((string) ($daten['import_url'] ?? ''));
        $importToken = (string) ($daten['import_token'] ?? '');
        if ($importUrl === null || preg_match(self::TOKEN_PATTERN, $importToken) !== 1) {
            return null;
        }
        $apiUrl = $rolle === 'primary' ? self::validUrl((string) ($daten['api_url'] ?? '')) : null;
        $token = $rolle === 'primary' ? (string) ($daten['token'] ?? '') : '';
        if ($rolle === 'primary' && ($apiUrl === null || preg_match(self::TOKEN_PATTERN, $token) !== 1)) {
            return null;
        }
        $pfad = (string) ($daten['public_path'] ?? '/analytics/');

        return [
            'role' => $rolle,
            'api_url' => (string) $apiUrl,
            'token' => $token,
            'import_url' => $importUrl,
            'import_token' => $importToken,
            'public_path' => preg_match('#^/[a-z0-9/_-]*/$#', $pfad) === 1 ? $pfad : '/analytics/',
            // Schlüssel für die Anmeldung in Matomo über Sernuvio (Plugin SernuvioLogin), nur Hauptserver
            'sso_secret' => $rolle === 'primary' && preg_match('/^[a-f0-9]{64}$/', (string) ($daten['sso_secret'] ?? '')) === 1
                ? (string) $daten['sso_secret'] : '',
        ];
    }

    /** Stand der automatischen Aktualisierung (deploy/sernuvio-analytics-update). */
    public const UPDATE_FILE = '/etc/sernuvio/analytics-update.json';

    /** @return array{result: string, message: string, version: string, checked_at: int}|null */
    public static function updateStatus(): ?array
    {
        $daten = is_readable(self::UPDATE_FILE) ? json_decode((string) file_get_contents(self::UPDATE_FILE), true) : null;
        if (!is_array($daten) || !isset($daten['result'], $daten['checked_at'])) {
            return null;
        }

        return [
            'result' => (string) $daten['result'],
            'message' => (string) ($daten['message'] ?? ''),
            'version' => (string) ($daten['version'] ?? ''),
            'checked_at' => (int) $daten['checked_at'],
        ];
    }

    /** Anmeldung in Matomo mit dem Sernuvio-Konto möglich? Nur auf dem Hauptserver. */
    public static function ssoAvailable(): bool
    {
        $config = self::config();

        return $config !== null && $config['role'] === 'primary' && $config['sso_secret'] !== '';
    }

    /**
     * Einmal gültiges Ticket für index.php?module=SernuvioLogin&action=sso (deploy/matomo-plugin).
     * Format: base64url(JSON) "." hex(HMAC-SHA256). Gültig 60 Sekunden; das Plugin merkt sich die
     * Nonce, ein zweiter Aufruf scheitert. Administratoren werden Superuser, alle anderen sehen genau
     * die übergebenen Seiten.
     *
     * @param list<int> $sites
     */
    public static function ssoTicket(int $uid, string $user, bool $admin, array $sites, string $lang, string $ziel): string
    {
        $config = self::config();
        if ($config === null || $config['sso_secret'] === '') {
            throw new RuntimeException('Matomo login is not configured.');
        }
        $nutzlast = rtrim(strtr(base64_encode((string) json_encode([
            'uid' => $uid,
            'user' => $user,
            'admin' => $admin,
            'sites' => array_values(array_unique(array_filter(array_map('intval', $sites), static fn (int $id): bool => $id > 0))),
            'lang' => $lang,
            'exp' => time() + 60,
            'nonce' => bin2hex(random_bytes(16)),
            'ziel' => $ziel,
        ], JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');

        return $nutzlast . '.' . hash_hmac('sha256', $nutzlast, $config['sso_secret']);
    }

    /** Adresse einer Matomo-Instanz, immer mit Schrägstrich am Ende. Null bei allem anderen als http(s). */
    public static function validUrl(string $url): ?string
    {
        $url = trim($url);
        $teile = parse_url($url);
        if (!is_array($teile) || !in_array($teile['scheme'] ?? '', ['http', 'https'], true)
            || ($teile['host'] ?? '') === '' || isset($teile['user']) || isset($teile['pass'])
            || isset($teile['query']) || isset($teile['fragment'])
            || preg_match('/[\s"\'<>\\\\]/', $url) === 1) {
            return null;
        }

        return rtrim($url, '/') . '/';
    }

    public static function isPrimary(): bool
    {
        return (self::config()['role'] ?? '') === 'primary';
    }

    /** Berichte gibt es nur auf dem Hauptserver. */
    public static function available(): bool
    {
        return self::isPrimary();
    }

    // --- Schnittstelle zu Matomo --------------------------------------------

    /**
     * Ruft eine Methode der Reporting-API auf. Der Schlüssel reist im POST-Körper, nie in der Adresse,
     * damit er in keinem Zugriffsprotokoll landet.
     *
     * @param array<string, mixed> $parameter
     */
    public function api(string $methode, array $parameter = [], int $timeout = 15): mixed
    {
        $config = self::config();
        if ($config === null || $config['role'] !== 'primary') {
            throw new RuntimeException(t('analytics.not_configured'));
        }
        if (preg_match('/^[A-Za-z]+\.[A-Za-z]+$/', $methode) !== 1) {
            throw new RuntimeException('Ungültige Methode: ' . $methode);
        }

        $antwort = self::post($config['api_url'] . 'index.php?module=API&format=json&method=' . rawurlencode($methode),
            http_build_query($parameter + ['token_auth' => $config['token']]),
            'application/x-www-form-urlencoded', $timeout);
        $daten = json_decode($antwort, true);
        if (is_array($daten) && ($daten['result'] ?? null) === 'error') {
            throw new RuntimeException('Matomo: ' . mb_substr((string) ($daten['message'] ?? ''), 0, 300));
        }
        if ($daten === null && trim($antwort) !== 'null') {
            throw new RuntimeException(t('analytics.unreachable'));
        }

        return $daten;
    }

    /**
     * POST an Matomo. TLS wird geprüft, außer das Ziel ist die eigene Maschine oder liegt in einem
     * privaten Netz (WireGuard): dort hat die Oberfläche ein selbst ausgestelltes Zertifikat, und
     * das Netz selbst ist verschlüsselt.
     */
    public static function post(string $url, string $koerper, string $typ, int $timeout = 15): string
    {
        if (!extension_loaded('curl')) {
            throw new RuntimeException(t('analytics.curl_missing'));
        }
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        $intern = filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        $antwort = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $koerper,
            CURLOPT_HTTPHEADER => ['Content-Type: ' . $typ],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(5, $timeout),
            CURLOPT_SSL_VERIFYPEER => !$intern,
            CURLOPT_SSL_VERIFYHOST => $intern ? 0 : 2,
            CURLOPT_WRITEFUNCTION => static function ($griff, string $teil) use (&$antwort): int {
                if (strlen($antwort) + strlen($teil) > 8 * 1024 * 1024) {
                    return 0;
                }
                $antwort .= $teil;

                return strlen($teil);
            },
        ]);
        $ok = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $fehler = curl_error($curl);
        if ($ok === false || $code !== 200) {
            throw new RuntimeException(t('analytics.unreachable') . ($fehler !== '' ? ' (' . $fehler . ')' : ($code > 0 ? ' (HTTP ' . $code . ')' : '')));
        }

        return $antwort;
    }

    // --- Seiten in Matomo ------------------------------------------------------

    /**
     * Adressen einer Webseite für Matomo: Domain und Aliasnamen, jeweils mit http und https.
     *
     * @return list<string>
     */
    public static function siteUrls(array $website): array
    {
        $domain = strtolower((string) $website['domain']);
        $namen = array_merge([$domain], Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain));
        $urls = [];
        foreach ($namen as $name) {
            if (Hosting::isValidHostname($name)) {
                $urls[] = 'https://' . $name;
                $urls[] = 'http://' . $name;
            }
        }

        return array_values(array_unique($urls));
    }

    /**
     * Legt die Matomo-Seite einer Webseite an oder gleicht ihre Adressen ab, und gibt dem Importkonto
     * Schreibrecht darauf. Liefert die Kennung der Seite.
     */
    public function ensureSite(array $website): int
    {
        $urls = self::siteUrls($website);
        if ($urls === []) {
            throw new RuntimeException(t('analytics.no_urls'));
        }
        $stand = hash('sha256', implode(' ', $urls));
        $id = (int) ($website['analytics_site_id'] ?? 0);
        $repo = new WebsiteRepository();

        if ($id <= 0) {
            $antwort = $this->api('SitesManager.addSite', [
                'siteName' => (string) $website['domain'],
                'urls' => $urls,
                'timezone' => (string) App::config('timezone', 'UTC'),
                'currency' => 'EUR',
            ]);
            // Matomo antwortet mit {"value": <id>}; (int) auf ein Feld ergäbe immer 1
            $id = is_array($antwort) ? (int) ($antwort['value'] ?? 0) : (int) $antwort;
            if ($id <= 0) {
                throw new RuntimeException(t('analytics.site_failed'));
            }
            $this->api('UsersManager.setUserAccess', ['userLogin' => self::IMPORT_LOGIN, 'access' => 'write', 'idSites' => $id]);
            $repo->setAnalytics((int) $website['id'], $id, $stand);

            return $id;
        }

        if ((string) ($website['analytics_urls'] ?? '') !== $stand) {
            // Die erste Adresse ist die Hauptadresse der Seite, der Rest sind Aliasse
            $this->api('SitesManager.updateSite', ['idSite' => $id, 'siteName' => (string) $website['domain'], 'urls' => $urls]);
            $repo->setAnalytics((int) $website['id'], $id, $stand);
        }

        return $id;
    }

    /** Die Seite in Matomo löschen. Ihre Rohdaten räumt Matomo danach selbst ab. */
    public function deleteSite(int $idSite): void
    {
        $this->api('SitesManager.deleteSite', ['idSite' => $idSite]);
        array_map('unlink', glob(App::root() . '/storage/cache/analytics/' . $idSite . '-*.json') ?: []);
    }

    /**
     * Alle Webseiten abgleichen, die hier oder auf einem Knoten liegen. Nur auf dem Hauptserver.
     *
     * @return array{sites: int, created: int, errors: list<string>}
     */
    public function syncSites(): array
    {
        $ergebnis = ['sites' => 0, 'created' => 0, 'errors' => []];
        foreach ((new WebsiteRepository())->all() as $website) {
            if ((string) ($website['domain'] ?? '') === '') {
                continue;
            }
            $vorher = (int) ($website['analytics_site_id'] ?? 0);
            try {
                $this->ensureSite($website);
                $ergebnis['sites']++;
                if ($vorher <= 0) {
                    $ergebnis['created']++;
                }
            } catch (Throwable $fehler) {
                $ergebnis['errors'][] = $website['domain'] . ': ' . $fehler->getMessage();
            }
        }

        return $ergebnis;
    }

    /**
     * Gibt jedem Hosting-Knoten den Importschlüssel, damit er die Protokolle seiner Webseiten schickt.
     * Über den signierten Kanal (ClusterHosting::request). Die Adresse baut der Knoten selbst aus der
     * privaten Adresse, von der der Auftrag kam (WireGuard), und dem Port des Hauptservers: die
     * öffentliche Adresse der Oberfläche hat meist ein selbst ausgestelltes Zertifikat.
     *
     * @return array<string, string> Knoten => "ok" oder Fehler
     */
    public function pushToNodes(): array
    {
        $config = self::config();
        if ($config === null || $config['role'] !== 'primary') {
            return [];
        }
        $ergebnis = [];
        foreach (ClusterHosting::nodes() as $id => $knoten) {
            try {
                ClusterHosting::request(ClusterHosting::serverTarget((int) $id), 'analytics-config',
                    ['public_path' => $config['public_path'], 'import_token' => $config['import_token']], 4, 15);
                $ergebnis[(string) $knoten['name']] = 'ok';
            } catch (Throwable $fehler) {
                $ergebnis[(string) $knoten['name']] = $fehler->getMessage();
            }
        }

        return $ergebnis;
    }

    /** Schreibt die Verbindung eines Knotens oder Spiegelservers (vom Hauptserver geschickt oder von Hand). */
    public static function connectNode(string $url, string $token): void
    {
        $url = self::validUrl($url);
        if ($url === null || preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new RuntimeException(t('analytics.invalid_connection'));
        }
        if (is_file(self::PRIMARY_FILE)) {
            // Auf dem Hauptserver selbst nichts überschreiben
            return;
        }
        $datei = self::nodeFile();
        $tmp = $datei . '.' . bin2hex(random_bytes(4));
        $alt = umask(0077);
        $ok = file_put_contents($tmp, json_encode(['import_url' => $url, 'import_token' => $token], JSON_UNESCAPED_SLASHES), LOCK_EX) !== false
            && chmod($tmp, 0600) && rename($tmp, $datei);
        umask($alt);
        if (!$ok) {
            @unlink($tmp);
            throw new RuntimeException(t('analytics.write_failed'));
        }
        self::forget();
    }

    // --- Berichte --------------------------------------------------------------

    public const RANGES = [7, 30, 90];

    /**
     * Die Berichte einer Seite für die Oberfläche, eine Viertelstunde zwischengespeichert:
     * Matomo rechnet die Berichte ohnehin nur im Zeitplan neu.
     *
     * @return array<string, mixed>
     */
    public function report(int $idSite, int $tage): array
    {
        $tage = in_array($tage, self::RANGES, true) ? $tage : 30;
        $sprache = preg_replace('/[^a-z]/', '', Translator::locale()) ?: 'de';
        $cacheDir = App::root() . '/storage/cache/analytics';
        $cache = $cacheDir . '/' . $idSite . '-' . $tage . '-' . $sprache . '.json';
        // Leere Berichte nur kurz: sonst bleibt die Seite nach dem ersten Import noch 15 Minuten leer
        $alter = is_file($cache) ? time() - (int) filemtime($cache) : PHP_INT_MAX;
        if ($alter < 120 || ($alter < 900 && (int) (json_decode((string) @file_get_contents($cache), true)['summary']['nb_visits'] ?? 0) > 0)) {
            $daten = json_decode((string) file_get_contents($cache), true);
            if (is_array($daten)) {
                return $daten;
            }
        }

        // Bezeichnungen wie "Direkter Zugriff" in der Sprache der Oberfläche
        $zeitraum = ['idSite' => $idSite, 'period' => 'range', 'date' => 'last' . $tage, 'language' => $sprache];
        $liste = static fn (mixed $werte): array => is_array($werte) ? array_values(array_filter($werte, 'is_array')) : [];
        $summe = $this->api('VisitsSummary.get', $zeitraum);
        $verlauf = $this->api('VisitsSummary.get', ['idSite' => $idSite, 'period' => 'day', 'date' => 'last' . $tage]);
        $daten = [
            'summary' => is_array($summe) ? $summe : [],
            'days' => is_array($verlauf) ? $verlauf : [],
            'pages' => $liste($this->api('Actions.getPageUrls', $zeitraum + ['flat' => 1, 'filter_limit' => 15])),
            'referrers' => $liste($this->api('Referrers.getWebsites', $zeitraum + ['filter_limit' => 10])),
            'channels' => $liste($this->api('Referrers.getReferrerType', $zeitraum)),
            'browsers' => $liste($this->api('DevicesDetection.getBrowsers', $zeitraum + ['filter_limit' => 8])),
            'devices' => $liste($this->api('DevicesDetection.getType', $zeitraum)),
            'downloads' => $liste($this->api('Actions.getDownloads', $zeitraum + ['flat' => 1, 'filter_limit' => 10])),
            'fetched_at' => time(),
        ];
        // Berichte entstehen erst bei der stündlichen Auswertung. Ist der Bericht leer, zeigt der
        // Zähler der Rohdaten, ob schon Besuche eingelesen wurden, die nur noch nicht ausgewertet sind.
        $daten['raw_visits'] = null;
        if ((int) ($daten['summary']['nb_visits'] ?? 0) === 0) {
            try {
                // Matomo erlaubt höchstens 2880 Minuten; noch nicht ausgewertet sind ohnehin nur frische Zeilen
                $roh = $this->api('Live.getCounters', ['idSite' => $idSite, 'lastMinutes' => 2880]);
                $daten['raw_visits'] = (int) (is_array($roh) ? ($roh[0]['visits'] ?? 0) : 0);
            } catch (\Throwable) {
                // Live-Modul abgeschaltet: dann eben ohne Zähler
            }
        }

        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0770, true);
        }
        @file_put_contents($cache, json_encode($daten), LOCK_EX);

        return $daten;
    }
}
