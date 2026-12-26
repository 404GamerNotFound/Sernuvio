<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Erkennt die installierten PHP-Versionen und Erweiterungen und legt
 * Installationsaufträge für den privilegierten Helfer an.
 *
 * Diese Klasse läuft als Webserver-Benutzer und liest nur. Installiert wird
 * ausschließlich vom Helfer, der jede Angabe noch einmal gegen seine eigene
 * Positivliste prüft.
 */
final class PhpManager
{
    public const JOB_PENDING = 'pending';
    public const JOB_RUNNING = 'running';
    public const JOB_DONE = 'done';
    public const JOB_FAILED = 'failed';

    /** @var array<string, mixed>|null */
    private ?array $profile = null;

    /** @return array<string, mixed> */
    public function profile(): array
    {
        if ($this->profile !== null) {
            return $this->profile;
        }

        $name = (string) App::config('php.profile', 'debian');
        if (preg_match('/^[a-z]+$/', $name) !== 1) {
            throw new RuntimeException(t('msg.ungueltiges_paketprofil', ['v1' => $name]));
        }

        $file = App::root() . '/resources/php/' . $name . '.php';
        if (!is_file($file)) {
            throw new RuntimeException(t('msg.paketprofil_nicht_gefunden', ['v1' => $name]));
        }

        return $this->profile = require $file;
    }

    /**
     * Versionen, die zur Installation angeboten werden.
     *
     * Steht in der Konfiguration eine Liste, gilt sie und sonst nichts. Ist
     * sie leer, entscheidet die Paketquelle: angeboten wird, was sich auf
     * diesem Server wirklich installieren lässt. Das ist die Vorgabe, weil
     * eine Hand gepflegte Liste zwangsläufig veraltet — sie kennt weder die
     * PHP-Version von übermorgen noch die, die gestern abgekündigt wurde.
     *
     * @return list<string>
     */
    public function offeredVersions(): array
    {
        $konfiguriert = array_values(array_filter(
            array_map('strval', (array) App::config('php.versions', [])),
            static fn (string $v): bool => self::isValidVersion($v)
        ));

        $versions = $konfiguriert !== [] ? $konfiguriert : $this->availableVersions();

        // Eine Untergrenze hält alte Zweige draußen, die eine fremde
        // Paketquelle noch führt. Ohne sie stünde eines Tages 7.4 zur Wahl.
        $minimum = (string) App::config('php.min_version', '');
        if (self::isValidVersion($minimum)) {
            $versions = array_values(array_filter(
                $versions,
                static fn (string $v): bool => version_compare($v, $minimum, '>=')
            ));
        }

        usort($versions, 'version_compare');

        return $versions;
    }

    /**
     * Welche PHP-Versionen gibt die Paketquelle dieses Servers her?
     *
     * Gefragt wird der Paketindex, nicht das Netz: die Abfrage braucht kein
     * root, installiert nichts und geht auch ohne Internetzugang. Was sie
     * findet, hängt an den eingerichteten Quellen — unter Debian also daran,
     * ob die Quelle von Ondřej Surý eingebunden ist.
     *
     * Die Abfrage ist nicht umsonst: apt-cache braucht gut eine Sekunde.
     * Deshalb fragt sie **nur, wer darum bittet** — der Planer und der Knopf
     * "Aktualisieren". Ein Seitenaufruf liest den Zwischenspeicher und
     * nimmt, wenn der leer ist, die installierten Versionen. Lieber eine
     * knappe Auswahl für eine Minute als eine Sekunde Wartezeit bei jedem,
     * der die Seite öffnet.
     *
     * @param bool $query Darf die Paketverwaltung gefragt werden?
     * @return list<string>
     */
    public function availableVersions(bool $query = false): array
    {
        $gespeichert = $this->readCache();
        if ($gespeichert !== null) {
            return $gespeichert;
        }

        if (!$query) {
            return $this->installedVersions();
        }

        return $this->refreshVersions();
    }

    /**
     * Fragt die Paketverwaltung, ohne den Zwischenspeicher zu befragen.
     *
     * Für den Knopf "Aktualisieren": wer ihn drückt, hat gerade eine
     * Paketquelle eingebunden und will nicht bis zum Ablauf des
     * Zwischenspeichers warten.
     *
     * @return list<string>
     */
    public function refreshVersions(): array
    {
        $versions = $this->queryPackageManager();

        // Nichts gefunden heißt nicht "es gibt nichts": vielleicht fehlt die
        // Paketquelle, vielleicht ist der Index leer. Dann lieber bei dem
        // bleiben, was schon installiert ist, als eine leere Auswahl zeigen.
        if ($versions === []) {
            $versions = $this->installedVersions();
        }

        $this->writeCache($versions);

        return $versions;
    }

    /** @return list<string> */
    private function queryPackageManager(): array
    {
        try {
            $profile = $this->profile();
        } catch (RuntimeException) {
            return [];
        }

        $command = trim((string) ($profile['available_command'] ?? ''));
        $pattern = (string) ($profile['available_pattern'] ?? '');
        if ($command === '' || $pattern === '') {
            return [];
        }

        $output = [];
        $code = 0;
        exec($command . ' 2>/dev/null', $output, $code);

        if (preg_match_all($pattern, implode("\n", $output) . "\n", $treffer) === false) {
            return [];
        }

        $gefunden = [];
        foreach (array_keys($treffer[1] ?? []) as $i) {
            // Debian liefert "8.3" in einer Gruppe, Remi "8" und "3" in zwei
            $version = isset($treffer[2][$i]) && $treffer[2][$i] !== ''
                ? $treffer[1][$i] . '.' . $treffer[2][$i]
                : $treffer[1][$i];

            if (self::isValidVersion($version)) {
                $gefunden[$version] = true;
            }
        }

        $versions = array_keys($gefunden);
        usort($versions, 'version_compare');

        return $versions;
    }

    private function cachePath(): string
    {
        return App::root() . '/storage/php-versions.json';
    }

    /** @return list<string>|null */
    private function readCache(): ?array
    {
        $minuten = max(1, (int) App::config('php.discovery_minutes', 360));
        $pfad = $this->cachePath();

        $roh = @file_get_contents($pfad);
        $daten = is_string($roh) ? json_decode($roh, true) : null;
        if (!is_array($daten) || !is_array($daten['versions'] ?? null)) {
            return null;
        }

        // Gerade eine Paketquelle dazugekommen? Dann gilt der alte Stand nicht mehr
        $quelle = self::sourceFile();
        if ((int) ($daten['fetched_at'] ?? 0) + $minuten * 60 < time()
            || ($quelle !== null && (int) @filemtime($quelle) >= (int) ($daten['fetched_at'] ?? 0))) {
            return null;
        }

        $versions = array_values(array_filter(
            array_map('strval', $daten['versions']),
            static fn (string $v): bool => self::isValidVersion($v)
        ));

        return $versions === [] ? null : $versions;
    }

    /** @param list<string> $versions */
    private function writeCache(array $versions): void
    {
        $inhalt = json_encode(['fetched_at' => time(), 'versions' => $versions], JSON_UNESCAPED_SLASHES);

        @file_put_contents($this->cachePath(), (string) $inhalt, LOCK_EX);
    }

    /** Den Zwischenspeicher verwerfen, etwa wenn jemand "Aktualisieren" drückt. */
    public function forgetCache(): void
    {
        @unlink($this->cachePath());
    }

    public static function autoInstallEnabled(): bool
    {
        return (bool) App::config('php.auto_install', false);
    }

    /**
     * Welche Versionen der Planer von selbst installieren soll, die älteste zuerst.
     *
     * Nur neuere als die neueste vorhandene: Eine Quelle führt auch alte Zweige, und die will niemand ungefragt. Und nur, was
     * php.net als gepflegt nennt: Die Quelle führt Vorabversionen schon Monate vor der Freigabe.
     *
     * @param list<string> $offered
     * @param list<string> $installed
     * @param callable(string): string $phase Pflegestand eines Zweigs
     * @return list<string>
     */
    public static function newVersions(array $offered, array $installed, callable $phase): array
    {
        if ($installed === []) {
            return [];
        }
        usort($installed, 'version_compare');
        $neu = array_values(array_filter($offered, static fn (string $v): bool => version_compare($v, (string) end($installed), '>')
            && in_array($phase($v), [PhpReleases::ACTIVE, PhpReleases::SECURITY], true)));
        usort($neu, 'version_compare');

        return $neu;
    }

    /** Die ältere installierte Version mit den meisten Erweiterungen, '' wenn es keine gibt. */
    private function bestEquipped(string $version): string
    {
        return self::reference($version, $this->extensionsByVersion());
    }

    /** @return array<string, list<string>> */
    private function extensionsByVersion(): array
    {
        $aus = [];
        foreach ($this->installedVersions() as $version) {
            $aus[$version] = $this->installedExtensions($version);
        }

        return $aus;
    }

    /**
     * Nicht einfach die neueste: Fehlte dort schon etwas, erbte jede weitere Version die Lücke.
     *
     * @param array<string, list<string>> $installed Erweiterungen je Version
     */
    public static function reference(string $version, array $installed): string
    {
        $beste = '';
        foreach ($installed as $kandidat => $erweiterungen) {
            $kandidat = (string) $kandidat;
            if (version_compare($kandidat, $version, '<') && ($beste === '' || count($erweiterungen) >= count($installed[$beste]))) {
                $beste = $kandidat;
            }
        }

        return $beste;
    }

    /**
     * Installierte Versionen, denen Erweiterungen einer älteren fehlen. opcache steckt ab 8.5 im Kern.
     *
     * @param array<string, list<string>> $installed Erweiterungen je Version
     * @return array<string, string> Version => Vorbild
     */
    public static function incomplete(array $installed): array
    {
        $aus = [];
        foreach ($installed as $version => $erweiterungen) {
            $vorbild = self::reference((string) $version, $installed);
            if ($vorbild !== '' && array_diff($installed[$vorbild], $erweiterungen, ['opcache']) !== []) {
                $aus[(string) $version] = $vorbild;
            }
        }

        return $aus;
    }

    /**
     * Vor 0.21 installierte Versionen kamen ohne Erweiterungen. Webseiten darauf fanden etwa ihre Datenbank nicht. Der Planer
     * holt das nach, je Version höchstens dreimal im Abstand eines Tages: Manche Pakete gibt es für eine neue Version noch nicht.
     *
     * @return string die Version, für die ein Auftrag angelegt wurde, sonst ''
     */
    public function completeExtensions(int $now, bool $dryRun = false): string
    {
        foreach ($this->jobs(20) as $job) {
            if (in_array($job['status'], [self::JOB_PENDING, self::JOB_RUNNING], true)) {
                return '';
            }
        }
        $versuche = json_decode(SecuritySettings::get('php_completed', '{}'), true) ?: [];
        foreach (self::incomplete($this->extensionsByVersion()) as $version => $vorbild) {
            $version = (string) $version;
            [$zahl, $zuletzt] = $versuche[$version] ?? [0, 0];
            if ($zahl >= 3 || $now - $zuletzt < 86400 || !in_array($version, $this->offeredVersions(), true)) {
                continue;
            }
            if (!$dryRun) {
                SecuritySettings::save(['php_completed' => (string) json_encode([$version => [$zahl + 1, $now]] + $versuche)]);
                $this->createJob($version, [], true, $vorbild);
                $this->startWorker();
            }

            return $version;
        }

        return '';
    }

    /** Legt höchstens einen Auftrag an, mit den Erweiterungen der bisher neuesten Version. Gibt die Version zurück, sonst ''. */
    public function installNew(bool $dryRun = false): string
    {
        // Hier wird gefragt, nicht beim Seitenaufruf: apt-cache braucht gut eine Sekunde
        $this->availableVersions(true);
        // Immer eine nach der anderen: Die nächste richtet sich nach den Erweiterungen der vorigen
        foreach ($this->jobs(20) as $job) {
            if (in_array($job['status'], [self::JOB_PENDING, self::JOB_RUNNING], true)) {
                return '';
            }
        }
        $vorhanden = $this->installedVersions();
        foreach (self::newVersions($this->offeredVersions(), $vorhanden, PhpReleases::phase(...)) as $version) {
            if ($this->hasOpenJob($version)) {
                continue;
            }
            if (!$dryRun) {
                $this->createJob($version, [], true, $this->bestEquipped($version));
                $this->startWorker();
            }

            return $version;
        }

        return '';
    }

    /** Datei der Paketquelle mit mehreren PHP-Versionen, null wenn sie fehlt. */
    private static function sourceFile(): ?string
    {
        foreach (glob('/etc/apt/sources.list.d/*') ?: [] as $datei) {
            if (preg_match('#^[^\#]*packages\.sury\.org/php#m', (string) @file_get_contents($datei)) === 1) {
                return $datei;
            }
        }

        return null;
    }

    /** Fehlt auf diesem Debian oder Ubuntu die Paketquelle, aus der neue Versionen kommen? */
    public static function sourceMissing(): bool
    {
        $os = @parse_ini_file('/etc/os-release', false, INI_SCANNER_RAW) ?: [];

        return App::config('php.profile', 'debian') === 'debian' && in_array($os['ID'] ?? '', ['debian', 'ubuntu'], true) && self::sourceFile() === null;
    }

    /** Auftrag, die Paketquelle einzurichten. Welche das ist, steht fest im Helfer. */
    public function createSourceJob(): string
    {
        foreach ($this->jobs(20) as $job) {
            if (($job['source'] ?? false) === true && in_array($job['status'], [self::JOB_PENDING, self::JOB_RUNNING], true)) {
                throw new RuntimeException(t('phpsource.running'));
            }
        }

        return $this->writeJob(['source' => true]);
    }

    /**
     * Liegt für diese Version schon ein Auftrag, der noch nicht fehlgeschlagen ist?
     *
     * Ohne diese Frage legte der Planer in jedem Takt einen neuen Auftrag an,
     * solange apt noch mit dem ersten beschäftigt ist.
     *
     * Ein fertiger Auftrag zählt mit. Hat er die Version trotzdem nicht
     * eingespielt, stimmt etwas anderes nicht — dann soll der Planer nicht
     * minütlich einen neuen apt-Lauf starten, sondern es dabei belassen.
     * Ein gescheiterter zählt einen Tag lang, dann gibt es einen neuen Versuch.
     */
    public function hasOpenJob(string $version): bool
    {
        foreach ($this->jobs(50) as $job) {
            if ((string) ($job['version'] ?? '') === $version
                && ((string) ($job['status'] ?? '') !== self::JOB_FAILED || (int) strtotime((string) ($job['created_at'] ?? '')) > time() - 86400)) {
                return true;
            }
        }

        return false;
    }

    /** Erweiterungen, die laut Konfiguration angeboten werden. @return list<string> */
    public function offeredExtensions(): array
    {
        $extensions = (array) App::config('php.extensions', []);
        $allowed = array_values(array_filter(
            array_map('strval', $extensions),
            static fn (string $e): bool => self::isValidExtension($e)
        ));
        sort($allowed);

        return $allowed;
    }

    public static function isValidVersion(string $version): bool
    {
        return preg_match('/^\d{1}\.\d{1,2}$/', $version) === 1;
    }

    public static function isValidExtension(string $extension): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,30}$/', $extension) === 1;
    }

    /** Ersetzt die Platzhalter eines Profils für eine Version. */
    public function expand(string $pattern, string $version, string $extension = ''): string
    {
        if (!self::isValidVersion($version)) {
            throw new RuntimeException(t('msg.ungueltige_php_version', ['v1' => $version]));
        }

        return strtr($pattern, [
            '{v}' => $version,
            '{vs}' => str_replace('.', '', $version),
            '{ext}' => $extension,
        ]);
    }

    /**
     * Welche PHP-Versionen sind auf dem Server vorhanden?
     * @return list<string>
     */
    public function installedVersions(): array
    {
        $profile = $this->profile();
        $found = [];

        foreach (glob((string) $profile['version_glob'], GLOB_ONLYDIR) ?: [] as $directory) {
            $name = basename($directory);

            if (preg_match((string) $profile['version_pattern'], $name, $matches) !== 1) {
                continue;
            }

            // Debian liefert "8.3" direkt, Remi "php83" in zwei Gruppen
            $version = count($matches) >= 3 ? $matches[1] . '.' . $matches[2] : $name;
            // Ein Ordner allein heißt nichts: Pakete legen ihn auch für Versionen an, die es hier nicht gibt, oder lassen ihn zurück
            if (self::isValidVersion($version) && (is_file($this->expand((string) $profile['cli_binary'], $version)) || $this->fpmInstalled($version))) {
                $found[$version] = true;
            }
        }

        $versions = array_keys($found);
        usort($versions, 'version_compare');

        return $versions;
    }

    /**
     * Installierte Erweiterungen einer Version, abgeleitet aus den vorhandenen
     * Modul-Dateien. Das zeigt die installierten Pakete, unabhängig davon, ob
     * PHP gerade ausgeführt werden darf.
     *
     * @return list<string>
     */
    public function installedExtensions(string $version): array
    {
        $profile = $this->profile();
        $found = [];

        foreach ([(string) $profile['mods_dir'], (string) $profile['fpm_conf_dir']] as $pattern) {
            $directory = $this->expand($pattern, $version);
            foreach (glob($directory . '/*.ini') ?: [] as $file) {
                // "20-redis.ini" oder "redis.ini" -> "redis"
                $name = (string) preg_replace('/^\d+-/', '', basename($file, '.ini'));
                if (self::isValidExtension($name)) {
                    $found[$name] = true;
                }
            }
        }

        $extensions = array_keys($found);
        sort($extensions);

        return $extensions;
    }

    public function fpmInstalled(string $version): bool
    {
        return is_file($this->expand((string) $this->profile()['fpm_binary'], $version));
    }

    /**
     * Überblick für die Einstellungsseite.
     * @return list<array<string, mixed>>
     */
    public function overview(): array
    {
        $installed = $this->installedVersions();
        $versions = array_values(array_unique(array_merge($installed, $this->offeredVersions())));
        usort($versions, 'version_compare');

        $rows = [];
        foreach ($versions as $version) {
            $isInstalled = in_array($version, $installed, true);
            $rows[] = [
                'version' => $version,
                'installed' => $isInstalled,
                'fpm' => $isInstalled && $this->fpmInstalled($version),
                'extensions' => $isInstalled ? $this->installedExtensions($version) : [],
                'offered' => in_array($version, $this->offeredVersions(), true),
            ];
        }

        return $rows;
    }

    // -----------------------------------------------------------------------
    // Aufträge

    public function jobsDir(): string
    {
        return rtrim((string) App::config('php.jobs_dir', ''), '/');
    }

    /**
     * Legt einen Auftrag an. Der Auftrag enthält nur Auswahlwerte, keine
     * Paketnamen: der Helfer setzt die Namen selbst aus seinem Profil zusammen.
     *
     * @param list<string> $extensions
     * @param string $like übernimmt zusätzlich die Erweiterungen dieser installierten Version. Ohne Angabe und ohne ausgewählte
     *   Erweiterungen ist es die Vorgabe des Servers: Ein nacktes PHP ohne MySQL nützt keiner Webseite
     */
    public function createJob(string $version, array $extensions, bool $withFpm, string $like = ''): string
    {
        if (!in_array($version, $this->offeredVersions(), true)) {
            throw new RuntimeException(t('msg.diese_php_version_wird_nicht_angeboten', ['v1' => $version]));
        }

        $allowed = $this->offeredExtensions();
        $selected = [];
        foreach ($extensions as $extension) {
            if (!in_array($extension, $allowed, true)) {
                throw new RuntimeException(t('msg.diese_erweiterung_wird_nicht_angeboten', ['v1' => $extension]));
            }
            $selected[] = $extension;
        }

        if ($selected === [] && !$withFpm) {
            throw new RuntimeException(t('msg.es_wurde_nichts_zum_installieren_ausgewaeh'));
        }

        // Webseiten ohne eigene Angabe nehmen die neueste Version. Sie sollen bleiben, wo sie sind, bis ein Mensch umstellt
        $vorhanden = $this->installedVersions();
        if ($withFpm && $vorhanden !== [] && version_compare($version, (string) end($vorhanden), '>')
            && (string) App::config('hosting.default_php_version', '') === '') {
            PanelOptions::save(['hosting.default_php_version' => Hosting::phpVersion('')]);
        }

        if ($like === '' && $withFpm && $selected === []) {
            $like = $this->bestEquipped($version);
        }

        return $this->writeJob(['version' => $version, 'extensions' => array_values(array_unique($selected)), 'fpm' => $withFpm]
            + ($like === '' || $like === $version ? [] : ['like' => $like]));
    }

    /** @param array<string, mixed> $angaben */
    private function writeJob(array $angaben): string
    {
        $directory = $this->jobsDir();
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new RuntimeException(t('msg.auftragsordner_konnte_nicht_angelegt_werde', ['v1' => $directory]));
        }

        $id = gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
        $job = [
            'id' => $id,
            'created_at' => gmdate('c'),
            'profile' => (string) App::config('php.profile', 'debian'),
        ] + $angaben;

        $path = $directory . '/' . $id . '.json';
        if (file_put_contents($path, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden', ['v1' => $path]));
        }

        chmod($path, 0640);

        return $id;
    }

    /** Stößt den Helfer an. Er läuft im Hintergrund weiter. */
    public function startWorker(): void
    {
        $command = trim((string) App::config('php.install_command', ''));
        if ($command === '') {
            throw new RuntimeException(t('msg.kein_befehl_konfiguriert_php_install_comma'));
        }

        // Abgekoppelt starten: apt braucht Minuten, der Request darf nicht warten
        $handle = popen($command . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Aufträge, neueste zuerst.
     * @return list<array<string, mixed>>
     */
    public function jobs(int $limit = 10): array
    {
        $directory = $this->jobsDir();
        $files = glob($directory . '/*.json') ?: [];
        rsort($files, SORT_STRING);

        $jobs = [];
        foreach (array_slice($files, 0, $limit) as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }

            $id = (string) ($data['id'] ?? basename($file, '.json'));
            $data['status'] = $this->jobStatus($directory, $id);
            $data['log'] = $this->jobLog($directory, $id);
            $jobs[] = $data;
        }

        return $jobs;
    }

    /**
     * Bricht der Helfer mitten im Lauf ab, bliebe die Markierung "läuft" für
     * immer liegen und die Oberfläche würde sich endlos neu laden. Nach dieser
     * Zeit gilt ein Auftrag deshalb als fehlgeschlagen.
     */
    private const STALE_AFTER_SECONDS = 900;

    private function jobStatus(string $directory, string $id): string
    {
        foreach ([self::JOB_DONE, self::JOB_FAILED] as $status) {
            if (is_file($directory . '/' . $id . '.' . $status)) {
                return $status;
            }
        }

        $running = $directory . '/' . $id . '.' . self::JOB_RUNNING;
        if (is_file($running)) {
            return ProcessRunner::lockFree('/run/sernuvio-php.lock') || time() - (int) filemtime($running) > self::STALE_AFTER_SECONDS
                ? self::JOB_FAILED
                : self::JOB_RUNNING;
        }

        // Ein Auftrag, den niemand aufgegriffen hat, wartet nicht ewig
        $job = $directory . '/' . $id . '.json';
        if (is_file($job) && time() - (int) filemtime($job) > self::STALE_AFTER_SECONDS) {
            return self::JOB_FAILED;
        }

        return self::JOB_PENDING;
    }

    private function jobLog(string $directory, string $id): string
    {
        $path = $directory . '/' . $id . '.log';
        if (!is_file($path)) {
            return '';
        }

        $content = (string) file_get_contents($path);

        // Nur das Ende zeigen; apt ist gesprächig
        return mb_substr($content, -4000);
    }
}
