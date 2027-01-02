<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\MetricRepository;
use Sernuvio\Repositories\UsageRepository;

/**
 * Quoten je Webseite.
 *
 * Durchgesetzt wird in der Anwendung, nicht vom Dateisystem. Echte Quoten des
 * Kernels setzen einen eigenen Systembenutzer je Webseite voraus; bis dahin
 * misst Sernuvio selbst und sagt an den Stellen nein, an denen es etwas zu
 * sagen hat: Hochladen, Datei anlegen, Datenbank anlegen, Zugang anlegen,
 * Aufgabe anlegen. Wer per FTP oder SSH daran vorbeiarbeitet, kann eine
 * Grenze überschreiten — sichtbar ist das dann trotzdem, denn gemessen wird
 * das Verzeichnis und nicht die Summe der erlaubten Vorgänge.
 *
 * Sechs Grenzen, 0 heißt jeweils: keine.
 *
 *   disk         Dokumentenverzeichnis in Bytes
 *   databases    Summe der Datenbanken in Bytes
 *   traffic      ausgehende Bytes im laufenden Monat
 *   db_count     Anzahl Datenbanken
 *   credentials  Anzahl FTP- und SSH-Zugänge
 *   tasks        Anzahl geplanter Aufgaben
 */
final class QuotaManager
{
    public const DIMENSIONS = ['disk', 'databases', 'traffic', 'db_count', 'credentials', 'tasks'];

    /** Was bei erreichtem Traffic-Limit geschieht. */
    public const TRAFFIC_ACTIONS = ['none', 'suspend'];

    /** Ab diesem Anteil färbt sich der Balken. */
    /** Die gemeinsame Schwelle; die Rechnung steht in QuotaTable. */
    public const WARN_AT = QuotaTable::WARN_AT;

    private readonly UsageRepository $belegung;

    public function __construct(?UsageRepository $belegung = null)
    {
        $this->belegung = $belegung ?? new UsageRepository();
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('quotas.enabled', false);
    }

    /** Megabyte, wie sie in der Oberfläche eingegeben werden, als Bytes. */
    public static function toBytes(int $megabyte): int
    {
        return max(0, $megabyte) * 1024 * 1024;
    }

    public static function clampLimit(int $wert): int
    {
        return max(0, min(100000000, $wert));
    }

    /**
     * Die Grenzen einer Webseite, in Bytes beziehungsweise Stück.
     *
     * @param array<string, mixed> $website
     * @return array<string, int>
     */
    public function limits(array $website): array
    {
        return [
            'disk' => self::toBytes((int) ($website['quota_disk_mb'] ?? 0)),
            'databases' => self::toBytes((int) ($website['quota_db_mb'] ?? 0)),
            'traffic' => self::toBytes((int) ($website['quota_traffic_mb'] ?? 0)),
            'db_count' => max(0, (int) ($website['quota_databases'] ?? 0)),
            'credentials' => max(0, (int) ($website['quota_credentials'] ?? 0)),
            'tasks' => max(0, (int) ($website['quota_tasks'] ?? 0)),
        ];
    }

    /**
     * Belegung einer Webseite. Platz und Datenbankgröße kommen aus der
     * gespeicherten Messung, die Zählwerte frisch aus der Datenbank — die
     * kosten nichts.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public function usage(array $website): array
    {
        $id = (int) $website['id'];
        $gemessen = $this->belegung->find($id);
        $monat = (new DateTimeImmutable('now'))->format('Y-m');
        $traffic = (new MetricRepository())->trafficSum($id, $monat . '-01', $monat . '-31');

        return [
            'disk' => (int) ($gemessen['disk_bytes'] ?? 0),
            'disk_files' => (int) ($gemessen['disk_files'] ?? 0),
            'databases' => (int) ($gemessen['db_bytes'] ?? 0),
            'backups' => (int) ($gemessen['backup_bytes'] ?? 0),
            'traffic' => (int) $traffic['bytes'],
            'requests' => (int) $traffic['requests'],
            'db_count' => (HostedSite::validKey($website['hosting_key'] ?? null)
                ? HostedDatabases::count($website)
                : (new DatabaseRepository())->countForWebsite($id) + count(WebsiteSqlite::managed($website))
                    + (WebsiteSqlite::info((string) $website['domain']) === null ? 0 : 1))
                + (new \Sernuvio\Repositories\PostgresRepository())->count($id),
            'credentials' => (new CredentialRepository())->countForWebsite($id),
            'tasks' => (new CronRepository())->countForWebsite($id),
            'measured_at' => $gemessen['measured_at'] ?? null,
            'month' => $monat,
        ];
    }

    /**
     * Grenzen und Belegung nebeneinander, fertig für die Anzeige.
     *
     * @param array<string, mixed> $website
     * @return array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}>
     */
    public function state(array $website, ?array $belegung = null): array
    {
        $grenzen = $this->limits($website);
        $belegt = $belegung ?? $this->usage($website);
        return QuotaTable::build(self::DIMENSIONS, $belegt, $grenzen);
    }

    /** Ist die Grenze erreicht? Ohne Grenze (0) gibt es keine Überschreitung. */
    public static function trafficExceeded(int $verbraucht, int $limit): bool
    {
        return $limit > 0 && $verbraucht >= $limit;
    }

    /**
     * Hält Webseiten an, deren Traffic-Limit für diesen Monat erreicht ist und die dafür
     * „suspend“ eingestellt haben. Gesetzt wird nur der Status, wie bei einer Änderung von
     * Hand; die Serverkonfiguration folgt beim nächsten Schreiben. Liefert die Anzahl der
     * neu angehaltenen Webseiten.
     */
    public function enforceTraffic(): int
    {
        if (!self::isEnabled()) {
            return 0;
        }

        $monat = (new DateTimeImmutable('now'))->format('Y-m');
        $metrik = new MetricRepository();
        $webseiten = new \Sernuvio\Repositories\WebsiteRepository();
        $meldung = new NotificationManager();
        $angehalten = 0;

        foreach ($webseiten->all() as $website) {
            if ((string) ($website['traffic_action'] ?? 'none') !== 'suspend') {
                continue;
            }

            $limit = self::toBytes((int) ($website['quota_traffic_mb'] ?? 0));
            if ($limit <= 0) {
                continue;
            }

            $id = (int) $website['id'];
            $verbraucht = (int) $metrik->trafficSum($id, $monat . '-01', $monat . '-31')['bytes'];
            $ueber = self::trafficExceeded($verbraucht, $limit);

            if ($ueber && (string) $website['status'] === 'active') {
                $webseiten->setStatus($id, 'suspended');
                $angehalten++;
            }

            $meldung->trafficState((string) $website['domain'], $ueber);
        }

        return $angehalten;
    }

    /**
     * Darf das noch? Liefert eine leere Zeichenkette, wenn ja, sonst den Grund.
     *
     * @param array<string, mixed> $website
     * @param int $zusatz zusätzliche Bytes beziehungsweise Stück
     */
    public function check(array $website, string $dimension, int $zusatz = 1): string
    {
        if (!self::isEnabled() || !in_array($dimension, self::DIMENSIONS, true)) {
            return '';
        }

        $grenze = $this->limits($website)[$dimension];

        if ($grenze <= 0) {
            return '';
        }

        $belegt = (int) ($this->usage($website)[$dimension] ?? 0);

        if ($belegt + $zusatz <= $grenze) {
            return '';
        }

        $inBytes = in_array($dimension, ['disk', 'databases', 'traffic'], true);

        return t('quota.exceeded_' . $dimension, [
            'used' => $inBytes ? bytes_text($belegt) : (string) $belegt,
            'limit' => $inBytes ? bytes_text($grenze) : (string) $grenze,
        ]);
    }

    /**
     * Ist eine Grenze überschritten? Für Hinweise in der Oberfläche.
     *
     * @param array<string, mixed> $website
     * @return list<string> die betroffenen Dimensionen
     */
    public function exceeded(array $website, ?array $zustand = null): array
    {
        if (!self::isEnabled()) {
            return [];
        }

        $zustand ??= $this->state($website);

        return array_values(array_keys(array_filter(
            $zustand,
            static fn (array $eintrag): bool => $eintrag['over']
        )));
    }

    // --- Messen ------------------------------------------------------------

    /**
     * Platz und Datenbankgröße einer Webseite messen und festhalten.
     *
     * @param array<string, mixed> $website
     * @return array{disk: int, files: int, databases: int, backups: int, duration_ms: int}
     */
    public function measure(array $website): array
    {
        $start = microtime(true);
        $id = (int) $website['id'];

        $platte = ($website['hosting_server_id'] ?? null) !== null
            ? ClusterHosting::request($website, 'usage')
            : $this->measureDir((string) $website['document_root']);
        $sqlite = WebsiteSqlite::info((string) $website['domain']);
        $datenbanken = $this->measureDatabases($id) + (int) ($sqlite['size'] ?? 0)
            + array_sum(array_column(WebsiteSqlite::managed($website), 'size'));
        $sicherungen = $this->measureBackups($id);

        $dauer = (int) round((microtime(true) - $start) * 1000);

        $this->belegung->store($id, [
            'disk_bytes' => $platte['bytes'],
            'disk_files' => $platte['files'],
            'db_bytes' => $datenbanken,
            'backup_bytes' => $sicherungen,
            'measured_at' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'duration_ms' => $dauer,
        ]);

        return [
            'disk' => $platte['bytes'],
            'files' => $platte['files'],
            'databases' => $datenbanken,
            'backups' => $sicherungen,
            'duration_ms' => $dauer,
        ];
    }

    /**
     * Größe eines Verzeichnisses. Erst du, weil es dafür gebaut ist; wenn es
     * das nicht gibt, zählt PHP selbst durch.
     *
     * @return array{bytes: int, files: int}
     */
    public function measureDir(string $pfad): array
    {
        $pfad = rtrim($pfad, '/');

        if ($pfad === '' || !is_dir($pfad)) {
            return ['bytes' => 0, 'files' => 0];
        }

        // **Erst auflösen.** Bei einer Release-Struktur ist das
        // Dokumentenverzeichnis ein Symlink (`…/current` auf
        // `…/releases/<zeitstempel>`), und weder `du` noch `find` folgen
        // einem Symlink von sich aus. Ohne diese Zeile misst `du -sb` den
        // Symlink selbst: sein Platzbedarf ist die Länge des Zielpfads, also
        // rund fünfzig Bytes, und `find` zählt null Dateien. Die Webseite
        // sieht dann leer aus, obwohl sie voll ist.
        //
        // Aufgelöst statt mit `du -sbL` gemessen: -L würde auch *innen*
        // jedem Symlink folgen und damit Verzeichnisse mitzählen, die gar
        // nicht zur Webseite gehören.
        $aufgeloest = realpath($pfad);

        if ($aufgeloest !== false) {
            $pfad = rtrim($aufgeloest, '/');
        }

        $du = $this->locate(['du']);

        if ($du !== null) {
            $ergebnis = $this->exec([$du, '-sb', '--', $pfad]);

            if ($ergebnis['code'] === 0 && preg_match('/^(\d+)/', trim($ergebnis['output']), $treffer) === 1) {
                return ['bytes' => (int) $treffer[1], 'files' => $this->countFiles($pfad)];
            }
        }

        return $this->walk($pfad);
    }

    /** @return array{bytes: int, files: int} */
    private function walk(string $pfad): array
    {
        $bytes = 0;
        $dateien = 0;
        $stapel = [$pfad];
        $grenze = max(1000, (int) App::config('quotas.max_entries', 500000));

        while ($stapel !== []) {
            $aktuell = array_pop($stapel);

            foreach (scandir($aktuell) ?: [] as $eintrag) {
                if ($eintrag === '.' || $eintrag === '..') {
                    continue;
                }

                $voll = $aktuell . '/' . $eintrag;

                // Verknüpfungen nicht verfolgen: sonst zählt ein Link nach /
                // das halbe System mit, und Schleifen laufen endlos.
                if (is_link($voll)) {
                    continue;
                }

                if (is_dir($voll)) {
                    $stapel[] = $voll;

                    continue;
                }

                $bytes += (int) @filesize($voll);
                $dateien++;

                if ($dateien >= $grenze) {
                    return ['bytes' => $bytes, 'files' => $dateien];
                }
            }
        }

        return ['bytes' => $bytes, 'files' => $dateien];
    }

    private function countFiles(string $pfad): int
    {
        $find = $this->locate(['find']);

        if ($find === null) {
            return 0;
        }

        return $this->countLines([$find, $pfad, '-type', 'f']);
    }

    private function measureDatabases(int $websiteId): int
    {
        $eigene = Postgres::enabled() ? array_column((new \Sernuvio\Repositories\PostgresRepository())->forWebsite($websiteId), 'name') : [];

        return $this->measureMysql($websiteId) + ($eigene === [] ? 0 : (int) array_sum(array_intersect_key(Postgres::sizes(), array_flip($eigene))));
    }

    private function measureMysql(int $websiteId): int
    {
        if (!MysqlManager::isEnabled()) {
            return 0;
        }

        try {
            $mysql = new MysqlManager();

            if ($mysql->check() !== null) {
                return 0;
            }
        } catch (RuntimeException) {
            return 0;
        }

        $summe = 0;

        try {
            foreach ((new DatabaseRepository())->forWebsite($websiteId) as $zeile) {
                $summe += (int) ($mysql->size((string) $zeile['name']) ?? 0);
            }
        } catch (RuntimeException) {
            // Der Server ist gerade weggebrochen: lieber messen, was geht
        }

        return $summe;
    }

    private function measureBackups(int $websiteId): int
    {
        if (!BackupManager::isEnabled()) {
            return 0;
        }

        try {
            return (new BackupManager())->usedBytes($websiteId);
        } catch (RuntimeException) {
            return 0;
        }
    }

    /**
     * Die Webseite, deren Messung am längsten her ist — der Planer frischt je
     * Takt eine auf. Noch nie gemessene kommen zuerst.
     *
     * @return ?array<string, mixed>
     */
    public function nextToMeasure(int $alterMinuten): ?array
    {
        return $this->belegung->oldest(
            (new DateTimeImmutable('now'))->modify('-' . max(1, $alterMinuten) . ' minutes')
                ->format('Y-m-d H:i:s')
        );
    }

    public function forget(int $websiteId): void
    {
        $this->belegung->delete($websiteId);
    }

    // --- Innereien ---------------------------------------------------------

    /** @param list<string> $kandidaten */
    private function locate(array $kandidaten): ?string
    {
        foreach ($kandidaten as $name) {
            foreach (['/usr/bin', '/bin', '/usr/local/bin'] as $ordner) {
                if (is_executable($ordner . '/' . $name)) {
                    return $ordner . '/' . $name;
                }
            }
        }

        return null;
    }

    /**
     * Zeilen einer Ausgabe zählen, ohne sie zu behalten. Bei einem
     * Dokumentenverzeichnis mit hunderttausend Dateien ist der Unterschied
     * zwischen „zählen" und „sammeln" ein Vielfaches des Arbeitsspeichers.
     *
     * @param list<string> $args
     */
    private function countLines(array $args): int
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = @proc_open($args, $descriptors, $pipes, null, [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'LC_ALL' => 'C',
        ]);

        if (!is_resource($process)) {
            return 0;
        }

        $anzahl = 0;

        while (!feof($pipes[1])) {
            $stueck = fread($pipes[1], 262144);

            if (!is_string($stueck) || $stueck === '') {
                break;
            }

            $anzahl += substr_count($stueck, "\n");
        }

        fclose($pipes[1]);
        proc_close($process);

        return $anzahl;
    }

    /**
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function exec(array $args): array
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($args, $descriptors, $pipes, null, [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'LC_ALL' => 'C',
        ]);

        if (!is_resource($process)) {
            return ['code' => -1, 'output' => ''];
        }

        $ausgabe = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $ausgabe];
    }
}
