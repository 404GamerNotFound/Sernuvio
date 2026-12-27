<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Die gemeinsame Mechanik von Composer und Python.
 *
 * **Warum es diese Klasse gibt.** Beide tun dasselbe in anderer Sprache: ein
 * Vorgang wird eingereiht, ein abgekoppelter Arbeiter ruft einen root-Helfer
 * auf, der Rechte abgibt und das Paketwerkzeug im Verzeichnis der Webseite
 * startet; die Oberfläche fragt im Sekundentakt nach Zustand und Protokoll.
 * Das waren zweimal rund zweihundert Zeilen mit denselben Fehlern an
 * denselben Stellen — und die zweite Fassung hat eine Korrektur der ersten
 * prompt nicht mitbekommen.
 *
 * **Was hier *nicht* steht**, ist jede Entscheidung, die mit der Sprache zu
 * tun hat: welche Vorgänge es gibt, wie ein Paketname aussieht, was im
 * Auftrag an den Helfer steht und was nach einem Lauf zu tun ist. Dafür gibt
 * es `payload()`, `validPackage()`, `info()` und `afterRun()`.
 *
 * **Die Sicherheitsgrenze liegt nicht hier.** Sie liegt im Helfer, der root
 * ist und Rechte abgibt. Diese Klasse entscheidet, *ob* gefragt werden darf
 * (Eigentum, Freischaltung, ein Konto, das nicht das Panel-Konto ist) — was
 * dann geschieht, prüft der Helfer noch einmal und von vorn. Das ist Absicht:
 * zwei Prüfungen an zwei Stellen, von denen die zweite keiner Angabe der
 * ersten traut.
 *
 * Unterklassen setzen die Konstanten; `static::` löst sie zur Laufzeit auf.
 */
abstract class PackageJobs
{
    /** Der root-Helfer, der die Arbeit tut. */
    protected const HELPER = '';

    /** Seine Konfiguration — root-eigen, vom Panel nur gelesen. */
    protected const SETTINGS = '';

    /** Die Umgebungsvariable, in der der Auftrag zum Helfer reist. */
    protected const REQUEST_VAR = '';

    /** Die Kennung in FeatureAccess, in den Sprachschlüsseln und im Cluster. */
    protected const NAME = '';

    /** Der Schlüssel in der ini, unter dem das Programm steht. */
    protected const BINARY_KEY = '';

    /** Das Verzeichnis der Aufträge unterhalb von storage/. */
    protected const JOBS = '';

    /** Länger ist kein Lauf mehr, sondern ein hängender Prozess. */
    protected const TIMEOUT = 900;

    /** Was das Protokoll fasst. */
    protected const LOG_LIMIT = 262144;

    // --- Was die Unterklasse beisteuert ------------------------------------

    /**
     * Der Auftrag an den Helfer, ohne die gemeinsamen Felder.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    abstract protected static function payload(array $website, array $job): array;

    /** Ist das ein Paketname, wie ihn dieses Werkzeug schreibt? */
    abstract public static function validPackage(string $name): bool;

    /**
     * Was im Verzeichnis der Webseite steht — gelesen, nicht ausgeführt.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    abstract public static function info(array $website): array;

    /** Nach einem Lauf: aufräumen, auswerten, festhalten. */
    protected static function afterRun(int $id): void
    {
    }

    // --- Ist das hier überhaupt eingerichtet? ------------------------------

    public static function available(): bool
    {
        return static::installed() && static::binary() !== null;
    }

    /**
     * Der Unterbau steht: Helfer und Konfiguration sind da.
     *
     * Getrennt von `available()`, weil die beiden Zustände verschieden zu
     * beheben sind. Fehlt der Helfer, muss install.sh laufen. Fehlt nur das
     * Programm, genügt ein Knopf oder ein Paket.
     */
    public static function installed(): bool
    {
        return function_exists('proc_open')
            && is_executable(static::HELPER)
            && is_readable(static::SETTINGS);
    }

    /** Der Pfad zum Programm, wie ihn der Helfer sieht — oder null. */
    public static function binary(): ?string
    {
        $pfad = trim((string) (static::setting(static::BINARY_KEY) ?? ''));

        if ($pfad === '' || !is_file($pfad) || !is_executable($pfad)) {
            return null;
        }

        return $pfad;
    }

    /** Ein Wert aus der root-eigenen ini. */
    protected static function setting(string $schluessel): ?string
    {
        $werte = @parse_ini_file(static::SETTINGS, false, INI_SCANNER_RAW);

        return is_array($werte) && isset($werte[$schluessel]) ? (string) $werte[$schluessel] : null;
    }

    /**
     * Gibt es für eine nicht isolierte Webseite überhaupt ein anderes Konto?
     *
     * Die Antwort steht in der root-eigenen ini, nicht in der Konfiguration
     * des Panels: der Helfer liest sie dort, und zwei Quellen für dieselbe
     * Frage sind eine zu viel.
     */
    public static function separateWebUser(): bool
    {
        $web = trim((string) (static::setting('web_user') ?? 'www-data'));

        if ($web === '' || $web === 'root') {
            return false;
        }

        $eigenes = posix_getpwuid(posix_geteuid());

        return !is_array($eigenes) || (string) $eigenes['name'] !== $web;
    }

    // --- Wer darf ----------------------------------------------------------

    /** @param array<string, mixed> $website */
    public static function isRemote(array $website): bool
    {
        return (int) ($website['hosting_server_id'] ?? 0) > 0;
    }

    /**
     * Gibt es ein Konto, unter dem das Werkzeug hier laufen könnte?
     *
     * Zwei Formen: eine isolierte Webseite bringt ihr eigenes Konto mit, bei
     * allen anderen ist es der Benutzer des Webservers. Fällt beides aus,
     * bliebe nur der Panel-Benutzer — und der darf die root-Helfer aufrufen.
     *
     * @param array<string, mixed> $website
     */
    public static function hasAccount(array $website): bool
    {
        if (static::isRemote($website)) {
            return true;
        }

        if (SiteIsolation::enabled($website)) {
            return true;
        }

        return static::separateWebUser() && (string) ($website['document_root'] ?? '') !== '';
    }

    /**
     * Nur auf dem Server, der die Dateien hat? Dann gibt es keinen Umweg über
     * die Hosting-Leitung, und Webseiten auf Knoten bleiben draußen.
     */
    protected const LOCAL_ONLY = false;

    /**
     * Läuft gerade ein Auftrag des Planers? Er hat keinen angemeldeten
     * Benutzer; die Prüfung des Pakets macht er vorher selbst
     * (FeatureAccess::ownerAllows). Nur über asSystem() setzen.
     */
    private static bool $system = false;

    /** @param array<string, mixed> $website */
    public static function allowedOnWebsite(array $website): bool
    {
        if ((static::LOCAL_ONLY && static::isRemote($website)) || !static::hasAccount($website)) {
            return false;
        }

        return self::$system || FeatureAccess::onWebsite($website, static::NAME);
    }

    /**
     * Einen Auftrag ohne angemeldeten Benutzer einreihen (Planer).
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $extra
     */
    public static function queueAsSystem(array $website, string $action, array $packages = [], array $extra = []): void
    {
        self::asSystem(static fn () => static::queue($website, $action, $packages, $extra));
    }

    /**
     * Etwas ohne angemeldeten Benutzer ausführen: der Planer, und ein
     * Hosting-Knoten für Aufträge, deren Berechtigung der Hauptserver schon
     * geprüft hat (dort gibt es keine Anmeldung).
     *
     * @template T
     * @param callable(): T $aktion
     * @return T
     */
    public static function asSystem(callable $aktion): mixed
    {
        $vorher = self::$system;
        self::$system = true;
        try {
            return $aktion();
        } finally {
            self::$system = $vorher;
        }
    }

    /**
     * Warum ist das hier nicht nutzbar?
     *
     * Eine Kachel, die nur „nicht verfügbar" sagt, schickt den Betreiber auf
     * die Suche. Die Gründe sind verschieden zu beheben, also werden sie
     * auseinandergehalten.
     *
     * @param array<string, mixed> $website
     */
    public static function unavailableReason(array $website): string
    {
        if (!static::hasAccount($website)) {
            return t(static::NAME . '.needs_account');
        }

        if (static::isRemote($website)) {
            return t('tile.' . static::NAME . '_unavailable');
        }

        if (!static::installed()) {
            return t(static::NAME . '.not_installed');
        }

        if (static::binary() === null) {
            return t(static::NAME . '.binary_missing');
        }

        return t('tile.' . static::NAME . '_unavailable');
    }

    // --- Aufträge ----------------------------------------------------------

    /**
     * Einen Vorgang einreihen.
     *
     * @param array<string, mixed> $website
     * @param list<string> $packages
     * @param array<string, mixed> $extra zusätzliche Felder des Auftrags
     */
    public static function queue(array $website, string $action, array $packages = [], array $extra = []): void
    {
        if (!in_array($action, static::actions(), true)) {
            throw new RuntimeException(t(static::NAME . '.unknown_action'));
        }

        if (!static::allowedOnWebsite($website)) {
            throw new RuntimeException(t(static::NAME . '.not_allowed'));
        }

        if (!static::isRemote($website) && !static::available()) {
            throw new RuntimeException(t(static::NAME . '.not_installed'));
        }

        foreach ($packages as $name) {
            if (!static::validPackage($name)) {
                throw new RuntimeException(t(static::NAME . '.invalid_package', ['name' => $name]));
            }
        }

        if ($packages === [] && in_array($action, static::needPackages(), true)) {
            throw new RuntimeException(t(static::NAME . '.no_package'));
        }

        $id = (int) $website['id'];

        if (static::busy($id)) {
            throw new RuntimeException(t(static::NAME . '.busy'));
        }

        $job = ['action' => $action, 'packages' => array_values($packages)] + $extra;

        if (static::isRemote($website)) {
            // Auf dem Knoten entsteht derselbe Auftrag noch einmal, aus
            // seinem eigenen Datensatz der Webseite. Hier wird nur
            // festgehalten, dass etwas unterwegs ist.
            ClusterHosting::request($website, static::NAME . '-queue', $job);
            static::write($id, $job + ['state' => 'delegated', 'started' => time()]);

            return;
        }

        static::write($id, $job + ['state' => 'queued', 'started' => time()]);
        @file_put_contents(static::directory() . '/' . $id . '.log', '');
        static::start();
    }

    /**
     * Zustand und Protokoll — in einem Zug.
     *
     * Die Oberfläche fragt im Sekundentakt nach, solange etwas läuft. Zwei
     * Abrufe daraus zu machen hieße, im Cluster zwei Runden über WireGuard zu
     * drehen, wo eine reicht.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function state(array $website, int $since = 0): array
    {
        $id = (int) $website['id'];

        if (static::isRemote($website)) {
            $antwort = ClusterHosting::request($website, static::NAME . '-status', ['since' => max(0, $since)]);
            $job = is_array($antwort['job'] ?? null) ? $antwort['job'] : null;

            if ($job !== null) {
                // Den Stand des Knotens auch hier festhalten, damit busy()
                // ohne Netz eine brauchbare Antwort hat.
                static::write($id, $job + ['state' => (string) ($job['state'] ?? 'done')]);
            }
            // Ebenso die Angaben des Knotens: Übersicht, Kachel und
            // Sicherheitsprüfung lesen sie, ohne jedes Mal zu fragen.
            if (is_array($antwort['info'] ?? null) && $antwort['info'] !== []) {
                static::store($id, 'remote', $antwort['info'] + ['mirrored' => time()]);
            }

            return [
                'job' => $job,
                'info' => is_array($antwort['info'] ?? null) ? $antwort['info'] : [],
                'log' => (string) base64_decode((string) ($antwort['log'] ?? ''), true),
                'offset' => (int) ($antwort['offset'] ?? $since),
            ];
        }

        return [
            'job' => static::read($id),
            'info' => static::info($website),
        ] + static::log($id, $since);
    }

    /** @return array{log: string, offset: int} */
    public static function log(int $id, int $since): array
    {
        $datei = static::directory() . '/' . $id . '.log';
        clearstatcache(true, $datei);
        $groesse = is_file($datei) ? (int) filesize($datei) : 0;
        $text = '';

        if ($since < $groesse) {
            $handle = @fopen($datei, 'r');

            if ($handle !== false) {
                fseek($handle, max(0, $since));
                $text = (string) stream_get_contents($handle);
                fclose($handle);
            }
        }

        return ['log' => $text, 'offset' => $groesse];
    }

    public static function busy(int $id): bool
    {
        return in_array(static::read($id)['state'] ?? '', ['queued', 'running', 'delegated'], true);
    }

    /** Webseite gelöscht: auch Ergebnisse, Funde und Listen, nicht nur der letzte Auftrag. */
    public static function forgetWebsite(int $id): void
    {
        array_map('unlink', array_filter(glob(static::directory() . '/' . $id . '.*') ?: [], 'is_file'));
    }

    public static function forget(int $id): void
    {
        @unlink(static::directory() . '/' . $id . '.json');
        @unlink(static::directory() . '/' . $id . '.log');
    }

    /**
     * Einen eingereihten Vorgang ausführen. Läuft im abgekoppelten Arbeiter.
     *
     * @param array<string, mixed> $website
     */
    public static function run(array $website): void
    {
        $id = (int) $website['id'];
        $job = static::read($id);

        if ($job === null || ($job['state'] ?? '') !== 'queued') {
            return;
        }

        $job['state'] = 'running';
        static::write($id, $job);

        if (!static::available()) {
            static::finish($id, 1, t(static::NAME . '.not_installed'));

            return;
        }

        $auftrag = static::request($website, $job);

        $prozess = proc_open(['sudo', '-n', static::HELPER],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $leitungen, null,
            [static::REQUEST_VAR => $auftrag, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin']);

        if (!is_resource($prozess)) {
            static::finish($id, 1, t(static::NAME . '.start_failed'));

            return;
        }

        $datei = static::directory() . '/' . $id . '.log';
        stream_set_blocking($leitungen[1], false);

        $ende = time() + static::TIMEOUT;
        $abgebrochen = false;

        while (true) {
            $teil = fread($leitungen[1], 65536);

            if (is_string($teil) && $teil !== '') {
                static::append($datei, $teil);
            }

            $status = proc_get_status($prozess);
            if (!$status['running']) {
                $rest = (string) stream_get_contents($leitungen[1]);

                if ($rest !== '') {
                    static::append($datei, $rest);
                }

                break;
            }

            if (time() > $ende) {
                // Ein Paketwerkzeug wartet im Zweifel ewig auf eine Antwort,
                // die nicht kommt. Nach einer Viertelstunde ist das kein
                // langer Lauf mehr, sondern einer, der nicht zurückkommt.
                proc_terminate($prozess, SIGKILL);
                $abgebrochen = true;
                break;
            }

            usleep(150000);
        }

        @fclose($leitungen[1]);
        // Bis PHP 8.2 kennt proc_close() den Rückgabewert nicht mehr, wenn proc_get_status() ihn schon geholt hat
        $code = proc_close($prozess);
        $code = $code === -1 ? $status['exitcode'] : $code;

        static::afterRun($id);

        static::finish($id, $abgebrochen ? 124 : $code, $abgebrochen
            ? t(static::NAME . '.timed_out', ['minutes' => intdiv(static::TIMEOUT, 60)])
            : '');
    }

    /**
     * Der Auftrag an den Helfer, als JSON.
     *
     * Isolierte Webseiten leitet der Helfer selbst ab; bei allen anderen
     * muss er das Verzeichnis bekommen, weil nur das Panel es kennt.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     */
    protected static function request(array $website, array $job): string
    {
        $isoliert = SiteIsolation::enabled($website);

        return json_encode(static::payload($website, $job) + [
            'action' => (string) $job['action'],
            'scope' => $isoliert ? 'site' : 'web',
            'id' => (int) $website['id'],
            'domain' => SiteIsolation::origin($website),
            'host' => (string) $website['domain'],
            'root' => $isoliert ? '' : (string) ($website['document_root'] ?? ''),
            'packages' => array_values((array) ($job['packages'] ?? [])),
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Einen kurzen Vorgang sofort ausführen, ohne Warteschlange und ohne
     * Protokolldatei — für das, worauf jemand im Browser wartet (Anmeldung
     * ins WordPress-Backend). Prüft dasselbe wie queue(), außer ob gerade ein
     * anderer Vorgang läuft: ein kurzer Lesevorgang darf neben einem langen
     * laufen.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $extra
     * @return array{code: int, output: string, result: ?array<string, mixed>}
     */
    public static function runNow(array $website, string $action, array $extra = [], int $timeout = 60): array
    {
        if (!in_array($action, static::actions(), true)) {
            throw new RuntimeException(t(static::NAME . '.unknown_action'));
        }
        if (!static::allowedOnWebsite($website)) {
            throw new RuntimeException(t(static::NAME . '.not_allowed'));
        }
        if (!static::available()) {
            throw new RuntimeException(t(static::NAME . '.not_installed'));
        }

        $lauf = ProcessRunner::run(['sudo', '-n', static::HELPER], null,
            [static::REQUEST_VAR => static::request($website, ['action' => $action] + $extra),
                'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], $timeout, 262144, t(static::NAME . '.start_failed'));

        $ergebnis = null;
        $ausgabe = $lauf['output'];
        $stelle = strrpos($ausgabe, static::MARKER);
        if ($stelle !== false) {
            $ende = strpos($ausgabe, "\n", $stelle);
            $json = substr($ausgabe, $stelle + strlen(static::MARKER), $ende === false ? null : $ende - $stelle - strlen(static::MARKER));
            $daten = json_decode($json, true);
            $ergebnis = is_array($daten) ? $daten : null;
            // Die Ergebniszeile kann Geheimes tragen (Anmeldelink): nie zurück in die Ausgabe
            $ausgabe = rtrim(substr($ausgabe, 0, $stelle));
        }

        return ['code' => $lauf['code'], 'output' => trim($ausgabe), 'result' => $ergebnis];
    }

    /**
     * Den Arbeiter abkoppeln.
     *
     * Ein Arbeiter für beide: er bekommt mit, um welche Art Vorgang es geht.
     */
    public static function start(): void
    {
        if (!function_exists('popen')) {
            return;
        }

        $befehl = escapeshellarg(App::phpCli()) . ' '
            . escapeshellarg(App::root() . '/bin/package-worker.php') . ' '
            . escapeshellarg(static::NAME) . ' > /dev/null 2>&1 &';

        $handle = @popen($befehl, 'r');

        if ($handle !== false) {
            pclose($handle);
        }
    }

    /** @return list<int> Webseiten mit einem wartenden Vorgang. */
    public static function pending(): array
    {
        $offen = [];

        foreach (@glob(static::directory() . '/*.json') ?: [] as $datei) {
            $name = basename($datei, '.json');

            // Nebendateien wie <id>.packages.json sind keine Aufträge.
            if (!preg_match('/^\d+$/D', $name)) {
                continue;
            }

            $id = (int) $name;

            if ($id > 0 && (static::read($id)['state'] ?? '') === 'queued') {
                $offen[] = $id;
            }
        }

        return $offen;
    }

    // --- Ergebnis aus dem Protokoll --------------------------------------------

    /**
     * Die Marke, hinter der ein Helfer sein Ergebnis als JSON an das
     * Protokoll hängt (sernuvio-sitetool). Ein eigener Kanal wäre sauberer,
     * aber das Protokoll ist der einzige Weg, der schon da ist.
     */
    public const MARKER = '@@SERNUVIO-RESULT@@ ';

    /**
     * Die Ergebniszeile aus dem Protokoll schneiden.
     *
     * @return array<string, mixed>|null
     */
    public static function takeResult(int $id): ?array
    {
        $datei = static::directory() . '/' . $id . '.log';
        $text = (string) @file_get_contents($datei);
        $stelle = strrpos($text, static::MARKER);

        if ($stelle === false) {
            return null;
        }

        $ende = strpos($text, "\n", $stelle);
        $json = substr($text, $stelle + strlen(static::MARKER), $ende === false ? null : $ende - $stelle - strlen(static::MARKER));
        @file_put_contents($datei, rtrim(substr($text, 0, $stelle)) . "\n" . ($ende === false ? '' : substr($text, $ende + 1)), LOCK_EX);

        $daten = json_decode($json, true);

        return is_array($daten) ? $daten : null;
    }

    /** @param array<string, mixed> $daten */
    protected static function store(int $id, string $art, array $daten): void
    {
        @file_put_contents(static::directory() . '/' . $id . '.' . $art . '.json',
            json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }

    /** @return array<string, mixed>|null */
    public static function stored(int $id, string $art): ?array
    {
        return static::readJson(static::directory() . '/' . $id . '.' . $art . '.json');
    }

    // --- Ablage ------------------------------------------------------------

    /**
     * Das Verzeichnis der Webseite auf diesem Server.
     *
     * Aufgelöst, nicht abgelehnt: bei einer Release-Struktur ist das
     * Dokumentenverzeichnis ein Symlink (`…/current` auf
     * `…/releases/<zeitstempel>`), und ein `is_link()`-Riegel an dieser
     * Stelle hieße, dass die Kachel „kein Projekt" meldet, obwohl eines
     * daliegt.
     *
     * @param array<string, mixed> $website
     */
    protected static function root(array $website): ?string
    {
        $wurzel = (string) ($website['document_root'] ?? '');

        if ($wurzel === '') {
            return null;
        }

        $aufgeloest = realpath($wurzel);

        if ($aufgeloest === false || !is_dir($aufgeloest)) {
            return null;
        }

        return rtrim($aufgeloest, '/');
    }

    protected static function append(string $datei, string $text): void
    {
        clearstatcache(true, $datei);

        if (is_file($datei) && (int) filesize($datei) > static::LOG_LIMIT) {
            return;
        }

        @file_put_contents($datei, $text, FILE_APPEND | LOCK_EX);
    }

    protected static function finish(int $id, int $code, string $hinweis): void
    {
        $job = static::read($id) ?? [];
        $job['state'] = $code === 0 ? 'done' : 'failed';
        $job['exit'] = $code;
        $job['finished'] = time();

        static::write($id, $job);

        if ($hinweis !== '') {
            static::append(static::directory() . '/' . $id . '.log', "\n" . $hinweis . "\n");
        }
    }

    protected static function directory(): string
    {
        $pfad = App::root() . '/storage/' . static::JOBS;

        if (!is_dir($pfad)) {
            @mkdir($pfad, 0700, true);
        }

        return $pfad;
    }

    /** @return array<string, mixed>|null */
    protected static function read(int $id): ?array
    {
        return static::readJson(static::directory() . '/' . $id . '.json');
    }

    /** @param array<string, mixed> $job */
    protected static function write(int $id, array $job): void
    {
        @file_put_contents(static::directory() . '/' . $id . '.json',
            json_encode($job, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /** @return array<string, mixed>|null */
    protected static function readJson(string $datei): ?array
    {
        $daten = is_file($datei) ? json_decode((string) @file_get_contents($datei), true) : null;

        return is_array($daten) ? $daten : null;
    }

    /**
     * Die Vorgänge, die es gibt. Dieselbe Liste wie im Helfer — dort ist sie
     * verbindlich, hier dient sie der Oberfläche.
     *
     * @return list<string>
     */
    abstract public static function actions(): array;

    /**
     * Vorgänge, die ohne Paketnamen sinnlos sind.
     *
     * @return list<string>
     */
    protected static function needPackages(): array
    {
        return ['add', 'remove', 'require'];
    }
}
