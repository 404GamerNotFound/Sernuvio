<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\NodeAppRepository;
use Throwable;

/**
 * Node.js-Anwendungen je Webseite.
 *
 * **Zwei Arten von Arbeit.** `npm ci`/`npm install` und `npm run build`
 * dauern Minuten und laufen deshalb als Auftrag über die Mechanik von
 * PackageJobs — eingereiht, abgekoppelt, mit laufendem Protokoll. Starten,
 * Stoppen, Zustand und Journal dauern Sekunden und laufen direkt.
 *
 * **Nur isolierte Webseiten.** Eine Anwendung, die dauerhaft läuft, braucht
 * ein eigenes Konto. Ohne Isolation bliebe der Webserver-Benutzer, den sich
 * alle Webseiten teilen — ein Node-Prozess darunter läse jede andere
 * Webseite mit. Deshalb gibt es hier, anders als bei Composer und Python,
 * keinen Weg über den Webserver-Benutzer.
 *
 * **Wie Anfragen ankommen.** Die Anwendung lauscht auf 127.0.0.1 und einem
 * Port aus dem Bereich in /etc/sernuvio/node.ini. Solange sie eingeschaltet
 * ist (`enabled`), reicht der Webserver alles an sie weiter, außer dem
 * Prüfpfad für Zertifikate und den eigenen Fehlerseiten; siehe
 * `proxyPort()` und die beiden Vorlagen in resources/vhost.
 *
 * **Die Grenze liegt im Helfer** deploy/sernuvio-node: er leitet Konto und
 * Verzeichnis selbst ab, prüft Port, Startdatei und Umgebung noch einmal und
 * schreibt die systemd-Unit. Was hier geprüft wird, fängt Tippfehler ab und
 * sorgt für verständliche Meldungen.
 */
final class NodeApps extends PackageJobs
{
    protected const HELPER = '/usr/local/sbin/sernuvio-node';
    protected const SETTINGS = '/etc/sernuvio/node.ini';
    protected const REQUEST_VAR = 'SERNUVIO_NODE';
    protected const NAME = 'nodejs';
    protected const BINARY_KEY = 'node';
    protected const JOBS = 'nodejs-jobs';
    protected const TIMEOUT = 1200;

    /** Dienst-Vorgänge: direkt, ohne Auftrag. */
    public const SERVICE = ['start', 'restart', 'stop', 'disable'];

    public const MODES = ['file', 'npm'];

    /** Dieselbe Liste wie im Helfer: das setzt die Unit selbst. */
    public const RESERVED_ENV = ['PORT', 'HOST', 'HOME', 'USER', 'LOGNAME', 'PATH', 'SHELL', 'NODE_ENV',
        'LD_PRELOAD', 'LD_LIBRARY_PATH', 'NOTIFY_SOCKET', 'INVOCATION_ID'];

    public const MAX_ENV = 50;

    /** @return list<string> */
    public static function actions(): array
    {
        return ['install', 'build'];
    }

    /** npm kennt hier keine einzelnen Pakete: was gebraucht wird, steht in package.json. */
    public static function validPackage(string $name): bool
    {
        return false;
    }

    protected static function needPackages(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    protected static function payload(array $website, array $job): array
    {
        return ['app' => self::helperApp(self::config($website))];
    }

    /** Ein eigenes Konto gibt es nur mit Isolation (oder auf dem Knoten, der das selbst prüft). */
    public static function hasAccount(array $website): bool
    {
        return self::isRemote($website) || SiteIsolation::enabled($website);
    }

    public static function unavailableReason(array $website): string
    {
        if (!self::isRemote($website) && !SiteIsolation::enabled($website)) {
            return t('nodejs.needs_isolation');
        }
        if (!self::isRemote($website) && self::installed() && self::binary() === null) {
            return t('nodejs.binary_missing');
        }

        return parent::unavailableReason($website);
    }

    // --- Einstellungen --------------------------------------------------------

    /** @return array{0: int, 1: int} */
    public static function portRange(): array
    {
        $min = (int) (self::setting('port_min') ?? 31000);
        $max = (int) (self::setting('port_max') ?? 31999);
        if ($min < 1024 || $max > 65535 || $min > $max) {
            return [31000, 31999];
        }

        return [$min, $max];
    }

    public static function memoryMax(): int
    {
        return max(64, min(65536, (int) (self::setting('memory_max') ?? 1024)));
    }

    /** @return array{app_dir: string, mode: string, entry: string, script: string, memory: int, env: array<string, string>, port: ?int, enabled: bool, configured: bool} */
    public static function defaults(): array
    {
        return ['app_dir' => '', 'mode' => 'file', 'entry' => 'server.js', 'script' => 'start',
            'memory' => min(512, self::memoryMax()), 'env' => [], 'port' => null, 'enabled' => false, 'configured' => false];
    }

    /**
     * Die Einstellungen einer lokalen Webseite, Umgebung entschlüsselt.
     *
     * @param array<string, mixed> $website
     * @return array{app_dir: string, mode: string, entry: string, script: string, memory: int, env: array<string, string>, port: ?int, enabled: bool, configured: bool}
     */
    public static function config(array $website): array
    {
        $zeile = (new NodeAppRepository())->forWebsite((int) $website['id']);
        if ($zeile === null) {
            return self::defaults();
        }
        $env = [];
        if ((string) $zeile['env'] !== '') {
            try {
                $daten = json_decode(Crypto::decrypt((string) $zeile['env']), true);
                $env = is_array($daten) ? array_map('strval', $daten) : [];
            } catch (Throwable) {
                $env = [];
            }
        }

        return [
            'app_dir' => (string) $zeile['app_dir'],
            'mode' => in_array($zeile['mode'], self::MODES, true) ? (string) $zeile['mode'] : 'file',
            'entry' => (string) $zeile['entry'],
            'script' => (string) $zeile['script'],
            'memory' => (int) $zeile['memory'],
            'env' => $env,
            'port' => (int) $zeile['port'],
            'enabled' => (bool) $zeile['enabled'],
            'configured' => true,
        ];
    }

    /**
     * Eingaben prüfen. Dieselben Muster wie im Helfer.
     *
     * @param array<string, mixed> $input app_dir, mode, entry, script, memory, env (Text oder Liste)
     * @return array{app_dir: string, mode: string, entry: string, script: string, memory: int, env: array<string, string>}
     */
    public static function validate(array $input): array
    {
        $dir = trim(str_replace('\\', '/', (string) ($input['app_dir'] ?? '')), " /");
        if (!self::validDir($dir)) {
            throw new RuntimeException(t('nodejs.invalid_dir'));
        }
        $mode = (string) ($input['mode'] ?? 'file');
        if (!in_array($mode, self::MODES, true)) {
            throw new RuntimeException(t('nodejs.invalid_mode'));
        }
        $entry = trim((string) ($input['entry'] ?? ''));
        $script = trim((string) ($input['script'] ?? ''));
        if ($mode === 'file' && !self::validEntry($entry)) {
            throw new RuntimeException(t('nodejs.invalid_entry'));
        }
        if ($mode === 'npm' && !self::validScript($script)) {
            throw new RuntimeException(t('nodejs.invalid_script'));
        }
        $memory = (int) ($input['memory'] ?? 512);
        if ($memory < 64 || $memory > self::memoryMax()) {
            throw new RuntimeException(t('nodejs.invalid_memory', ['max' => self::memoryMax()]));
        }
        $env = $input['env'] ?? [];
        $env = is_string($env) ? self::parseEnv($env) : self::checkEnv(is_array($env) ? $env : []);

        return [
            'app_dir' => $dir,
            'mode' => $mode,
            'entry' => $entry === '' ? 'server.js' : $entry,
            'script' => $script === '' ? 'start' : $script,
            'memory' => $memory,
            'env' => $env,
        ];
    }

    public static function validDir(string $dir): bool
    {
        if ($dir === '') {
            return true;
        }
        if (strlen($dir) > 200) {
            return false;
        }
        foreach (explode('/', $dir) as $segment) {
            if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,63}$/D', $segment) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function validEntry(string $entry): bool
    {
        if ($entry === '' || strlen($entry) > 200 || str_starts_with($entry, '-')) {
            return false;
        }
        if (preg_match('#^[A-Za-z0-9_][A-Za-z0-9._-]*(/[A-Za-z0-9_][A-Za-z0-9._-]*)*\.(js|mjs|cjs)$#D', $entry) !== 1) {
            return false;
        }

        return preg_match('#(^|/)\.\.?(/|$)#', $entry) !== 1;
    }

    public static function validScript(string $script): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9:_.-]{0,39}$/D', $script) === 1;
    }

    /**
     * Umgebungsvariablen aus dem Textfeld: KEY=wert je Zeile, # für Kommentare.
     *
     * @return array<string, string>
     */
    public static function parseEnv(string $text): array
    {
        $env = [];
        foreach (preg_split('/\R/', $text) ?: [] as $nummer => $zeile) {
            $zeile = trim($zeile);
            if ($zeile === '' || str_starts_with($zeile, '#')) {
                continue;
            }
            if (str_starts_with($zeile, 'export ')) {
                $zeile = ltrim(substr($zeile, 7));
            }
            $teile = explode('=', $zeile, 2);
            if (count($teile) !== 2) {
                throw new RuntimeException(t('nodejs.invalid_env_line', ['line' => $nummer + 1]));
            }
            $wert = trim($teile[1]);
            // Anführungszeichen außen herum sind Schreibweise, nicht Inhalt
            if (strlen($wert) >= 2 && ($wert[0] === '"' || $wert[0] === "'") && $wert[strlen($wert) - 1] === $wert[0]) {
                $wert = substr($wert, 1, -1);
            }
            $env[trim($teile[0])] = $wert;
        }

        return self::checkEnv($env);
    }

    /**
     * @param array<mixed, mixed> $env
     * @return array<string, string>
     */
    public static function checkEnv(array $env): array
    {
        if (count($env) > self::MAX_ENV) {
            throw new RuntimeException(t('nodejs.too_many_env', ['max' => self::MAX_ENV]));
        }
        $sauber = [];
        foreach ($env as $name => $wert) {
            $name = (string) $name;
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
                throw new RuntimeException(t('nodejs.invalid_env_name', ['name' => mb_substr($name, 0, 64)]));
            }
            if (in_array(strtoupper($name), self::RESERVED_ENV, true)) {
                throw new RuntimeException(t('nodejs.reserved_env', ['name' => $name]));
            }
            if (!is_scalar($wert) || strlen((string) $wert) > 4096 || preg_match('/[\x00\r\n]/', (string) $wert) === 1) {
                throw new RuntimeException(t('nodejs.invalid_env_value', ['name' => $name]));
            }
            $sauber[$name] = (string) $wert;
        }

        return $sauber;
    }

    /** @param array<string, string> $env */
    public static function envText(array $env): string
    {
        $zeilen = [];
        foreach ($env as $name => $wert) {
            $zeilen[] = $name . '=' . $wert;
        }

        return implode("\n", $zeilen);
    }

    /**
     * Was der Helfer zum Starten braucht.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function helperApp(array $config): array
    {
        return [
            'dir' => (string) $config['app_dir'],
            'mode' => (string) $config['mode'],
            'entry' => (string) $config['entry'],
            'script' => (string) $config['script'],
            'port' => $config['port'] === null ? null : (int) $config['port'],
            'memory' => (int) $config['memory'],
            'env' => (object) $config['env'],
        ];
    }

    /**
     * Einstellungen speichern. Läuft die Anwendung, startet sie neu, damit
     * die Änderung greift.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $input
     * @return string leer heißt: geklappt; sonst ein Hinweis (der Neustart scheiterte)
     */
    public static function saveConfig(array $website, array $input): string
    {
        if (!self::allowedOnWebsite($website)) {
            throw new RuntimeException(t('nodejs.not_allowed'));
        }
        $daten = self::validate($input);
        if (self::isRemote($website)) {
            $antwort = ClusterHosting::request($website, 'nodejs-config', ['config' => $daten + ['env' => (object) $daten['env']]]);

            return (string) ($antwort['warning'] ?? '');
        }
        $repository = new NodeAppRepository();
        $bisher = $repository->forWebsite((int) $website['id']);
        $port = $bisher === null ? null : (int) $bisher['port'];
        if ($port === null) {
            [$min, $max] = self::portRange();
            $port = $repository->freePort($min, $max);
            if ($port === null) {
                throw new RuntimeException(t('nodejs.no_port'));
            }
        }
        $repository->save((int) $website['id'], [
            'app_dir' => $daten['app_dir'], 'mode' => $daten['mode'], 'entry' => $daten['entry'],
            'script' => $daten['script'], 'memory' => $daten['memory'],
            'env' => $daten['env'] === [] ? '' : Crypto::encrypt((string) json_encode($daten['env'], JSON_THROW_ON_ERROR)),
        ], $port);

        if ($bisher !== null && (bool) $bisher['enabled']) {
            $ergebnis = self::service($website, 'restart');

            return $ergebnis['ok'] ? '' : $ergebnis['message'];
        }

        return '';
    }

    // --- Dienst ---------------------------------------------------------------

    /**
     * Starten, neu starten, stoppen, entfernen.
     *
     * @param array<string, mixed> $website
     * @return array{ok: bool, message: string, status: ?array<string, mixed>, output: string}
     */
    public static function service(array $website, string $action): array
    {
        if (!in_array($action, self::SERVICE, true)) {
            throw new RuntimeException(t('nodejs.unknown_action'));
        }
        if (!self::allowedOnWebsite($website)) {
            throw new RuntimeException(t('nodejs.not_allowed'));
        }
        if (self::isRemote($website)) {
            $antwort = ClusterHosting::request($website, 'nodejs-service', ['action' => $action], 4, 90);

            return [
                'ok' => ($antwort['ok'] ?? false) === true,
                'message' => (string) ($antwort['message'] ?? ''),
                'status' => is_array($antwort['status'] ?? null) ? $antwort['status'] : null,
                'output' => (string) ($antwort['output'] ?? ''),
            ];
        }
        if (!self::available()) {
            throw new RuntimeException(t('nodejs.not_installed'));
        }
        $id = (int) $website['id'];
        if (self::busy($id)) {
            throw new RuntimeException(t('nodejs.busy'));
        }
        $repository = new NodeAppRepository();
        $config = self::config($website);
        if (!$config['configured'] && in_array($action, ['start', 'restart'], true)) {
            throw new RuntimeException(t('nodejs.not_configured'));
        }

        if (in_array($action, ['start', 'restart'], true) && DockerApps::proxyPort($website) > 0) {
            throw new RuntimeException(t('nodejs.docker_running'));
        }

        $ergebnis = self::call($website, $action, ['app' => self::helperApp($config)], 90);
        $status = self::lastJson($ergebnis['output']);
        $ok = $ergebnis['code'] === 0;
        $vorher = $config['enabled'];
        $nachher = in_array($action, ['start', 'restart'], true) ? $ok : false;
        if (!$ok && in_array($action, ['start', 'restart'], true)) {
            // Läuft sie trotzdem (etwa ein Neustart, der erst beim zweiten Versuch hochkommt)?
            $nachher = ($status['active'] ?? '') === 'active';
        }
        if ($config['configured']) {
            $repository->setEnabled($id, $nachher);
        }
        AuditLog::record('nodejs_' . $action, (string) $website['domain'], $ok ? 'ok' : 'failed');

        $meldung = $ok ? '' : self::cleanOutput($ergebnis['output']);
        if ($vorher !== $nachher || ($nachher && $action === 'start')) {
            $fehler = HostedProtection::applyVhost($website);
            if ($fehler !== '') {
                $meldung = trim($meldung . "\n" . $fehler);
            }
        }

        return ['ok' => $ok, 'message' => $meldung, 'status' => $status, 'output' => self::cleanOutput($ergebnis['output'])];
    }

    /**
     * Zustand der Unit, oder null, wenn nichts eingerichtet ist.
     *
     * @param array<string, mixed> $website
     * @return ?array<string, mixed>
     */
    public static function status(array $website): ?array
    {
        if (self::isRemote($website)) {
            $antwort = ClusterHosting::request($website, 'nodejs-service', ['action' => 'status']);

            return is_array($antwort['status'] ?? null) ? $antwort['status'] : null;
        }
        if (!self::available() || !self::config($website)['configured']) {
            return null;
        }
        $ergebnis = self::call($website, 'status', [], 20);

        return $ergebnis['code'] === 0 ? self::lastJson($ergebnis['output']) : null;
    }

    /** @param array<string, mixed> $website */
    public static function logs(array $website, int $lines = 200): string
    {
        $lines = max(10, min(2000, $lines));
        if (self::isRemote($website)) {
            $antwort = ClusterHosting::request($website, 'nodejs-service', ['action' => 'logs', 'lines' => $lines]);

            return (string) base64_decode((string) ($antwort['output'] ?? ''), true);
        }
        if (!self::available()) {
            return '';
        }

        return self::call($website, 'logs', ['lines' => $lines], 30, 1048576)['output'];
    }

    /**
     * Der Port, an den der Webserver weiterreicht — 0 für keinen.
     *
     * Wird beim Erzeugen jeder Webserver-Konfiguration gefragt und darf
     * deshalb nie werfen: lieber eine Webseite ohne Weiterleitung als eine,
     * deren Konfiguration sich nicht mehr erzeugen lässt.
     *
     * @param array<string, mixed> $website
     */
    public static function proxyPort(array $website): int
    {
        try {
            if ((int) ($website['id'] ?? 0) <= 0 || !SiteIsolation::enabled($website)) {
                return 0;
            }
            $zeile = (new NodeAppRepository())->forWebsite((int) $website['id']);
            if ($zeile === null || !(bool) $zeile['enabled']) {
                return 0;
            }
            [$min, $max] = self::portRange();
            $port = (int) $zeile['port'];

            return $port >= $min && $port <= $max ? $port : 0;
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Vor dem Löschen einer Webseite: den Dienst abbauen. Scheitert das,
     * wird nicht gelöscht — sonst liefe ein Prozess weiter, den die
     * Oberfläche nicht mehr kennt.
     *
     * @param array<string, mixed> $website
     */
    public static function retire(array $website): void
    {
        if (self::isRemote($website)) {
            return;
        }
        $repository = new NodeAppRepository();
        try {
            $zeile = $repository->forWebsite((int) $website['id']);
        } catch (Throwable) {
            return;
        }
        if ($zeile === null) {
            return;
        }
        if (self::installed()) {
            $ergebnis = self::call($website, 'disable', [], 60);
            if ($ergebnis['code'] !== 0) {
                throw new RuntimeException(t('nodejs.retire_failed') . ' ' . self::cleanOutput($ergebnis['output']));
            }
        }
        $repository->delete((int) $website['id']);
        self::forget((int) $website['id']);
    }

    /**
     * Was im Verzeichnis der Anwendung steht — gelesen, nicht ausgeführt —
     * und die Einstellungen.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function info(array $website): array
    {
        $config = self::config($website);
        $info = ['config' => $config, 'has_package' => false, 'readable' => true, 'name' => '', 'version' => '',
            'scripts' => [], 'engine' => '', 'dependencies' => 0, 'dev_dependencies' => 0, 'lock' => false,
            'node_modules' => false, 'range' => self::portRange(), 'memory_max' => self::memoryMax()];
        $wurzel = self::root($website);
        if ($wurzel === null) {
            return $info;
        }
        $verzeichnis = $wurzel . ($config['app_dir'] === '' ? '' : '/' . $config['app_dir']);
        $datei = $verzeichnis . '/package.json';
        $info['lock'] = is_file($verzeichnis . '/package-lock.json') || is_file($verzeichnis . '/npm-shrinkwrap.json');
        $info['node_modules'] = is_dir($verzeichnis . '/node_modules');
        if (!is_file($datei) || (int) filesize($datei) > 1024 * 1024) {
            return $info;
        }
        if (!is_readable($datei)) {
            return ['has_package' => true, 'readable' => false] + $info;
        }
        $paket = json_decode((string) @file_get_contents($datei), true);
        if (!is_array($paket)) {
            return ['has_package' => true, 'readable' => false] + $info;
        }
        $skripte = [];
        foreach ((array) ($paket['scripts'] ?? []) as $name => $befehl) {
            if (is_string($name) && is_string($befehl) && count($skripte) < 40) {
                $skripte[mb_substr($name, 0, 40)] = mb_substr($befehl, 0, 200);
            }
        }

        return [
            'has_package' => true,
            'name' => mb_substr((string) (is_string($paket['name'] ?? null) ? $paket['name'] : ''), 0, 120),
            'version' => mb_substr((string) (is_string($paket['version'] ?? null) ? $paket['version'] : ''), 0, 40),
            'main' => mb_substr((string) (is_string($paket['main'] ?? null) ? $paket['main'] : ''), 0, 200),
            'scripts' => $skripte,
            'engine' => mb_substr((string) (is_string($paket['engines']['node'] ?? null) ? $paket['engines']['node'] : ''), 0, 40),
            'dependencies' => count((array) ($paket['dependencies'] ?? [])),
            'dev_dependencies' => count((array) ($paket['devDependencies'] ?? [])),
        ] + $info;
    }

    // --- Helfer ---------------------------------------------------------------

    /**
     * Den Helfer direkt rufen, für die kurzen Vorgänge.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $extra
     * @return array{code: int, output: string}
     */
    private static function call(array $website, string $action, array $extra, int $timeout, int $limit = 65536): array
    {
        $auftrag = json_encode($extra + [
            'action' => $action,
            'id' => (int) $website['id'],
            'domain' => SiteIsolation::origin($website),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            [self::REQUEST_VAR => $auftrag, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'],
            $timeout, $limit, t('nodejs.start_failed'));
    }

    /**
     * Die letzte Zeile, die ein JSON-Objekt ist — so meldet der Helfer den Zustand.
     *
     * @return ?array<string, mixed>
     */
    public static function lastJson(string $output): ?array
    {
        $zeilen = array_reverse(preg_split('/\R/', trim($output)) ?: []);
        foreach ($zeilen as $zeile) {
            $zeile = trim($zeile);
            if (str_starts_with($zeile, '{') && str_ends_with($zeile, '}')) {
                $daten = json_decode($zeile, true);
                if (is_array($daten)) {
                    return $daten;
                }
            }
        }

        return null;
    }

    /** Ausgabe ohne die Zustandszeile, für Meldungen. */
    public static function cleanOutput(string $output): string
    {
        $zeilen = array_filter(preg_split('/\R/', trim($output)) ?: [],
            static fn (string $zeile): bool => !(str_starts_with(trim($zeile), '{') && str_ends_with(trim($zeile), '}')));

        return mb_substr(trim(implode("\n", $zeilen)), 0, 2000);
    }
}
