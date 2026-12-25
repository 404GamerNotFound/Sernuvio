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
            return 'Unbekannte Art von Aufgabe.';
        }

        if (!CronExpression::isValid((string) $task['schedule'])) {
            return CronExpression::problem((string) $task['schedule']);
        }

        if ((string) $task['type'] === 'script') {
            if (SiteIsolation::enabled($website)) {
                return t('isolation.script');
            }
            if (!self::isValidScriptPath((string) $task['target'])) {
                return 'Der Pfad des Skripts passt nicht. Erwartet wird eine .php-Datei im Dokumentenverzeichnis.';
            }

            if (!self::isValidArguments((string) ($task['arguments'] ?? ''))) {
                return 'Die Argumente enthalten Zeichen, die nicht erlaubt sind.';
            }

            if ($this->scriptPath($task, $website) === null) {
                return 'Die Datei gibt es im Dokumentenverzeichnis nicht.';
            }

            return '';
        }

        if ($this->url($task, $website) === null) {
            return 'Die Adresse passt nicht. Erlaubt sind nur Adressen dieser Webseite.';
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
                'output' => 'Kein PHP für Version "' . (string) ($website['php_version'] ?? '') . '" gefunden.',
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

        $args = array_merge(
            [$binary],
            $einstellungen,
            [$script],
            self::splitArguments((string) ($task['arguments'] ?? ''))
        );

        // Im Verzeichnis des Skripts starten: viele Anwendungen erwarten das
        $result = $this->exec($args, dirname($script), $timeout);

        return [
            'status' => $this->statusFor($result['code']),
            'exit_code' => $result['code'],
            'duration_ms' => 0,
            'output' => $result['output'],
        ];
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
            $antwort = function_exists('curl_init')
                ? $this->requestCurl($url, $agent, $rest)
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
                        'output' => implode(' → ', $weg) . ' → HTTP ' . $code . "\n"
                            . 'Umleitung auf eine Adresse außerhalb der Webseite wird nicht verfolgt: '
                            . mb_substr($antwort['location'], 0, 200)];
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

    /** Ein Abruf ohne Umleitungen über cURL. @return array{code: int, body: string, location: string, error: ?string} */
    private function requestCurl(string $url, string $agent, int $timeout): array
    {
        $handle = curl_init($url);
        if ($handle === false) {
            return ['code' => 0, 'body' => '', 'location' => '', 'error' => 'Die Adresse ließ sich nicht aufrufen.'];
        }

        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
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

        $body = curl_exec($handle);
        $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $location = (string) (curl_getinfo($handle, CURLINFO_REDIRECT_URL) ?: '');
        $error = curl_error($handle);
        curl_close($handle);

        if ($body === false) {
            return ['code' => 0, 'body' => '', 'location' => '',
                'error' => $error !== '' ? $error : 'Die Adresse war nicht erreichbar.'];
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

        $body = @file_get_contents($url, false, $context);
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
            return ['code' => 0, 'body' => '', 'location' => '', 'error' => 'Die Adresse war nicht erreichbar.'];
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
    private function exec(array $args, ?string $cwd, int $timeout): array
    {
        return ProcessRunner::run($args, $cwd, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
            'HOME' => $cwd ?? '/tmp',
            // Damit ein Skript erkennen kann, woher es gestartet wurde
            'SERNUVIO_CRON' => '1',
        ], $timeout, max(4096, (int) App::config('cron.max_output_bytes', 65536)),
            'Das Programm ließ sich nicht starten: ' . ($args[0] ?? ''));
    }

    private function trim(string $output): string
    {
        $limit = max(4096, (int) App::config('cron.max_output_bytes', 65536));
        $output = rtrim($output);

        if (strlen($output) <= $limit) {
            return $output;
        }

        return mb_strcut($output, 0, $limit) . "\n[…gekürzt]";
    }

    // --- Lebenszeichen des Planers ----------------------------------------

    public function runDir(): string
    {
        $dir = rtrim((string) App::config('cron.run_dir', ''), '/');
        if ($dir === '') {
            throw new RuntimeException('Kein Arbeitsverzeichnis konfiguriert (cron.run_dir).');
        }

        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Arbeitsverzeichnis konnte nicht angelegt werden: ' . $dir);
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
            throw new RuntimeException('Kein Planer konfiguriert (cron.scheduler_command).');
        }

        $handle = popen($command . ' --task=' . $taskId . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /** Die Zeile, die in die System-Crontab gehört. Steht so in der Oberfläche. */
    public static function crontabLine(): string
    {
        return '* * * * * ' . App::phpCli() . ' ' . App::root() . '/bin/scheduler.php';
    }
}
