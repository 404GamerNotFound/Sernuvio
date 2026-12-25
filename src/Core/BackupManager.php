<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Repositories\BackupRepository;

/**
 * Sicherungen einer Webseite.
 *
 * Eine Sicherung ist genau eine Datei. Im Archiv liegen nebeneinander:
 *
 *   manifest.json      Herkunft, Zeitpunkt, Inhalt
 *   databases/*.sql    je Datenbank ein Abzug
 *   <httpdocs>/…       das Dokumentenverzeichnis, unter seinem eigenen Namen
 *
 * Damit lässt sich ein Archiv auch ohne Sernuvio auspacken und ansehen. Es
 * liegt außerhalb des Ordners der Webseite: sonst landete jede Sicherung in
 * der nächsten, der Dateimanager käme heran, und ein versehentlich geleertes
 * Dokumentenverzeichnis nähme die Sicherungen mit.
 *
 * Gearbeitet wird ohne Shell: tar, mysqldump und mysql werden mit einer
 * Argumentliste an proc_open übergeben. Das Datenbankpasswort steht nie in
 * der Befehlszeile, sondern in einer Datei mit 0600, die danach gelöscht wird.
 */
final class BackupManager
{
    public const STATUS_RUNNING = 'running';
    public const STATUS_OK = 'ok';
    public const STATUS_FAILED = 'failed';

    public const ACTION_CREATE = 'create';
    public const ACTION_RESTORE = 'restore';

    public const SCOPES = ['files', 'databases', 'mail'];
    public const SCHEDULES = ['', 'daily', 'weekly'];

    private const MANIFEST = 'manifest.json';
    private const DB_DIR = 'databases';
    private const MAIL_DIR = 'mail';

    /** Höchstens so viele Pfade auf einmal zurückholen. */
    public const MAX_PATHS = 100;
    /** Größere Archive werden nicht durchblättert (Einträge). */
    private const MAX_INDEX = 500000;

    public static function isEnabled(): bool
    {
        return (bool) App::config('backups.enabled', false);
    }

    public static function isValidSchedule(string $schedule): bool
    {
        return in_array($schedule, self::SCHEDULES, true);
    }

    /** Aufbewahrung: mindestens eine, mehr als hundert ergibt keinen Sinn. */
    public static function clampKeep(int $keep): int
    {
        return max(1, min(100, $keep));
    }

    /**
     * Umfang aus einer Liste säubern. Leer bleibt leer — das prüft der Aufrufer.
     *
     * @param list<string> $scope
     * @return list<string>
     */
    public static function cleanScope(array $scope): array
    {
        $aus = [];
        foreach (self::SCOPES as $teil) {
            if (in_array($teil, $scope, true)) {
                $aus[] = $teil;
            }
        }

        return $aus;
    }

    /** Dateinamen nehmen wir nur in der Form entgegen, in der wir sie vergeben. */
    public static function isValidFilename(string $filename): bool
    {
        return preg_match('/^sernuvio-[a-z0-9._-]{1,120}-\d{8}-\d{6}\.tar\.gz$/', $filename) === 1;
    }

    // --- Ablage ------------------------------------------------------------

    public function dir(): string
    {
        $dir = (string) App::config('backups.dir', '');
        if ($dir === '') {
            throw new RuntimeException('Kein Ablageort für Sicherungen konfiguriert (backups.dir).');
        }

        return rtrim($dir, '/');
    }

    public function runDir(): string
    {
        $dir = (string) App::config('backups.run_dir', '');
        if ($dir === '') {
            throw new RuntimeException('Kein Arbeitsordner für Sicherungen konfiguriert (backups.run_dir).');
        }

        $dir = rtrim($dir, '/');
        $this->ensure($dir, 0700);

        return $dir;
    }

    /** Ordner einer Webseite. Nach der ID, nicht nach der Domain: die ändert sich. */
    public function websiteDir(int $websiteId): string
    {
        $dir = $this->dir() . '/' . $websiteId;
        $this->ensure($dir, 0750);

        return $dir;
    }

    public function path(int $websiteId, string $filename): string
    {
        if (!self::isValidFilename($filename)) {
            throw new RuntimeException('Unerwarteter Dateiname: ' . $filename);
        }

        return $this->websiteDir($websiteId) . '/' . $filename;
    }

    public function exists(int $websiteId, string $filename): bool
    {
        return self::isValidFilename($filename) && is_file($this->websiteDir($websiteId) . '/' . $filename);
    }

    /** Platz, den die Sicherungen einer Webseite belegen. */
    public function usedBytes(int $websiteId): int
    {
        $summe = 0;
        foreach (glob($this->websiteDir($websiteId) . '/*.tar.gz') ?: [] as $datei) {
            $summe += (int) @filesize($datei);
        }

        return $summe;
    }

    public function freeBytes(): ?int
    {
        $frei = @disk_free_space($this->dir());

        return is_float($frei) ? (int) $frei : null;
    }

    // --- Werkzeuge ---------------------------------------------------------

    public function tarBinary(): ?string
    {
        return $this->locate([(string) App::config('backups.tar', 'tar')]);
    }

    public function dumpBinary(): ?string
    {
        return $this->locate((array) App::config('backups.dump_binaries', ['mysqldump']));
    }

    public function clientBinary(): ?string
    {
        return $this->locate((array) App::config('backups.client_binaries', ['mysql']));
    }

    /**
     * Was fehlt, damit gesichert werden kann? Leer heißt: alles da.
     * Die Datenbankwerkzeuge zählen nur, wenn Datenbanken verwaltet werden.
     */
    public function problem(): string
    {
        if ($this->tarBinary() === null) {
            return 'tar ist nicht installiert.';
        }

        if (MysqlManager::isEnabled() && $this->dumpBinary() === null) {
            return 'mysqldump (oder mariadb-dump) ist nicht installiert.';
        }

        if (MysqlManager::isEnabled() && $this->clientBinary() === null) {
            return 'mysql (oder mariadb) ist nicht installiert.';
        }

        return '';
    }

    /** @param list<string> $kandidaten */
    private function locate(array $kandidaten): ?string
    {
        foreach ($kandidaten as $kandidat) {
            $kandidat = trim((string) $kandidat);
            if ($kandidat === '') {
                continue;
            }

            if (str_contains($kandidat, '/')) {
                if (is_executable($kandidat)) {
                    return $kandidat;
                }

                continue;
            }

            foreach (['/usr/local/bin', '/usr/bin', '/bin', '/usr/local/sbin', '/usr/sbin'] as $ordner) {
                if (is_executable($ordner . '/' . $kandidat)) {
                    return $ordner . '/' . $kandidat;
                }
            }
        }

        return null;
    }

    // --- Sperre und Start --------------------------------------------------

    private function lockPath(int $websiteId): string
    {
        return $this->runDir() . '/website-' . $websiteId . '.lock';
    }

    /** Läuft für diese Webseite gerade ein Vorgang? */
    public function isRunning(int $websiteId): bool
    {
        $pfad = $this->lockPath($websiteId);
        $griff = @fopen($pfad, 'c');

        if ($griff === false) {
            return false;
        }

        $frei = flock($griff, LOCK_EX | LOCK_NB);
        if ($frei) {
            flock($griff, LOCK_UN);
        }

        fclose($griff);

        return !$frei;
    }

    /**
     * Sperre für die Dauer eines Vorgangs. Der Arbeiter hält sie, die
     * Oberfläche fragt sie nur ab. Liefert den Griff, der offen bleiben muss.
     *
     * @return resource|false
     */
    public function lock(int $websiteId)
    {
        $griff = @fopen($this->lockPath($websiteId), 'c');

        if ($griff === false) {
            return false;
        }

        if (!flock($griff, LOCK_EX | LOCK_NB)) {
            fclose($griff);

            return false;
        }

        return $griff;
    }

    /** Den Arbeiter abgekoppelt starten. Die Seite wartet nicht auf das Archiv. */
    public function start(int $jobId): void
    {
        $command = trim((string) App::config('backups.worker_command', ''));
        if ($command === '' || $jobId <= 0) {
            throw new RuntimeException('Kein Arbeiter konfiguriert (backups.worker_command).');
        }

        $handle = popen($command . ' --job=' . $jobId . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    // --- Sichern -----------------------------------------------------------

    /**
     * Eine Sicherung anlegen. Läuft im Arbeiter, nicht im Web-Aufruf.
     *
     * @param array<string, mixed> $website
     * @param list<string> $datenbanken vollständige Namen im MySQL-Server
     * @param list<string> $scope
     * @return array{ok: bool, message: string, filename: string, size: int, databases: list<string>}
     */
    public function create(
        array $website,
        array $datenbanken,
        array $scope,
        ?string $outputDirectory = null,
        ?string $releaseBase = null,
        bool $mirror = false,
        bool $websiteCopy = false
    ): array
    {
        $scope = self::cleanScope($scope);
        if ($scope === []) {
            return $this->fehler('Es war nichts ausgewählt, was gesichert werden soll.');
        }

        $tar = $this->tarBinary();
        if ($tar === null) {
            return $this->fehler('tar ist nicht installiert.');
        }

        $websiteId = (int) $website['id'];
        $domain = (string) $website['domain'];
        $docroot = rtrim((string) $website['document_root'], '/');

        $dateien = in_array('files', $scope, true);
        $dbs = in_array('databases', $scope, true) ? $datenbanken : [];

        if ($dateien && !is_dir($docroot)) {
            return $this->fehler('Das Dokumentenverzeichnis gibt es nicht: ' . $docroot);
        }

        if ($releaseBase !== null && !str_starts_with($docroot, $releaseBase . '/releases/')) {
            return $this->fehler('Das Release liegt außerhalb des angegebenen Website-Verzeichnisses.');
        }
        $ordner = !$dateien ? '' : ($releaseBase === null ? basename($docroot) : substr($docroot, strlen($releaseBase) + 1));
        $shared = $dateien && $releaseBase !== null && is_dir($releaseBase . '/shared')
            && !is_link($releaseBase . '/shared');
        if ($dateien && ($ordner === '' || $ordner === self::DB_DIR || $ordner === self::MANIFEST || $ordner === self::MAIL_DIR)) {
            return $this->fehler('Das Dokumentenverzeichnis heißt wie ein Eintrag im Archiv: ' . $ordner);
        }

        $arbeit = $this->runDir() . '/work-' . $websiteId . '-' . bin2hex(random_bytes(6));
        $this->ensure($arbeit, 0700);
        $this->ensure($arbeit . '/' . self::DB_DIR, 0700);

        $meldungen = [];
        $gesichert = [];

        try {
            // Datenbanken zuerst: sie sind schnell, und scheitert hier etwas,
            // ist noch kein großes Archiv geschrieben.
            if ($dbs !== []) {
                $ergebnis = $this->dumpDatabases($dbs, $arbeit . '/' . self::DB_DIR, $mirror, $websiteCopy);
                $gesichert = $ergebnis['done'];
                $meldungen = array_merge($meldungen, $ergebnis['messages']);

                if ($ergebnis['failed'] !== []) {
                    return $this->fehler(
                        'Abzug fehlgeschlagen: ' . implode(', ', $ergebnis['failed']) . "\n"
                        . implode("\n", $meldungen)
                    );
                }
            }

            // E-Mail: nur in normalen Sicherungen, nicht für Spiegel und Kopien. Hat die Webseite
            // keine Mail-Domain, fällt der Teil still weg und steht auch nicht im Inhalt.
            $mailDomains = [];
            if (in_array('mail', $scope, true) && !$mirror && !$websiteCopy) {
                $mailDomains = MailBackup::domainsFor($website, array_map(
                    static fn (array $d): string => (string) $d['domain'],
                    (new \Sernuvio\Repositories\MailRepository())->domains()
                ));
                if ($mailDomains !== []) {
                    $this->ensure($arbeit . '/' . self::MAIL_DIR, 0700);
                    file_put_contents($arbeit . '/' . self::MAIL_DIR . '/' . MailBackup::CONFIG,
                        json_encode(MailBackup::config($mailDomains), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                    try {
                        MailBackup::export($mailDomains, $arbeit . '/' . self::MAIL_DIR . '/' . MailBackup::ARCHIVE);
                    } catch (RuntimeException $e) {
                        return $this->fehler($e->getMessage());
                    }
                }
            }
            if ($mailDomains === []) {
                $scope = array_values(array_diff($scope, ['mail']));
            }

            $zeit = new DateTimeImmutable('now');
            $name = $this->filename($domain, $zeit);
            $ziel = ($outputDirectory ?? $this->websiteDir($websiteId)) . '/' . $name;

            $manifest = [
                'sernuvio' => (string) App::config('version', ''),
                'created_at' => $zeit->format('Y-m-d H:i:s'),
                'website_id' => $websiteId,
                'domain' => $domain,
                'document_root' => $docroot,
                'files_dir' => $ordner,
                'databases' => $gesichert,
                'scope' => $scope,
                'mail_domains' => $mailDomains,
            ];
            if ($releaseBase !== null) {
                $manifest['release_base'] = $releaseBase;
                $manifest['shared_dir'] = $shared ? 'shared' : '';
            }
            if ($mirror) {
                $manifest['website'] = [
                    'name' => (string) ($website['name'] ?? $domain),
                    'aliases' => Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain),
                    'php_version' => (string) ($website['php_version'] ?? ''),
                ];
            }
            file_put_contents($arbeit . '/' . self::MANIFEST, json_encode($manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

            // Ein einziger tar-Aufruf: erst die Beigaben aus dem Arbeitsordner,
            // dann — mit gewechseltem Verzeichnis — das Dokumentenverzeichnis
            // unter seinem eigenen Namen. Keine absoluten Pfade im Archiv.
            $args = [$tar, '-czf', $ziel, '--warning=no-file-changed', '--warning=no-file-removed'];

            foreach ($websiteCopy ? ['.git'] : (array) App::config('backups.exclude', []) as $aus) {
                $aus = trim((string) $aus);
                if ($aus !== '') {
                    $args[] = '--exclude=' . $aus;
                }
            }

            $args = array_merge($args, ['-C', $arbeit, self::MANIFEST, self::DB_DIR]);
            if ($mailDomains !== []) {
                $args[] = self::MAIL_DIR;
            }

            if ($dateien) {
                $args = array_merge($args, ['-C', $releaseBase ?? dirname($docroot), '--', $ordner]);
                if ($shared) {
                    $args[] = 'shared';
                }
            }

            $lauf = $this->exec($args, null, $this->timeout());

            // tar meldet 1, wenn sich eine Datei während des Lesens geändert
            // hat. Das Archiv ist dann brauchbar, nur diese eine Datei nicht.
            if ($lauf['code'] !== 0 && ($lauf['code'] !== 1 || $websiteCopy)) {
                @unlink($ziel);

                return $this->fehler('tar ist fehlgeschlagen (' . $lauf['code'] . "):\n" . trim($lauf['output']));
            }

            if ($lauf['code'] === 1) {
                $meldungen[] = 'Einzelne Dateien haben sich während der Sicherung geändert.';
            }

            if (!is_file($ziel)) {
                return $this->fehler('Das Archiv wurde nicht geschrieben: ' . $ziel);
            }

            @chmod($ziel, 0640);
            clearstatcache(true, $ziel);

            return [
                'ok' => true,
                'message' => trim(implode("\n", $meldungen)),
                'filename' => $name,
                'size' => (int) filesize($ziel),
                'databases' => $gesichert,
                'scope' => $scope,
            ];
        } finally {
            $this->removeTree($arbeit);
        }
    }

    /**
     * Je Datenbank ein Abzug. Das Passwort geht über eine Datei, nicht über
     * die Befehlszeile: Argumente stehen in der Prozessliste.
     *
     * @param list<string> $namen
     * @return array{done: list<string>, failed: list<string>, messages: list<string>}
     */
    /**
     * Prüft den Zielordner der zweiten Kopie. Leer heißt: keine Kopie. Liefert null, wenn der
     * Ordner passt, sonst einen Übersetzungsschlüssel. Der Sicherungsordner selbst ist ausgeschlossen,
     * sonst würde eine Kopie über sich selbst geschrieben.
     */
    public function copyDirProblem(string $dir): ?string
    {
        if ($dir === '') {
            return null;
        }

        if ($dir[0] !== '/' || strlen($dir) > 255 || strpbrk($dir, "\\\0\n\r\t") !== false || str_contains($dir, '..')) {
            return 'backup.copy_invalid';
        }

        $real = realpath($dir);
        if ($real === false || !is_dir($real) || !is_writable($real)) {
            return 'backup.copy_not_writable';
        }

        $eigen = realpath($this->dir());
        if ($eigen !== false && ($real === $eigen || str_starts_with($real . '/', $eigen . '/'))) {
            return 'backup.copy_invalid';
        }

        return null;
    }

    /** Kopiert eine fertige Sicherung in den Zielordner. Fehler kommen als Ausnahme. */
    public function copyArchive(string $pfad, string $dir, string $dateiname): void
    {
        if (!is_file($pfad) || !self::isValidFilename($dateiname)) {
            throw new RuntimeException('Die Sicherung fehlt.');
        }

        $ziel = rtrim($dir, '/') . '/' . $dateiname;
        $temp = $ziel . '.part';

        if (!@copy($pfad, $temp) || !@rename($temp, $ziel)) {
            @unlink($temp);

            throw new RuntimeException('Die Kopie konnte nicht geschrieben werden: ' . $dir);
        }

        @chmod($ziel, 0640);
    }

    /** Entfernt die Kopie einer Sicherung, falls es sie gibt. */
    public function deleteCopy(string $dir, string $dateiname): void
    {
        if ($dir === '' || !self::isValidFilename($dateiname)) {
            return;
        }

        $pfad = rtrim($dir, '/') . '/' . $dateiname;
        if (is_file($pfad)) {
            @unlink($pfad);
        }
    }

    /**
     * Eine einzelne Datenbank als SQL-Datei. Die Datei liegt in einem eigenen Ordner
     * im Arbeitsbereich; der Aufrufer entfernt ihn nach dem Versand (removeTree).
     */
    public function exportDatabase(string $name): string
    {
        $ordner = $this->runDir() . '/export-' . bin2hex(random_bytes(8));
        $this->ensure($ordner, 0o700);

        $ergebnis = $this->dumpDatabases([$name], $ordner, false, false);
        if ($ergebnis['done'] === []) {
            $this->removeTree($ordner);

            throw new RuntimeException(trim(implode(' ', $ergebnis['messages'])) ?: 'Der Export ist fehlgeschlagen.');
        }

        return $ordner . '/' . $name . '.sql';
    }

    /** Spielt eine SQL-Datei in eine bestehende Datenbank ein. Fehler kommen als Ausnahme. */
    public function importDatabase(string $name, string $datei): void
    {
        if (!MysqlManager::isValidName($name)) {
            throw new RuntimeException('Unerwarteter Datenbankname.');
        }

        $client = $this->clientBinary();
        if ($client === null) {
            throw new RuntimeException('mysql ist nicht installiert.');
        }

        $zugang = $this->credentialsFile();
        try {
            $lauf = $this->exec([
                $client,
                '--defaults-extra-file=' . $zugang,
                '--default-character-set=utf8mb4',
                $name,
            ], null, $this->timeout(), $datei);
        } finally {
            @unlink($zugang);
        }

        if ($lauf['code'] !== 0) {
            throw new RuntimeException(trim($lauf['output']) ?: 'Das Einspielen ist fehlgeschlagen.');
        }
    }

    private function dumpDatabases(array $namen, string $zielOrdner, bool $mirror, bool $websiteCopy): array
    {
        $dump = $this->dumpBinary();
        if ($dump === null) {
            return ['done' => [], 'failed' => $namen, 'messages' => ['mysqldump ist nicht installiert.']];
        }

        $zugang = $this->credentialsFile();
        $fertig = [];
        $kaputt = [];
        $meldungen = [];

        try {
            foreach ($namen as $name) {
                if (!($websiteCopy ? MysqlManager::isValidIdentifier($name) : MysqlManager::isValidName($name))) {
                    $kaputt[] = $name;
                    $meldungen[] = 'Unerwarteter Datenbankname: ' . $name;

                    continue;
                }

                $ziel = $zielOrdner . '/' . $name . '.sql';

                $args = [
                    $dump,
                    '--defaults-extra-file=' . $zugang,
                    '--single-transaction',
                    '--quick',
                    '--routines',
                    '--triggers',
                    '--add-drop-table',
                    '--no-tablespaces',
                    '--default-character-set=utf8mb4',
                ];
                if ($mirror) {
                    $args[] = '--skip-dump-date';
                }
                $args[] = $name;
                $lauf = $this->exec($args, null, $this->timeout(), null, $ziel);

                if ($lauf['code'] !== 0) {
                    $kaputt[] = $name;
                    $meldungen[] = $name . ': ' . trim($lauf['output']);
                    @unlink($ziel);

                    continue;
                }

                $fertig[] = $name;
            }
        } finally {
            @unlink($zugang);
        }

        return ['done' => $fertig, 'failed' => $kaputt, 'messages' => $meldungen];
    }

    // --- Wiederherstellen --------------------------------------------------

    public function extractMirror(string $archive, string $directory): void
    {
        $tar = $this->tarBinary();
        if ($tar === null || $this->exec([$tar, '-xzf', $archive, '--no-same-owner', '--no-same-permissions',
            '--keep-old-files', '-C', $directory], null, $this->timeout())['code'] !== 0) {
            throw new RuntimeException('Cannot extract mirror archive');
        }
    }

    public function importMirrorDatabase(string $name, string $file, string $user, string $password): void
    {
        $client = $this->clientBinary();
        if ($client === null) {
            throw new RuntimeException('Database client unavailable');
        }
        $options = $this->runDir() . '/mirror-db-' . bin2hex(random_bytes(8)) . '.cnf';
        $configuration = "[client]\nuser=$user\npassword=$password\n"
            . 'host=' . (new MysqlManager())->host() . "\nport=" . (new MysqlManager())->port() . "\n";
        try {
            if (file_put_contents($options, $configuration) !== strlen($configuration) || !chmod($options, 0600)) {
                throw new RuntimeException('Cannot configure the database import');
            }
            $result = $this->exec([$client, '--defaults-file=' . $options, '--binary-mode', '--local-infile=0',
                '--default-character-set=utf8mb4', $name], null, $this->timeout(), $file);
            if ($result['code'] !== 0) {
                throw new RuntimeException('Cannot import mirror database: ' . $name);
            }
        } finally {
            if (is_file($options)) {
                unlink($options);
            }
        }
    }

    /**
     * Eine Sicherung zurückspielen.
     *
     * Dateien werden über den Bestand gelegt; was seitdem dazukam, bleibt
     * liegen, sofern nicht ausdrücklich geleert wird. Datenbanken werden nur
     * dort eingespielt, wo sie heute noch zu dieser Webseite gehören — ein
     * Archiv kann also nicht in fremde Datenbanken schreiben.
     *
     * @param array<string, mixed> $website
     * @param list<string> $erlaubteDatenbanken
     * @param list<string> $scope
     * @return array{ok: bool, message: string}
     */
    public function restore(
        array $website,
        string $filename,
        array $scope,
        bool $leeren,
        array $erlaubteDatenbanken,
        ?int $mirrorSourceId = null,
        array $pfade = [],
        ?array $nurDatenbanken = null
    ): array {
        $scope = self::cleanScope($scope);
        // Teilweise: nur ausgewählte Dateien/Ordner und Datenbanken, nie leeren, nie Mail
        $teilweise = $pfade !== [] || $nurDatenbanken !== null;
        if ($teilweise) {
            $scope = array_values(array_diff($scope, ['mail']));
            $leeren = false;
            if ($mirrorSourceId !== null) {
                return $this->fehler('Ein Rücksync-Archiv lässt sich nur ganz einspielen.');
            }
        }
        if ($scope === []) {
            return $this->fehler('Es war nichts ausgewählt, was eingespielt werden soll.');
        }

        $tar = $this->tarBinary();
        if ($tar === null) {
            return $this->fehler('tar ist nicht installiert.');
        }

        $websiteId = (int) $website['id'];
        $docroot = rtrim((string) $website['document_root'], '/');
        $archiv = $this->path($websiteId, $filename);

        if (!is_file($archiv)) {
            return $this->fehler('Die Sicherung gibt es nicht mehr: ' . $filename);
        }

        $arbeit = $this->runDir() . '/restore-' . $websiteId . '-' . bin2hex(random_bytes(6));
        $this->ensure($arbeit, 0700);

        try {
            if ($mirrorSourceId !== null) {
                $this->extractMirror($archiv, $arbeit);
                $snapshot = new MirrorSnapshot((string) realpath($arbeit), $mirrorSourceId, (string) $website['domain']);
                $snapshot->normalizeLinks();
                if (in_array('files', $scope, true)) {
                    $this->restoreMirrorFiles($snapshot, $docroot, $leeren);
                }
                if (in_array('databases', $scope, true)) {
                    $this->restoreMirrorDatabases($snapshot, $erlaubteDatenbanken);
                }

                return ['ok' => true, 'message' => 'Rücksync-Archiv eingespielt.'];
            }

            $mitglieder = [];
            if ($teilweise) {
                // Nur die gewählten Einträge auspacken; die Namen kommen aus dem
                // Inhaltsverzeichnis des Archivs (archiveIndex), nicht frei aus der Anfrage
                $index = $pfade !== [] ? $this->archiveIndex($websiteId, $filename) : ['files_dir' => '', 'entries' => []];
                $mitglieder = [self::MANIFEST];
                if ($pfade === []) {
                    $scope = array_values(array_diff($scope, ['files']));
                }
                foreach ($pfade as $pfad) {
                    if (!self::validRestorePath($pfad) || !self::indexHas($index['entries'], $pfad)) {
                        return $this->fehler('Diesen Pfad gibt es in der Sicherung nicht: ' . $pfad);
                    }
                    $mitglieder[] = $index['files_dir'] . '/' . rtrim($pfad, '/');
                }
                if (in_array('databases', $scope, true)) {
                    $mitglieder[] = self::DB_DIR;
                }
            }
            $lauf = $this->exec(array_merge([$tar, '-xzf', $archiv, '-C', $arbeit],
                $mitglieder === [] ? [] : array_merge(['--no-wildcards', '--'], $mitglieder)), null, $this->timeout());
            if ($lauf['code'] !== 0) {
                return $this->fehler('Das Archiv ließ sich nicht auspacken:' . "\n" . trim($lauf['output']));
            }

            $manifest = $this->readManifest($arbeit . '/' . self::MANIFEST);
            if ($manifest === null) {
                return $this->fehler('Im Archiv fehlt die manifest.json. Es stammt nicht von Sernuvio.');
            }

            if ((int) ($manifest['website_id'] ?? 0) !== $websiteId) {
                return $this->fehler('Die Sicherung gehört zu einer anderen Webseite.');
            }

            $meldungen = [];

            if (in_array('files', $scope, true)) {
                $meldungen[] = $this->restoreFiles($arbeit, $manifest, $docroot, $leeren);
            }

            if (in_array('databases', $scope, true)) {
                $meldungen[] = $this->restoreDatabases($arbeit, $manifest, $erlaubteDatenbanken, $nurDatenbanken);
            }

            if (in_array('mail', $scope, true)) {
                $meldungen[] = $this->restoreMail($arbeit, $manifest, $website);
            }

            $text = trim(implode("\n", array_filter($meldungen, static fn (string $z): bool => $z !== '')));

            if (str_contains($text, 'FEHLER')) {
                return ['ok' => false, 'message' => $text];
            }

            return ['ok' => true, 'message' => $text];
        } finally {
            $this->removeTree($arbeit);
        }
    }

    /**
     * Inhaltsverzeichnis einer Sicherung: Name des Dateiordners, gesicherte
     * Datenbanken und alle Einträge darunter (Ordner mit „/“ am Ende). Einmal je
     * Archiv berechnet (tar -tzf liest das ganze Archiv) und im Arbeitsordner
     * zwischengespeichert; ein geändertes Archiv ergibt einen neuen Schlüssel.
     *
     * @return array{files_dir: string, databases: list<string>, entries: list<string>}
     */
    public function archiveIndex(int $websiteId, string $filename): array
    {
        $archiv = $this->path($websiteId, $filename);
        if (!is_file($archiv)) {
            throw new RuntimeException('Die Sicherung gibt es nicht mehr: ' . $filename);
        }
        $tar = $this->tarBinary() ?? throw new RuntimeException('tar ist nicht installiert.');
        $cache = $this->runDir() . '/index-' . $websiteId . '-' . sha1($filename . ':' . filemtime($archiv) . ':' . filesize($archiv)) . '.json';
        $daten = json_decode((string) @file_get_contents($cache), true);
        if (is_array($daten) && isset($daten['files_dir'], $daten['entries'])) {
            return $daten;
        }

        $manifestDatei = $this->runDir() . '/manifest-' . bin2hex(random_bytes(6)) . '.json';
        $listeDatei = $this->runDir() . '/list-' . bin2hex(random_bytes(6)) . '.txt';
        try {
            $lauf = $this->exec([$tar, '-xzOf', $archiv, self::MANIFEST], null, $this->timeout(), null, $manifestDatei);
            $manifest = $lauf['code'] === 0 ? $this->readManifest($manifestDatei) : null;
            if ($manifest === null || (int) ($manifest['website_id'] ?? 0) !== $websiteId) {
                throw new RuntimeException('Diese Sicherung lässt sich nicht durchblättern (kein Manifest dieser Webseite).');
            }
            $ordner = (string) ($manifest['files_dir'] ?? '');
            $eintraege = [];
            if ($ordner !== '') {
                $lauf = $this->exec([$tar, '-tzf', $archiv], null, $this->timeout(), null, $listeDatei);
                if ($lauf['code'] !== 0) {
                    throw new RuntimeException('Das Archiv ließ sich nicht lesen: ' . trim($lauf['output']));
                }
                $praefix = $ordner . '/';
                $griff = fopen($listeDatei, 'rb');
                while ($griff !== false && ($zeile = fgets($griff)) !== false) {
                    $zeile = rtrim($zeile, "\n");
                    if (str_starts_with($zeile, './')) {
                        $zeile = substr($zeile, 2);
                    }
                    if (!str_starts_with($zeile, $praefix) || $zeile === $praefix) {
                        continue;
                    }
                    $eintraege[] = substr($zeile, strlen($praefix));
                    if (count($eintraege) > self::MAX_INDEX) {
                        throw new RuntimeException('Die Sicherung hat zu viele Dateien zum Durchblättern; bitte ganz einspielen.');
                    }
                }
                if ($griff !== false) {
                    fclose($griff);
                }
            }
            $daten = ['files_dir' => $ordner, 'databases' => array_values(array_map('strval', (array) ($manifest['databases'] ?? []))),
                'entries' => $eintraege];
            // Alte Verzeichnisse dieser Webseite fallen weg
            foreach (glob($this->runDir() . '/index-' . $websiteId . '-*.json') ?: [] as $alt) {
                @unlink($alt);
            }
            @file_put_contents($cache, json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
            @chmod($cache, 0600);

            return $daten;
        } finally {
            @unlink($manifestDatei);
            @unlink($listeDatei);
        }
    }

    /**
     * Unmittelbare Einträge eines Ordners aus dem Inhaltsverzeichnis.
     *
     * @param list<string> $eintraege
     * @return array{dirs: list<string>, files: list<string>}
     */
    public static function browseIndex(array $eintraege, string $ordner): array
    {
        $praefix = $ordner === '' ? '' : rtrim($ordner, '/') . '/';
        $ordnerListe = [];
        $dateien = [];
        foreach ($eintraege as $eintrag) {
            if ($praefix !== '' && !str_starts_with($eintrag, $praefix)) {
                continue;
            }
            $rest = substr($eintrag, strlen($praefix));
            if ($rest === '' || $rest === false) {
                continue;
            }
            $teil = strstr($rest, '/', true);
            if ($teil !== false) {
                $ordnerListe[$teil] = true; // Ordner, auch wenn nur Einträge darunter vorkommen
            } else {
                $dateien[$rest] = true;
            }
        }
        $ordnerListe = array_keys($ordnerListe);
        $dateien = array_values(array_diff(array_keys($dateien), $ordnerListe));
        natcasesort($ordnerListe);
        natcasesort($dateien);

        return ['dirs' => array_values($ordnerListe), 'files' => array_values($dateien)];
    }

    /** Relativ, ohne „..“, ohne Steuerzeichen, nicht zu lang. */
    public static function validRestorePath(string $pfad): bool
    {
        if ($pfad === '' || strlen($pfad) > 1000 || str_starts_with($pfad, '/') || str_starts_with($pfad, '-')
            || preg_match('/[\x00-\x1f\x7f]/', $pfad) === 1) {
            return false;
        }
        foreach (explode('/', rtrim($pfad, '/')) as $teil) {
            if ($teil === '' || $teil === '.' || $teil === '..') {
                return false;
            }
        }

        return true;
    }

    /** Steht der Pfad (Datei oder Ordner) im Inhaltsverzeichnis? @param list<string> $eintraege */
    public static function indexHas(array $eintraege, string $pfad): bool
    {
        $pfad = rtrim($pfad, '/');
        foreach ($eintraege as $eintrag) {
            if ($eintrag === $pfad || $eintrag === $pfad . '/' || str_starts_with($eintrag, $pfad . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * E-Mail einspielen: erst fehlende Domains, Konten und Aliase, dann die Postfächer.
     * Nur Domains, die heute noch zu dieser Webseite gehören.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, mixed> $website
     */
    private function restoreMail(string $arbeit, array $manifest, array $website): string
    {
        $gesichert = array_values(array_filter(array_map('strval', (array) ($manifest['mail_domains'] ?? []))));
        $ordner = $arbeit . '/' . self::MAIL_DIR;
        if ($gesichert === [] || !is_dir($ordner)) {
            return 'Keine E-Mail in dieser Sicherung.';
        }
        $erlaubt = MailBackup::domainsFor($website, $gesichert);
        if ($erlaubt === []) {
            return 'FEHLER: Keine der gesicherten Mail-Domains gehört noch zu dieser Webseite.';
        }

        try {
            $config = json_decode((string) @file_get_contents($ordner . '/' . MailBackup::CONFIG), true);
            $zahl = is_array($config) ? MailBackup::restoreConfig($config, $erlaubt) : ['domains' => 0, 'accounts' => 0, 'aliases' => 0];
            MailManager::sync();
            $ausgabe = is_file($ordner . '/' . MailBackup::ARCHIVE)
                ? MailBackup::import($erlaubt, $ordner . '/' . MailBackup::ARCHIVE) : '';
        } catch (RuntimeException $e) {
            return 'FEHLER: ' . $e->getMessage();
        }

        return sprintf('E-Mail eingespielt (%s): %d Domain(s), %d Postfach/Postfächer, %d Alias(e) neu angelegt. %s',
            implode(', ', $erlaubt), $zahl['domains'], $zahl['accounts'], $zahl['aliases'], $ausgabe);
    }

    public function restoreMirrorFiles(MirrorSnapshot $snapshot, string $root, bool $clean, bool $websiteCopy = false): void
    {
        $source = $websiteCopy && SiteIsolation::isPath($root) && realpath($root) === $root && is_dir($root)
            ? ['path' => $root, 'release_base' => null] : WebsiteSync::sourcePaths($root);
        $incomingRelease = isset($snapshot->manifest['release_base']);
        if ($incomingRelease !== ($source['release_base'] !== null)) {
            throw new RuntimeException('The received and local website layouts differ');
        }
        $shared = $source['release_base'] . '/shared';
        if ($snapshot->shared !== null && (is_link($shared) || (file_exists($shared) && !is_dir($shared)))) {
            throw new RuntimeException('The local shared folder is not a regular directory');
        }
        if ($clean) {
            if (!$this->mayClear($source['path'])) {
                throw new RuntimeException('The target website directory cannot be cleared');
            }
            $this->clearDir($source['path']);
        }
        $this->copyMirrorTree($snapshot->files, $source['path']);
        if ($snapshot->shared !== null) {
            $this->copyMirrorTree($snapshot->shared, $shared);
        }
    }

    private function copyMirrorTree(string $source, string $target): void
    {
        if (is_link($target) || (!is_dir($target) && !mkdir($target, 0750))) {
            throw new RuntimeException('Cannot restore mirror directory: ' . $target);
        }
        foreach (new \FilesystemIterator($source) as $item) {
            $destination = $target . '/' . $item->getFilename();
            if ($item->isDir() && !$item->isLink()) {
                $this->copyMirrorTree($item->getPathname(), $destination);
                continue;
            }
            $temporary = $target . '/.mirror-file-' . bin2hex(random_bytes(8));
            try {
                if ($item->isLink()) {
                    $link = readlink($item->getPathname());
                    $copied = is_string($link) && symlink($link, $temporary);
                } else {
                    $copied = copy($item->getPathname(), $temporary) && chmod($temporary, $item->getPerms() & 0777);
                }
                if (!$copied || !rename($temporary, $destination)) {
                    throw new RuntimeException('Cannot restore mirror file: ' . $destination);
                }
            } finally {
                if (is_link($temporary) || is_file($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }

    public function restoreMirrorDatabases(MirrorSnapshot $snapshot, array $allowed): void
    {
        $mysql = new MysqlManager();
        foreach ($snapshot->databases as $name => $sql) {
            if (!in_array($name, $allowed, true) || !str_starts_with($name, MysqlManager::prefix())) {
                throw new RuntimeException('Not a registered mirror database: ' . $name);
            }
            $user = MysqlManager::prefix() . 'm_' . bin2hex(random_bytes(7));
            $password = $mysql->generatePassword(32);
            try {
                $mysql->createUser($user, MysqlManager::userHost(), $password, $name);
                $this->importMirrorDatabase($name, $sql, $user, $password);
            } finally {
                $mysql->dropUser($user, MysqlManager::userHost());
            }
        }
    }

    /** @param array<string, mixed> $manifest */
    private function restoreFiles(string $arbeit, array $manifest, string $docroot, bool $leeren): string
    {
        $ordner = (string) ($manifest['files_dir'] ?? '');
        if ($ordner === '' || !is_dir($arbeit . '/' . $ordner)) {
            return 'FEHLER: In dieser Sicherung sind keine Dateien.';
        }

        if (!is_dir($docroot)) {
            if (!@mkdir($docroot, 0755, true) && !is_dir($docroot)) {
                return 'FEHLER: Das Dokumentenverzeichnis ließ sich nicht anlegen: ' . $docroot;
            }
        }

        if ($leeren) {
            if (!$this->mayClear($docroot)) {
                return 'FEHLER: Dieses Verzeichnis darf nicht geleert werden: ' . $docroot;
            }

            $this->clearDir($docroot);
        }

        $anzahl = $this->copyTree($arbeit . '/' . $ordner, $docroot);

        // Die Dateien kommen aus dem Archiv und tragen die Rechte, die dort
        // standen. Ohne diesen Durchgang könnte der Webserver sie nach einem
        // Wiederherstellen nicht mehr ändern, weil Anwendung und Webserver
        // verschiedene Benutzer sind.
        Hosting::shareTree($docroot);

        return $leeren
            ? 'Dateien: Verzeichnis geleert, ' . $anzahl . ' Einträge eingespielt.'
            : 'Dateien: ' . $anzahl . ' Einträge eingespielt, vorhandene überschrieben.';
    }

    /**
     * @param array<string, mixed> $manifest
     * @param list<string> $erlaubt
     */
    private function restoreDatabases(string $arbeit, array $manifest, array $erlaubt, ?array $nur = null): string
    {
        $client = $this->clientBinary();
        if ($client === null) {
            return 'FEHLER: mysql ist nicht installiert.';
        }

        $dateien = glob($arbeit . '/' . self::DB_DIR . '/*.sql') ?: [];
        if ($dateien === []) {
            return 'FEHLER: In dieser Sicherung sind keine Datenbanken.';
        }

        $zugang = $this->credentialsFile();
        $fertig = [];
        $kaputt = [];
        $uebersprungen = [];

        try {
            foreach ($dateien as $datei) {
                $name = basename($datei, '.sql');
                if ($nur !== null && !in_array($name, $nur, true)) {
                    continue; // nicht ausgewählt
                }

                // Nur in Datenbanken schreiben, die heute zu dieser Webseite
                // gehören. Alles andere wird gemeldet, nicht eingespielt.
                if (!in_array($name, $erlaubt, true) || !MysqlManager::isValidName($name)) {
                    $uebersprungen[] = $name;

                    continue;
                }

                $lauf = $this->exec([
                    $client,
                    '--defaults-extra-file=' . $zugang,
                    '--default-character-set=utf8mb4',
                    $name,
                ], null, $this->timeout(), $datei);

                if ($lauf['code'] !== 0) {
                    $kaputt[] = $name . ': ' . trim($lauf['output']);

                    continue;
                }

                $fertig[] = $name;
            }
        } finally {
            @unlink($zugang);
        }

        $zeilen = [];

        if ($fertig !== []) {
            $zeilen[] = 'Datenbanken eingespielt: ' . implode(', ', $fertig) . '.';
        }

        if ($uebersprungen !== []) {
            $zeilen[] = 'Übersprungen, gehört nicht mehr zu dieser Webseite: '
                . implode(', ', $uebersprungen) . '.';
        }

        if ($kaputt !== []) {
            $zeilen[] = 'FEHLER beim Einspielen: ' . implode(' | ', $kaputt);
        }

        // Nichts eingespielt ist kein Erfolg, auch wenn kein Befehl gescheitert
        // ist: sonst stünde "Fertig" da, obwohl nichts passiert ist.
        if ($fertig === []) {
            array_unshift($zeilen, 'FEHLER: Es wurde keine Datenbank eingespielt.');
        }

        return implode("\n", $zeilen);
    }

    // --- Aufräumen ---------------------------------------------------------

    public function delete(int $websiteId, string $filename): bool
    {
        if (!self::isValidFilename($filename)) {
            return false;
        }

        $pfad = $this->websiteDir($websiteId) . '/' . $filename;
        if (!is_file($pfad)) {
            return true;
        }

        $weg = @unlink($pfad);
        clearstatcache(true, $pfad);

        return $weg;
    }

    /** Alles einer Webseite wegräumen, etwa wenn sie gelöscht wird. */
    public function removeAll(int $websiteId): void
    {
        $this->removeTree($this->dir() . '/' . $websiteId);
    }

    // --- Zeitplan ----------------------------------------------------------

    public static function hour(): int
    {
        return max(0, min(23, (int) App::config('backups.hour', 3)));
    }

    /**
     * Ist für diese Webseite eine Sicherung fällig? Nachgeholt wird am selben
     * Tag: war der Server um drei Uhr aus, läuft sie, sobald er wieder da ist.
     *
     * @param array<string, mixed> $website
     * @param ?string $letzte Zeitstempel der jüngsten erfolgreichen Sicherung
     */
    public function isDue(array $website, ?string $letzte, ?DateTimeImmutable $jetzt = null): bool
    {
        $plan = (string) ($website['backup_schedule'] ?? '');
        if (!self::isValidSchedule($plan) || $plan === '') {
            return false;
        }

        if ((string) ($website['status'] ?? 'active') !== 'active') {
            return false;
        }

        $jetzt ??= new DateTimeImmutable('now');

        if ((int) $jetzt->format('G') < self::hour()) {
            return false;
        }

        if ($letzte === null || $letzte === '') {
            return true;
        }

        $zuletzt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $letzte);
        if ($zuletzt === false) {
            return true;
        }

        $grenze = $plan === 'weekly'
            ? $jetzt->modify('-7 days')->setTime(self::hour(), 0, 0)
            : $jetzt->setTime(self::hour(), 0, 0);

        return $zuletzt < $grenze;
    }

    /**
     * Die nächste fällige Sicherung anstoßen — höchstens eine je Aufruf, damit
     * der Planer nicht alle Webseiten gleichzeitig auf die Platte schreibt.
     * Liefert die Webseite, für die etwas angestoßen wurde, sonst null.
     *
     * @return ?array<string, mixed>
     */
    public function startDue(BackupRepository $sicherungen, bool $trocken = false): ?array
    {
        if (!self::isEnabled() || $this->problem() !== '') {
            return null;
        }

        foreach ($sicherungen->scheduled() as $website) {
            $websiteId = (int) $website['id'];

            if ($this->isRunning($websiteId) || $sicherungen->hasRunningJob($websiteId)) {
                continue;
            }

            $letzte = $website['last_backup_at'] === null ? null : (string) $website['last_backup_at'];

            if (!$this->isDue($website, $letzte)) {
                continue;
            }

            if ($trocken) {
                return $website;
            }

            $jobId = $sicherungen->startJob(
                $websiteId,
                self::ACTION_CREATE,
                self::SCOPES,
                'schedule',
                CronManager::stamp()
            );

            $this->start($jobId);

            return $website;
        }

        return null;
    }

    // --- Innereien ---------------------------------------------------------

    public function filename(string $domain, ?DateTimeImmutable $zeit = null): string
    {
        $kern = strtolower(preg_replace('/[^A-Za-z0-9._-]+/', '-', $domain) ?? '');
        $kern = trim($kern, '-.');

        if ($kern === '') {
            $kern = 'website';
        }

        return 'sernuvio-' . substr($kern, 0, 120) . '-'
            . ($zeit ?? new DateTimeImmutable('now'))->format('Ymd-His') . '.tar.gz';
    }

    /** @return ?array<string, mixed> */
    public function readManifest(string $pfad): ?array
    {
        if (!is_file($pfad)) {
            return null;
        }

        $inhalt = (string) @file_get_contents($pfad);
        $daten = json_decode($inhalt, true);

        return is_array($daten) ? $daten : null;
    }

    private function timeout(): int
    {
        return max(60, (int) App::config('backups.timeout', 1800));
    }

    /**
     * Zugangsdatei für mysqldump und mysql. Nur für uns lesbar, kurzlebig.
     * Der Aufrufer löscht sie wieder.
     */
    private function credentialsFile(): string
    {
        $pfad = $this->runDir() . '/my-' . bin2hex(random_bytes(8)) . '.cnf';

        $alt = umask(0o077);
        $inhalt = "[client]\n"
            . 'user=' . (string) App::config('mysql.admin_user', '') . "\n"
            . 'password=' . (string) App::config('mysql.admin_password', '') . "\n"
            . 'host=' . (string) App::config('mysql.host', '127.0.0.1') . "\n"
            . 'port=' . (int) App::config('mysql.port', 3306) . "\n";

        file_put_contents($pfad, $inhalt);
        umask($alt);
        @chmod($pfad, 0600);

        return $pfad;
    }

    /** @return array{ok: bool, message: string, filename: string, size: int, databases: list<string>} */
    private function fehler(string $text): array
    {
        return ['ok' => false, 'message' => $text, 'filename' => '', 'size' => 0, 'databases' => []];
    }

    private function ensure(string $dir, int $modus): void
    {
        if (!is_dir($dir) && !@mkdir($dir, $modus, true) && !is_dir($dir)) {
            throw new RuntimeException('Verzeichnis ließ sich nicht anlegen: ' . $dir);
        }
    }

    /**
     * Darf dieses Verzeichnis geleert werden? Erlaubt ist nur, was tief genug
     * liegt und wirklich ein Verzeichnis ist — niemals / oder /var/www.
     */
    private function mayClear(string $dir): bool
    {
        $echt = realpath($dir);

        if ($echt === false || !is_dir($echt) || is_link($dir)) {
            return false;
        }

        return substr_count(rtrim($echt, '/'), '/') >= 3;
    }

    private function clearDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $eintrag) {
            if ($eintrag === '.' || $eintrag === '..') {
                continue;
            }

            $pfad = $dir . '/' . $eintrag;

            if (is_link($pfad) || !is_dir($pfad)) {
                @unlink($pfad);

                continue;
            }

            $this->removeTree($pfad);
        }
    }

    public function removeTree(string $pfad): void
    {
        if ($pfad === '' || $pfad === '/' || is_link($pfad)) {
            @unlink($pfad);

            return;
        }

        if (!is_dir($pfad)) {
            @unlink($pfad);

            return;
        }

        foreach (scandir($pfad) ?: [] as $eintrag) {
            if ($eintrag === '.' || $eintrag === '..') {
                continue;
            }

            $this->removeTree($pfad . '/' . $eintrag);
        }

        @rmdir($pfad);
    }

    /** Kopiert einen Baum und liefert die Zahl der kopierten Einträge. */
    private function copyTree(string $von, string $nach): int
    {
        $anzahl = 0;

        foreach (scandir($von) ?: [] as $eintrag) {
            if ($eintrag === '.' || $eintrag === '..') {
                continue;
            }

            $quelle = $von . '/' . $eintrag;
            $ziel = $nach . '/' . $eintrag;

            if (is_link($quelle)) {
                $ziel_vorhanden = is_link($ziel) || file_exists($ziel);
                if ($ziel_vorhanden) {
                    @unlink($ziel);
                }

                @symlink((string) readlink($quelle), $ziel);
                $anzahl++;

                continue;
            }

            if (is_dir($quelle)) {
                if (!is_dir($ziel)) {
                    @mkdir($ziel, 0755, true);
                }

                @chmod($ziel, (int) (fileperms($quelle) & 0777));
                $anzahl += $this->copyTree($quelle, $ziel);

                continue;
            }

            if (@copy($quelle, $ziel)) {
                @chmod($ziel, (int) (fileperms($quelle) & 0777));
                $anzahl++;
            }
        }

        return $anzahl;
    }

    /**
     * Programm ohne Shell ausführen, mit Frist. Die Ausgabe kann in eine Datei
     * gehen (Abzug) und die Eingabe aus einer kommen (Einspielen).
     *
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function exec(
        array $args,
        ?string $cwd,
        int $timeout,
        ?string $stdinDatei = null,
        ?string $stdoutDatei = null
    ): array {
        $descriptors = [
            0 => $stdinDatei === null ? ['file', '/dev/null', 'r'] : ['file', $stdinDatei, 'r'],
            1 => $stdoutDatei === null ? ['pipe', 'w'] : ['file', $stdoutDatei, 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = @proc_open($args, $descriptors, $pipes, $cwd, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
            'HOME' => $this->runDir(),
        ]);

        if (!is_resource($process)) {
            return ['code' => -1, 'output' => 'Das Programm ließ sich nicht starten: ' . ($args[0] ?? '')];
        }

        $offen = [];
        foreach ([1, 2] as $nummer) {
            if (isset($pipes[$nummer]) && is_resource($pipes[$nummer])) {
                stream_set_blocking($pipes[$nummer], false);
                $offen[] = $pipes[$nummer];
            }
        }

        $ausgabe = '';
        $ende = microtime(true) + $timeout;
        $abgebrochen = false;

        while (true) {
            $lesen = array_filter($offen, static fn ($p) => is_resource($p) && !feof($p));

            if ($lesen !== []) {
                $schreiben = $sonst = null;
                if (stream_select($lesen, $schreiben, $sonst, 1) > 0) {
                    foreach ($lesen as $pipe) {
                        $stueck = fread($pipe, 65536);
                        if (is_string($stueck) && strlen($ausgabe) < 65536) {
                            $ausgabe .= $stueck;
                        }
                    }
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            if (microtime(true) > $ende) {
                $abgebrochen = true;
                proc_terminate($process, 9);
                break;
            }
        }

        foreach ($offen as $pipe) {
            if (is_resource($pipe)) {
                $rest = stream_get_contents($pipe);
                if (is_string($rest)) {
                    $ausgabe .= $rest;
                }

                fclose($pipe);
            }
        }

        $code = proc_close($process);

        if ($abgebrochen) {
            return [
                'code' => 124,
                'output' => rtrim($ausgabe) . "\nAbgebrochen: länger als " . $timeout . " Sekunden.",
            ];
        }

        return ['code' => $code, 'output' => $ausgabe];
    }
}
