<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Repositories\PhpSettingRepository;

/**
 * Geplante Aufgaben einer Webseite.
 *
 * Sernuvio plant selbst, statt in die Crontab zu schreiben: ein einziger
 * Eintrag in der System-Crontab ruft bin/scheduler.php auf, alles Weitere
 * steht in der Datenbank. Dadurch gibt es zu jedem Lauf Ausgabe, Dauer und
 * Rückgabewert, einen Schalter zum Abstellen und einen Knopf zum Sofortstart.
 *
 * Es gibt bewusst nur zwei Arten von Aufgaben:
 *
 *   script  eine PHP-Datei im Dokumentenverzeichnis, mit der PHP-Version der Webseite
 *   url     eine Adresse der eigenen Webseite
 *
 * Keine freie Befehlszeile. Damit kann über die Oberfläche nichts angestoßen
 * werden, was nicht ohnehin schon über eine hochgeladene PHP-Datei ginge, und
 * die Adresse kann nicht als Umweg zu fremden Diensten dienen: erlaubt ist nur
 * die eigene Domain samt ihren weiteren Hostnamen.
 */
final class CronManager
{
    public const TYPES = ['script', 'url'];

    public const STATUS_RUNNING = 'running';
    public const STATUS_OK = 'ok';
    public const STATUS_FAILED = 'failed';
    public const STATUS_TIMEOUT = 'timeout';

    public static function isEnabled(): bool
    {
        return (bool) App::config('cron.enabled', false);
    }

    /**
     * Die Zeitzone, in der geplant wird. Steht nichts in der Konfiguration,
     * gilt die des Servers.
     */
    public static function timezone(): string
    {
        $configured = trim((string) App::config('cron.timezone', ''));
        if ($configured !== '' && in_array($configured, timezone_identifiers_list(), true)) {
            return $configured;
        }

        return date_default_timezone_get();
    }

    /** Setzt die Zeitzone für diesen Lauf. Der Planer ruft das als Erstes. */
    public static function applyTimezone(): void
    {
        date_default_timezone_set(self::timezone());
    }

    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now');
    }

    /** Zeitstempel, wie sie in den Cron-Tabellen stehen: Ortszeit des Servers. */
    public static function stamp(?DateTimeImmutable $time = null): string
    {
        return ($time ?? self::now())->format('Y-m-d H:i:s');
    }

    // --- Prüfungen ---------------------------------------------------------

    public static function isValidName(string $name): bool
    {
        $name = trim($name);

        return $name !== '' && mb_strlen($name) <= 80 && preg_match('/[\x00-\x1f\x7f]/', $name) !== 1;
    }

    public static function isValidType(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /**
     * Argumente für ein Skript. Keine Shell beteiligt, trotzdem eng gehalten:
     * was hier durchkommt, taucht unverändert in der Prozessliste auf.
     */
    public static function isValidArguments(string $arguments): bool
    {
        if ($arguments === '') {
            return true;
        }

        if (strlen($arguments) > 500) {
            return false;
        }

        return preg_match('#^[A-Za-z0-9 _=:,./@+-]*$#', $arguments) === 1;
    }

    /** @return list<string> */
    public static function splitArguments(string $arguments): array
    {
        $parts = preg_split('/\s+/', trim($arguments)) ?: [];

        return array_values(array_filter($parts, static fn (string $p): bool => $p !== ''));
    }

    /**
     * Der Pfad eines Skripts, relativ zum Dokumentenverzeichnis.
     * Geprüft wird die Zeichenkette; ob die Datei da ist, sagt scriptPath().
     */
    public static function isValidScriptPath(string $path): bool
    {
        $path = ltrim(trim($path), '/');

        if ($path === '' || strlen($path) > 200) {
            return false;
        }

        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return false;
        }

        if (preg_match('#^[A-Za-z0-9_][A-Za-z0-9 _./-]*$#', $path) !== 1) {
            return false;
        }

        return str_ends_with(strtolower($path), '.php');
    }

    /**
     * Der volle Pfad des Skripts, oder null, wenn er aus dem
     * Dokumentenverzeichnis führt.
     */
    public function scriptPath(array $task, array $website): ?string
    {
        $relative = ltrim((string) $task['target'], '/');
        if (!self::isValidScriptPath($relative)) {
            return null;
        }

        $root = realpath((string) $website['document_root']);
        if ($root === false) {
            return null;
        }

        $root = rtrim($root, '/');
        $full = $root . '/' . $relative;

        // Erst die Zeichenkette, dann der aufgelöste Pfad: ein Verweis, der
        // nach draußen zeigt, fällt hier durch.
        $real = realpath($full);
        if ($real === false) {
            return null;
        }

        if ($real !== $root && !str_starts_with($real, $root . '/')) {
            return null;
        }

        return $real;
    }

    /**
     * Die Adresse, die aufgerufen wird.
     *
     * Eingeben lässt sich ein Pfad wie /cron.php?key=… oder eine vollständige
     * Adresse. In beiden Fällen muss der Hostname die Domain der Webseite oder
     * einer ihrer weiteren Hostnamen sein. Damit lässt sich über die Oberfläche
     * kein fremder oder interner Dienst abrufen.
     */
    public function url(array $task, array $website): ?string
    {
        $target = trim((string) $task['target']);
        if ($target === '' || strlen($target) > 500 || preg_match('/[\s\x00-\x1f\x7f]/', $target) === 1) {
            return null;
        }

        $scheme = (int) ($website['ssl_enabled'] ?? 0) === 1 ? 'https' : 'http';

        if (str_starts_with($target, '/')) {
            if (str_starts_with($target, '//')) {
                return null;
            }

            return $scheme . '://' . $website['domain'] . $target;
        }

        $parts = parse_url($target);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        // Keine Zugangsdaten in der Adresse, kein abweichender Port
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }

        if (!in_array(strtolower($parts['host']), $this->hostnames($website), true)) {
            return null;
        }

        return $target;
    }

    /** Domain und weitere Hostnamen der Webseite. @return list<string> */
    private function hostnames(array $website): array
    {
        $names = [strtolower((string) $website['domain'])];

        foreach (Hosting::parseAliases((string) ($website['aliases'] ?? ''), (string) $website['domain']) as $alias) {
            $names[] = strtolower($alias);
        }

        return array_values(array_unique($names));
    }

    /**
     * Was an einer Aufgabe nicht stimmt, in Worten. Leer heißt: alles in Ordnung.
     * Wird beim Speichern und vor jedem Lauf gefragt.
     */
    public function problem(array $task, array $website): string
    {
        if (!self::isValidType((string) $task['type'])) {
            return t('msg.unbekannte_art_von_aufgabe');
        }

        if (!CronExpression::isValid((string) $task['schedule'])) {
            return CronExpression::problem((string) $task['schedule']);
        }

        if ((string) $task['type'] === 'script') {
            if (SiteIsolation::enabled($website)) {
                return t('isolation.script');
            }
            if (!self::isValidScriptPath((string) $task['target'])) {
                return t('msg.der_pfad_des_skripts_passt_nicht_erwartet');
            }

            if (!self::isValidArguments((string) ($task['arguments'] ?? ''))) {
                return t('msg.die_argumente_enthalten_zeichen_die_nicht');
            }

            if ($this->scriptPath($task, $website) === null) {
                return t('msg.die_datei_gibt_es_im_dokumentenverzeichnis');
            }

            return '';
        }

        if ($this->url($task, $website) === null) {
            return t('msg.die_adresse_passt_nicht_erlaubt_sind_nur_a');
        }

        return '';
    }

    // --- Ausführen ---------------------------------------------------------

    /**
     * Führt eine Aufgabe aus und gibt zurück, was dabei herauskam.
     *
     * @return array{status: string, exit_code: ?int, duration_ms: int, output: string}
     */
    public function run(array $task, array $website): array
    {
        $begin = microtime(true);
        $timeout = max(5, (int) App::config('cron.timeout', 300));

        $problem = $this->problem($task, $website);
        if ($problem !== '') {
            return [
                'status' => self::STATUS_FAILED,
                'exit_code' => null,
                'duration_ms' => (int) round((microtime(true) - $begin) * 1000),
                'output' => $problem,
            ];
        }

        $result = (string) $task['type'] === 'script'
            ? $this->runScript($task, $website, $timeout)
            : $this->fetchUrl($task, $website, $timeout);

        $result['duration_ms'] = (int) round((microtime(true) - $begin) * 1000);
        $result['output'] = $this->trim($result['output']);

        return $result;
    }

    /**
     * Ein PHP-Skript mit der PHP-Version der Webseite. Argumente gehen als
     * Liste an proc_open, es ist keine Shell beteiligt.
     *
     * Das Skript ist Code des Kunden. Es läuft deshalb über den Helfer
     * sernuvio-sitetool als Konto der Webseite, bei nicht isolierten als
     * Webserver-Benutzer. Als Benutzer der Oberfläche käme es an den Schlüssel,
     * die Datenbank und die root-Helfer. Direkt gestartet wird nur, wenn beide
     * derselbe Benutzer sind (--keep-web-user): Dann gibt es nichts abzugeben.
     *
     * @return array{status: string, exit_code: ?int, duration_ms: int, output: string}
     */
    private function runScript(array $task, array $website, int $timeout): array
    {
        $script = (string) $this->scriptPath($task, $website);
        $binary = $this->phpBinary((string) ($website['php_version'] ?? ''));

        if ($binary === null) {
            return [
                'status' => self::STATUS_FAILED,
                'exit_code' => null,
                'duration_ms' => 0,
                'output' => t('msg.kein_php_fuer_version_gefunden', ['v1' => (string) ($website['php_version'] ?? '')]),
            ];
        }

        // Dieselben Grenzen wie im Browser: die .user.ini gilt nur für den
        // Webserver, eine Aufgabe liefe sonst mit anderem Speicherlimit als
        // dieselbe Datei im Browser.
        $einstellungen = [];

        if (PhpSettings::isEnabled()) {
            $einstellungen = PhpSettings::cliArguments(
                (new PhpSettingRepository())->forWebsite((int) ($task['website_id'] ?? 0))
            );
        }
        $argumente = self::splitArguments((string) ($task['arguments'] ?? ''));

        if (!SiteIsolation::enabled($website) && self::runsAsWebUser()) {
            // Im Verzeichnis des Skripts starten: viele Anwendungen erwarten das
            $result = $this->exec(array_merge([$binary], $einstellungen, [$script], $argumente), dirname($script), $timeout);
        } else {
            $result = $this->exec(['sudo', '-n', MalwareScan::HELPER], null, $timeout + 20, [
                MalwareScan::REQUEST_VAR => self::scriptRequest($website, $script, $argumente, $einstellungen, $timeout),
            ]);
        }

        return [
            'status' => $this->statusFor($result['code']),
            'exit_code' => $result['code'],
            'duration_ms' => 0,
            'output' => $result['output'],
        ];
    }

    /**
     * Läuft das Panel selbst als Webserver-Benutzer? Nur dann gibt es keine Rechte abzugeben. Im Zweifel nein:
     * Dann scheitert die Aufgabe am Helfer, statt mit den Rechten des Panels zu laufen.
     */
    private static function runsAsWebUser(): bool
    {
        $marke = (string) @file_get_contents('/etc/sernuvio/web-user');
        $ini = @parse_ini_file('/etc/sernuvio/sitetool.ini', false, INI_SCANNER_RAW) ?: [];
        $web = trim($marke !== '' ? $marke : (string) ($ini['web_user'] ?? ''));
        $konto = $web !== '' && function_exists('posix_getpwnam') ? posix_getpwnam($web) : false;

        return $konto !== false && $konto['uid'] !== 0 && $konto['uid'] === posix_geteuid();
    }

    /**
     * Der Auftrag an den Helfer. Der prüft jede Angabe noch einmal.
     *
     * @param list<string> $argumente
     * @param list<string> $einstellungen im Wechsel -d und name=wert
     */
    public static function scriptRequest(array $website, string $script, array $argumente, array $einstellungen, int $timeout): string
    {
        $wurzel = (string) realpath((string) $website['document_root']);
        $ini = [];
        foreach ($einstellungen as $eintrag) {
            if (str_contains($eintrag, '=')) {
                [$name, $wert] = explode('=', $eintrag, 2);
                $ini[$name] = $wert;
            }
        }

        return json_encode([
            'action' => 'cron-script',
            'id' => (int) $website['id'],
            'domain' => SiteIsolation::origin($website),
            'host' => (string) $website['domain'],
            'scope' => SiteIsolation::enabled($website) ? 'site' : 'web',
            'root' => $wurzel,
            'script' => ltrim(substr($script, strlen($wurzel)), '/'),
            'args' => $argumente,
            'ini' => (object) $ini,
            'version' => (string) ($website['php_version'] ?? ''),
            'timeout' => $timeout,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** Höchstens so vielen Umleitungen wird gefolgt, jede einzeln geprüft. */
    private const MAX_REDIRECTS = 3;

    /**
     * Eine Adresse der eigenen Webseite abrufen. Alles ab 400 gilt als
     * fehlgeschlagen, der Rest der Antwort landet gekürzt im Verlauf.
     *
     * Umleitungen folgt der Abruf nicht von selbst: jedes Ziel muss wieder eine
     * Adresse der eigenen Webseite sein (url(), also nur http/https, eigene
     * Hostnamen, kein Port, keine Zugangsdaten). Vorher folgte cURL jeder
     * Umleitung — eine Seite der Webseite, die auf http://127.0.0.1:8081/ oder
     * 169.254.169.254 umleitet, hätte interne Dienste des Servers abfragen und
     * deren Antwort im Verlauf der Aufgabe sichtbar machen können (SSRF).
     *
     * @return array{status: string, exit_code: ?int, duration_ms: int, output: string}
     */
    private function fetchUrl(array $task, array $website, int $timeout): array
    {
        $url = (string) $this->url($task, $website);
        $agent = 'Sernuvio-Cron/' . App::config('version', '0');
        $ende = microtime(true) + $timeout;
        $weg = [];

        for ($sprung = 0; $sprung <= self::MAX_REDIRECTS; $sprung++) {
            $weg[] = $url;
            $rest = max(1, (int) ceil($ende - microtime(true)));
            $host = (string) parse_url($url, PHP_URL_HOST);
            $adressen = self::allowedAddresses(self::resolve($host), self::ownAddresses(),
                array_values(array_map(strval(...), (array) App::config('cron.allowed_networks', []))));
            if ($adressen === []) {
                return ['status' => self::STATUS_FAILED, 'exit_code' => null, 'duration_ms' => 0,
                    'output' => implode(' → ', $weg) . "\n" . t('cron.private_address', ['host' => $host])];
            }
            $antwort = function_exists('curl_init')
                ? $this->requestCurl($url, $agent, $rest, $adressen)
                : $this->requestStream($url, $agent, $rest);

            if ($antwort['error'] !== null) {
                return ['status' => self::STATUS_FAILED, 'exit_code' => null, 'duration_ms' => 0,
                    'output' => implode(' → ', $weg) . "\n" . $antwort['error']];
            }

            $code = $antwort['code'];
            if ($code >= 300 && $code < 400 && $antwort['location'] !== '') {
                $naechste = $this->url(['target' => self::absolute($antwort['location'], $url)], $website);
                if ($naechste === null) {
                    return ['status' => self::STATUS_FAILED, 'exit_code' => $code, 'duration_ms' => 0,
                        'output' => t('msg.http_umleitung_auf_eine_adresse_ausserhal', ['v1' => implode(' → ', $weg), 'v2' => $code, 'v3' => mb_substr($antwort['location'], 0, 200)])];
                }
                $url = $naechste;
                continue;
            }

            return [
                'status' => $code >= 400 || $code === 0 ? self::STATUS_FAILED : self::STATUS_OK,
                'exit_code' => $code,
                'duration_ms' => 0,
                'output' => implode(' → ', $weg) . ' → HTTP ' . $code . "\n" . $antwort['body'],
            ];
        }

        return ['status' => self::STATUS_FAILED, 'exit_code' => null, 'duration_ms' => 0,
            'output' => implode(' → ', $weg) . "\nZu viele Umleitungen."];
    }

    /**
     * Den Namen bestimmt der Kunde über sein DNS. Zeigt er auf ein internes System, wäre der Planer der Weg
     * dorthin. Erlaubt sind öffentliche Adressen, die dieses Servers (Webseiten hinter einem Router lösen intern
     * oft so auf) und was in cron.allowed_networks steht, etwa das private Netz eines Verteilers.
     *
     * @param list<string> $addresses
     * @param list<string> $own
     * @param list<string> $networks
     * @return list<string>
     */
    public static function allowedAddresses(array $addresses, array $own, array $networks = []): array
    {
        return array_values(array_filter($addresses, static fn (string $ip): bool =>
            filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            || AdminNetworks::isLoopback($ip) || in_array($ip, $own, true) || AdminNetworks::contains($ip, $networks)));
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false) {
            return [trim($host, '[]')];
        }
        $adressen = gethostbynamel($host) ?: []; // liest auch /etc/hosts
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $eintrag) {
            $adressen[] = (string) ($eintrag['ipv6'] ?? '');
        }

        return array_values(array_unique(array_filter($adressen)));
    }

    /** @return list<string> */
    private static function ownAddresses(): array
    {
        $adressen = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $schnittstelle) {
            foreach ((array) ($schnittstelle['unicast'] ?? []) as $eintrag) {
                $adressen[] = (string) ($eintrag['address'] ?? '');
            }
        }

        return array_values(array_filter($adressen));
    }

    /** Ein Abruf ohne Umleitungen über cURL, fest an die geprüften Adressen. @param list<string> $addresses @return array{code: int, body: string, location: string, error: ?string} */
    private function requestCurl(string $url, string $agent, int $timeout, array $addresses): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['code' => 0, 'body' => '', 'location' => '', 'error' => t('msg.die_adresse_liess_sich_nicht_aufrufen')];
        }

        // Gelesen wird höchstens, was aufbewahrt wird: Eine endlose Antwort füllte sonst den Speicher
        $grenze = max(4096, (int) App::config('cron.max_output_bytes', 65536));
        $text = '';
        $voll = false;
        $host = (string) parse_url($url, PHP_URL_HOST);
        $port = str_starts_with(strtolower($url), 'https:') ? 443 : 80;
        $ziele = array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $addresses);
        curl_setopt_array($handle, [
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . implode(',', $ziele)],
            CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function ($_, string $stueck) use (&$text, &$voll, $grenze): int {
                $text .= substr($stueck, 0, $grenze + 1 - strlen($text));
                $voll = strlen($text) > $grenze;

                return $voll ? 0 : strlen($stueck);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(30, $timeout),
            CURLOPT_USERAGENT => $agent,
        ]);

        // Nur http und https. Die Schreibweise mit Zeichenkette gibt es erst ab curl 7.85.
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            @curl_setopt($handle, CURLOPT_PROTOCOLS_STR, 'http,https');
        } elseif (defined('CURLPROTO_HTTP')) {
            @curl_setopt($handle, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }

        $body = curl_exec($handle) === true || $voll ? $text : false;
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = (string) (curl_getinfo($handle, CURLINFO_REDIRECT_URL) ?: '');
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            return ['code' => 0, 'body' => '', 'location' => '',
                'error' => $error !== '' ? $error : t('msg.die_adresse_war_nicht_erreichbar')];
        }

        return ['code' => $code, 'body' => (string) $body, 'location' => $location, 'error' => null];
    }

    /** Ein Abruf ohne Umleitungen über die Streams von PHP. @return array{code: int, body: string, location: string, error: ?string} */
    private function requestStream(string $url, string $agent, int $timeout): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'user_agent' => $agent,
        ]]);

        $body = @file_get_contents($url, false, $context, 0, max(4096, (int) App::config('cron.max_output_bytes', 65536)) + 1);
        $code = 0;
        $location = '';

        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                $code = (int) $match[1];
            } elseif (preg_match('#^Location:\s*(\S+)#i', $header, $match) === 1) {
                $location = $match[1];
            }
        }

        if ($body === false) {
            return ['code' => 0, 'body' => '', 'location' => '', 'error' => t('msg.die_adresse_war_nicht_erreichbar')];
        }

        return ['code' => $code, 'body' => $body, 'location' => $location, 'error' => null];
    }

    /** Ziel einer Umleitung als vollständige Adresse; relative Angaben gegen die bisherige Adresse. */
    private static function absolute(string $location, string $base): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) === 1 || str_starts_with($location, '//')) {
            return $location;
        }
        $teile = parse_url($base);
        $anfang = ($teile['scheme'] ?? 'http') . '://' . ($teile['host'] ?? '');
        if (str_starts_with($location, '/')) {
            return $anfang . $location;
        }
        $pfad = (string) ($teile['path'] ?? '/');

        return $anfang . substr($pfad, 0, (int) strrpos($pfad, '/') + 1) . $location;
    }

    private function statusFor(int $code): string
    {
        if ($code === 0) {
            return self::STATUS_OK;
        }

        return $code === 124 ? self::STATUS_TIMEOUT : self::STATUS_FAILED;
    }

    /** Das PHP der Webseite. Fehlt die Version, gilt das PHP dieses Prozesses. */
    public function phpBinary(string $version): ?string
    {
        if ($version !== '' && PhpManager::isValidVersion($version)) {
            try {
                $manager = new PhpManager();
                $binary = $manager->expand((string) $manager->profile()['cli_binary'], $version);

                if (is_string($binary) && is_executable($binary)) {
                    return $binary;
                }
            } catch (RuntimeException) {
                // Kein Profil: dann eben das PHP dieses Prozesses
            }
        }

        return App::phpCli();
    }

    /**
     * Programm ohne Shell ausführen, mit Frist.
     *
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function exec(array $args, ?string $cwd, int $timeout, array $env = []): array
    {
        return ProcessRunner::run($args, $cwd, $env + [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
            'HOME' => $cwd ?? '/tmp',
            // Damit ein Skript erkennen kann, woher es gestartet wurde
            'SERNUVIO_CRON' => '1',
        ], $timeout, max(4096, (int) App::config('cron.max_output_bytes', 65536)),
            t('msg.das_programm_liess_sich_nicht_starten', ['v1' => ($args[0] ?? '')]));
    }

    private function trim(string $output): string
    {
        $limit = max(4096, (int) App::config('cron.max_output_bytes', 65536));
        $output = rtrim($output);

        if (strlen($output) <= $limit) {
            return $output;
        }

        return t('msg.gekuerzt', ['v1' => mb_strcut($output, 0, $limit)]);
    }

    // --- Lebenszeichen des Planers ----------------------------------------

    public function runDir(): string
    {
        $dir = rtrim((string) App::config('cron.run_dir', ''), '/');
        if ($dir === '') {
            throw new RuntimeException(t('msg.kein_arbeitsverzeichnis_konfiguriert_cron'));
        }

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('msg.arbeitsverzeichnis_konnte_nicht_angelegt_w', ['v1' => $dir]));
        }

        return $dir;
    }

    /** Der Planer hinterlässt bei jedem Takt die aktuelle Zeit. */
    public function beat(DateTimeImmutable $time): void
    {
        file_put_contents($this->runDir() . '/heartbeat', self::stamp($time), LOCK_EX);
    }

    public function lastBeat(): ?DateTimeImmutable
    {
        $file = $this->runDir() . '/heartbeat';
        if (!is_file($file)) {
            return null;
        }

        $text = trim((string) file_get_contents($file));
        $time = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $text);

        return $time === false ? null : $time;
    }

    /** Läuft der Planer? Sonst fehlt der Eintrag in der System-Crontab. */
    public function schedulerAlive(): bool
    {
        $last = $this->lastBeat();
        if ($last === null) {
            return false;
        }

        $minutes = max(2, (int) App::config('cron.heartbeat_warn_minutes', 15));

        return $last->getTimestamp() >= self::now()->getTimestamp() - $minutes * 60;
    }

    /**
     * Startet eine einzelne Aufgabe abgekoppelt. Die Oberfläche wartet dadurch
     * nicht auf einen Lauf, der Minuten dauern darf.
     */
    public function startTask(int $taskId): void
    {
        $command = trim((string) App::config('cron.scheduler_command', ''));
        if ($command === '' || $taskId <= 0) {
            throw new RuntimeException(t('msg.kein_planer_konfiguriert_cron_scheduler_co'));
        }

        $handle = popen($command . ' --task=' . $taskId . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    // --- Warteschlange ------------------------------------------------------
    //
    // Fällige Aufgaben laufen nicht mehr nacheinander im Takt des Planers: Eine einzige langsame hielt sonst alle
    // anderen auf, samt Sicherungen und Meldungen. Der Planer legt je Aufgabe eine leere Datei ab und startet
    // Arbeiter (scheduler.php --worker). Höchstens WORKERS laufen zugleich, je Webseite einer.

    public const WORKERS = 6;

    private function queueDir(): string
    {
        $dir = $this->runDir() . '/queue';
        if (!is_dir($dir) && !@mkdir($dir, 0750) && !is_dir($dir)) {
            throw new RuntimeException(t('msg.arbeitsverzeichnis_konnte_nicht_angelegt_w', ['v1' => $dir]));
        }

        return $dir;
    }

    /** Eine Aufgabe einreihen. Der Name macht sie eindeutig: Zweimal eingereiht läuft sie einmal. */
    public function enqueue(int $taskId, int $websiteId): void
    {
        touch($this->queueDir() . '/' . $websiteId . '-' . $taskId);
    }

    /** Webseite gelöscht: Eingereihtes nicht mehr starten. */
    public function forgetWebsite(int $websiteId): void
    {
        array_map('unlink', glob($this->queueDir() . '/' . $websiteId . '-*') ?: []);
    }

    public function queued(): int
    {
        return count(glob($this->queueDir() . '/*-*') ?: []);
    }

    /** Arbeiter starten. False, wenn das hier nicht geht; dann arbeitet der Planer die Aufgaben selbst ab. */
    public function startWorkers(): bool
    {
        if (!function_exists('popen')) {
            return false;
        }
        $command = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/scheduler.php');
        for ($i = min(self::WORKERS, $this->queued()); $i > 0; $i--) {
            $handle = popen($command . ' --worker > /dev/null 2>&1 &', 'r');
            if ($handle === false) {
                return false;
            }
            pclose($handle);
        }

        return true;
    }

    /** Eingereihte Aufgaben abarbeiten, bis nichts mehr zu holen ist. @param callable(int): mixed $run bekommt die Aufgabe */
    public function work(callable $run): void
    {
        $platz = null;
        for ($i = 0; $i < self::WORKERS && $platz === null; $i++) {
            $platz = self::lock($this->runDir() . '/worker-' . $i . '.lock');
        }
        if ($platz === null) {
            return;
        }
        do {
            $etwas = false;
            foreach (glob($this->queueDir() . '/*-*') ?: [] as $datei) {
                if (preg_match('/^(\d+)-(\d+)$/D', basename($datei), $m) !== 1) {
                    @unlink($datei);
                    continue;
                }
                $webseite = self::lock($this->runDir() . '/website-' . $m[1] . '.lock');
                if ($webseite === null) {
                    continue; // deren Arbeiter sieht danach selbst noch einmal nach
                }
                // Wer die Datei entfernt, dem gehört die Aufgabe
                if (@unlink($datei)) {
                    $etwas = true;
                    $run((int) $m[2]);
                }
                fclose($webseite);
            }
        } while ($etwas);
        fclose($platz);
    }

    /** @return resource|null */
    private static function lock(string $datei)
    {
        $griff = @fopen($datei, 'ce');
        if ($griff === false) {
            return null;
        }
        if (!flock($griff, LOCK_EX | LOCK_NB)) {
            fclose($griff);

            return null;
        }

        return $griff;
    }

    /** Die Zeile, die in die System-Crontab gehört. Steht so in der Oberfläche. */
    public static function crontabLine(): string
    {
        return '* * * * * ' . App::phpCli() . ' ' . App::root() . '/bin/scheduler.php';
    }
}
