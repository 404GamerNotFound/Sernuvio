<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Repositories\MetricRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Leistungsanzeige: Messwerte sammeln und zugänglich machen.
 *
 * Zwei Quellen, beide ohne Sonderrechte:
 *
 *   Server    /proc, gelesen von Core\SystemMetrics
 *   Webseite  das Zugriffsprotokoll, das der vHost ohnehin schreibt
 *
 * Der Traffic wird fortlaufend gezählt, nicht jedes Mal neu berechnet: der
 * Sammler merkt sich je Webseite, bis wohin er gelesen hat, und addiert nur
 * das Neue. Dadurch kostet das Zählen auch bei einem Protokoll von hundert
 * Megabyte nichts, und wenn logrotate die Datei wechselt, wird das bemerkt —
 * der Rest der alten Datei wird dann noch mitgenommen.
 */
final class MonitorManager
{
    /** Monatsnamen, wie sie im Protokoll stehen. */
    private const MONTHS = [
        'Jan' => '01', 'Feb' => '02', 'Mar' => '03', 'Apr' => '04',
        'May' => '05', 'Jun' => '06', 'Jul' => '07', 'Aug' => '08',
        'Sep' => '09', 'Oct' => '10', 'Nov' => '11', 'Dec' => '12',
    ];

    private readonly MetricRepository $werte;

    public function __construct(?MetricRepository $werte = null)
    {
        $this->werte = $werte ?? new MetricRepository();
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('monitor.enabled', false);
    }

    public function runDir(): string
    {
        $dir = (string) App::config('monitor.run_dir', '');

        if ($dir === '') {
            throw new RuntimeException(t('msg.kein_arbeitsordner_fuer_die_leistungsanzei'));
        }

        $dir = rtrim($dir, '/');

        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(t('msg.verzeichnis_liess_sich_nicht_anlegen', ['v1' => $dir]));
        }

        return $dir;
    }

    public function metrics(): SystemMetrics
    {
        return new SystemMetrics($this->runDir());
    }

    // --- Messen ------------------------------------------------------------

    /**
     * Momentaufnahme für die Oberfläche. Misst CPU und Netz über ein kurzes
     * Fenster in diesem Aufruf und fasst den Rest dazu.
     *
     * @return array<string, mixed>
     */
    public function current(): array
    {
        $metrik = $this->metrics();
        $sofort = $metrik->instant((float) App::config('monitor.instant_window', 0.2));

        return [
            'available' => SystemMetrics::available(),
            'taken_at' => (new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'load' => $metrik->load(),
            'memory' => $metrik->memory(),
            'disk' => $metrik->disk($this->diskPath()),
            'cpu_percent' => $sofort['cpu_percent'],
            'net_rx' => $sofort['net_rx'],
            'net_tx' => $sofort['net_tx'],
            'processes' => $metrik->processes(),
            'uptime' => $metrik->uptime(),
        ];
    }

    /**
     * Eine Zeile für den Verlauf schreiben. Ruft der Planer auf; CPU und Netz
     * sind hier der Mittelwert seit der vorigen Messung.
     *
     * @return array<string, mixed>
     */
    public function sample(?DateTimeImmutable $zeit = null): array
    {
        $metrik = $this->metrics();
        $last = $metrik->load();
        $mem = $metrik->memory();
        $disk = $metrik->disk($this->diskPath());
        $raten = $metrik->sinceLast();

        $zeile = [
            'taken_at' => ($zeit ?? new DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
            'load1' => $last['load1'] ?? null,
            'load5' => $last['load5'] ?? null,
            'load15' => $last['load15'] ?? null,
            'cores' => $last['cores'] ?? null,
            'cpu_percent' => $raten['cpu_percent'],
            'mem_total' => $mem['total'] ?? null,
            'mem_used' => $mem['used'] ?? null,
            'mem_cached' => $mem['cached'] ?? null,
            'swap_total' => $mem['swap_total'] ?? null,
            'swap_used' => $mem['swap_used'] ?? null,
            'disk_total' => $disk['total'] ?? null,
            'disk_used' => $disk['used'] ?? null,
            'net_rx' => $raten['net_rx'],
            'net_tx' => $raten['net_tx'],
            'processes' => $metrik->processes(),
            'uptime' => $metrik->uptime(),
        ];

        $this->werte->addSample($zeile);

        return $zeile;
    }

    /** Die Platte, die zählt: die, auf der die Webseiten liegen. */
    public function diskPath(): string
    {
        $pfad = trim((string) App::config('monitor.disk_path', ''));

        return $pfad !== '' ? $pfad : (string) App::config('hosting.vhost_root', '/');
    }

    // --- Traffic je Webseite ------------------------------------------------

    /**
     * Neue Zeilen im Zugriffsprotokoll einer Webseite zählen.
     *
     * @param array<string, mixed> $website
     * @return array{bytes: int, requests: int, errors: int, read: int}
     */
    public function collectTraffic(array $website): array
    {
        $empty = ['bytes' => 0, 'requests' => 0, 'errors' => 0, 'read' => 0];
        $websiteId = (int) $website['id'];
        $logs = new LogManager();
        $path = $logs->path($website, 'access');
        if ($path === null || $logs->accessStatus($path) !== 'ready') {
            return $empty;
        }

        $position = $this->werte->trafficPosition($websiteId, $path);
        $legacy = $position === null ? $this->readOffset($websiteId) : [];
        $legacyOffset = ($legacy['path'] ?? null) === $path ? (int) ($legacy['offset'] ?? 0) : 0;
        $offset = max(0, (int) ($position['byte_offset'] ?? $legacyOffset));

        $file = LogManager::open($path);
        if ($file === null) {
            return $empty;
        }

        $days = [];
        $read = 0;
        $previous = null;
        $chunk = max(65536, (int) App::config('monitor.chunk_bytes', 4194304));
        try {
            $stat = fstat($file);
            if ($stat === false) {
                return $empty;
            }

            $rotated = $position === null ? $stat['size'] < $offset : !self::sameFile($position, $stat);
            if ($rotated) {
                // Drain the previous file first, including backlogs larger than one batch.
                $previous = $this->scanPrevious($path, $position, $offset, $chunk, $days, $read);
                $offset = $previous === null ? 0 : $offset;
            } elseif ($stat['size'] < $offset) {
                $offset = 0;
            }

            if ($previous !== null) {
                $stat = $previous;
            } elseif ($stat['size'] > $offset) {
                $read += $this->scan($file, $offset, $chunk, $days);
            }
        } finally {
            fclose($file);
        }

        if ($position !== null && self::sameFile($position, $stat) && $offset === (int) $position['byte_offset']
            && $days === []) {
            return $empty;
        }

        $saved = $this->werte->recordTraffic(
            $websiteId,
            $path,
            $stat['dev'],
            $stat['ino'],
            $offset,
            $position === null ? null : (int) $position['revision'],
            $days,
            (new DateTimeImmutable('now'))->format('Y-m-d H:i:s')
        );

        if (!$saved) {
            return $empty;
        }

        return [
            'bytes' => array_sum(array_column($days, 'bytes')),
            'requests' => array_sum(array_column($days, 'requests')),
            'errors' => array_sum(array_column($days, 'errors')),
            'read' => $read,
        ];
    }

    private static function sameFile(array $position, array $stat): bool
    {
        return (int) $position['device'] === $stat['dev'] && (int) $position['inode'] === $stat['ino'];
    }

    /** Returns the previous file's identity when its backlog needs another pass. */
    private function scanPrevious(string $path, ?array $position, int &$offset, int $chunk, array &$days, int &$read): ?array
    {
        $previousPath = $path . '.1';
        clearstatcache(true, $previousPath);
        if (is_link($previousPath) || !is_file($previousPath)) {
            return null;
        }

        $file = LogManager::open($previousPath);
        if ($file === null) {
            return null;
        }

        try {
            $stat = fstat($file);
            if ($stat === false || ($position !== null && !self::sameFile($position, $stat))) {
                return null;
            }

            $start = $offset;
            $read += $this->scan($file, $offset, $chunk, $days);

            return $offset > $start && $stat['size'] - $start > $chunk ? $stat : null;
        } finally {
            fclose($file);
        }
    }

    /**
     * Alle Webseiten durchgehen. Der Planer ruft das in jedem Takt — das
     * Lesen ist fortlaufend und damit billig.
     *
     * @return array{websites: int, bytes: int, requests: int}
     */
    public function collectAll(): array
    {
        $summe = ['websites' => 0, 'bytes' => 0, 'requests' => 0];

        foreach ((new WebsiteRepository())->all() as $website) {
            $teil = $this->collectTraffic($website);

            if ($teil['read'] > 0) {
                $summe['websites']++;
                $summe['bytes'] += $teil['bytes'];
                $summe['requests'] += $teil['requests'];
            }
        }

        return $summe;
    }

    /**
     * Ein Stück Protokoll lesen und auszählen. Eine angefangene letzte Zeile
     * bleibt liegen: beim nächsten Mal ist sie vollständig.
     *
     * @param resource $file
     * @param array<string, array{bytes: int, requests: int, errors: int}> $tage
     */
    private function scan($file, int &$offset, int $chunk, array &$tage): int
    {
        if (fseek($file, $offset) !== 0) {
            return 0;
        }

        $daten = (string) fread($file, $chunk);
        // Nur bis zur letzten vollständigen Zeile auswerten
        $letzte = strrpos($daten, "\n");

        if ($letzte === false) {
            return 0;
        }

        $offset += $letzte + 1;
        $zeilen = explode("\n", substr($daten, 0, $letzte));
        $heute = (new DateTimeImmutable('now'))->format('Y-m-d');

        foreach ($zeilen as $zeile) {
            if ($zeile === '') {
                continue;
            }

            $werte = $this->parseLine($zeile);

            if ($werte === null) {
                continue;
            }

            $tag = $werte['day'] ?? $heute;
            $tage[$tag] ??= ['bytes' => 0, 'requests' => 0, 'errors' => 0];
            $tage[$tag]['bytes'] += $werte['bytes'];
            $tage[$tag]['requests']++;

            if ($werte['status'] >= 400) {
                $tage[$tag]['errors']++;
            }
        }

        return count($zeilen);
    }

    /**
     * Eine Zeile im kombinierten Format auswerten, wie nginx und Apache sie
     * schreiben: … [19/Nov/2026:11:30:00 +0100] "GET /x HTTP/1.1" 200 1234 …
     *
     * @return ?array{day: ?string, status: int, bytes: int}
     */
    public function parseLine(string $zeile): ?array
    {
        if (preg_match('/"[A-Z]+ [^"]*"\s+(\d{3})\s+(\d+|-)/', $zeile, $treffer) !== 1) {
            return null;
        }

        $tag = null;

        if (preg_match('/\[(\d{2})\/([A-Za-z]{3})\/(\d{4}):/', $zeile, $zeit) === 1) {
            $monat = self::MONTHS[ucfirst(strtolower($zeit[2]))] ?? null;

            if ($monat !== null) {
                $tag = $zeit[3] . '-' . $monat . '-' . $zeit[1];
            }
        }

        return [
            'day' => $tag,
            'status' => (int) $treffer[1],
            'bytes' => $treffer[2] === '-' ? 0 : (int) $treffer[2],
        ];
    }

    // --- Abfragen für die Oberfläche ---------------------------------------

    /** @return list<array<string, mixed>> */
    public function history(int $stunden): array
    {
        $von = (new DateTimeImmutable('now'))->modify('-' . max(1, $stunden) . ' hours');

        return $this->werte->since($von->format('Y-m-d H:i:s'));
    }

    public function latest(): ?array
    {
        return $this->werte->latest();
    }

    /** Traffic eines Monats, etwa für die Quote. Monat als YYYY-MM. */
    public function trafficOfMonth(int $websiteId, ?string $monat = null): array
    {
        $monat ??= (new DateTimeImmutable('now'))->format('Y-m');

        return $this->werte->trafficSum($websiteId, $monat . '-01', $monat . '-31');
    }

    /** @return list<array<string, mixed>> */
    public function trafficDays(int $websiteId, int $tage = 30): array
    {
        $bis = new DateTimeImmutable('today');
        $von = $bis->modify('-' . max(1, $tage - 1) . ' days');

        return self::fillDays(
            $this->werte->trafficBetween($websiteId, $von->format('Y-m-d'), $bis->format('Y-m-d')),
            $von,
            $bis
        );
    }

    /**
     * Tage ohne Eintrag mit Nullen auffüllen. Ohne das zeigte eine Kurve über
     * dreißig Tage genau die drei Tage, an denen etwas los war — und sähe aus
     * wie eine Kurve über drei Tage.
     *
     * @param list<array<string, mixed>> $zeilen
     * @return list<array<string, mixed>>
     */
    public static function fillDays(array $zeilen, DateTimeImmutable $von, DateTimeImmutable $bis): array
    {
        if ($zeilen === []) {
            return [];
        }

        $nachTag = [];

        foreach ($zeilen as $zeile) {
            $nachTag[(string) $zeile['day']] = $zeile;
        }

        $aus = [];
        $tag = $von->setTime(0, 0);
        $ende = $bis->setTime(0, 0);

        while ($tag <= $ende) {
            $schluessel = $tag->format('Y-m-d');
            $aus[] = $nachTag[$schluessel] ?? [
                'day' => $schluessel,
                'bytes' => 0,
                'requests' => 0,
                'errors' => 0,
            ];

            $tag = $tag->modify('+1 day');
        }

        return $aus;
    }

    /** Dienste, die zu diesem Server gehören, und ob sie laufen. */
    public function services(): array
    {
        $metrik = $this->metrics();
        $webserver = (string) App::config('hosting.webserver', 'nginx');

        $dienste = [
            ['id' => 'webserver', 'name' => $webserver, 'running' => false],
            ['id' => 'fpm', 'name' => 'php-fpm', 'running' => false],
            ['id' => 'mysql', 'name' => 'mariadb', 'running' => false],
            ['id' => 'cron', 'name' => 'cron', 'running' => false],
        ];

        $namen = [
            'webserver' => $webserver === 'apache' ? ['apache2', 'httpd'] : ['nginx'],
            'fpm' => ['php-fpm', ...array_map(static fn (int $n): string => 'php-fpm8.' . $n, range(1, 9))],
            'mysql' => ['mariadbd', 'mysqld'],
            'cron' => ['cron', 'crond'],
        ];

        foreach ($dienste as $i => $dienst) {
            foreach ($namen[$dienst['id']] as $name) {
                if ($metrik->processRunning($name)) {
                    $dienste[$i]['running'] = true;

                    break;
                }
            }
        }

        return $dienste;
    }

    // --- Aufräumen ---------------------------------------------------------

    public function prune(): int
    {
        $tage = max(1, (int) App::config('monitor.keep_days', 30));
        $trafficTage = max($tage, (int) App::config('monitor.keep_traffic_days', 400));
        $jetzt = new DateTimeImmutable('now');

        return $this->werte->pruneSamples($jetzt->modify('-' . $tage . ' days')->format('Y-m-d H:i:s'))
            + $this->werte->pruneTraffic($jetzt->modify('-' . $trafficTage . ' days')->format('Y-m-d'));
    }

    public function forget(int $websiteId): void
    {
        $pfad = $this->offsetPath($websiteId);

        if ($pfad !== null && is_file($pfad)) {
            @unlink($pfad);
        }
    }

    // --- Zustand ------------------------------------------------------------

    private function offsetPath(int $websiteId): ?string
    {
        $directory = (string) App::config('monitor.run_dir', '');

        return $directory === '' ? null : rtrim($directory, '/') . '/traffic-' . $websiteId . '.json';
    }

    /** @return array<string, mixed> */
    private function readOffset(int $websiteId): array
    {
        $pfad = $this->offsetPath($websiteId);

        if ($pfad === null || !is_file($pfad)) {
            return [];
        }

        $daten = json_decode((string) @file_get_contents($pfad), true);

        return is_array($daten) ? $daten : [];
    }
}
