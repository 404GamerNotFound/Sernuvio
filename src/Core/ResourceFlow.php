<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\DockerAppRepository;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\SteamRepository;
use Sernuvio\Repositories\UsageRepository;
use Sernuvio\Repositories\VmRepository;
use Throwable;

/**
 * Wohin gehen Speicherplatz, Arbeitsspeicher und Prozessor dieses Servers? Für das Flussbild der Übersicht (Sankey).
 *
 * Gemessen wird nur im Planer, angezeigt werden gespeicherte Stände:
 *   flow-load.json  Arbeitsspeicher und Prozessor je Dienst aus den cgroups, alle fünf Minuten, ohne Sonderrechte
 *   flow-disk.json  belegte Ordner, die das Panel nicht lesen darf, einmal je Stunde über sernuvio-usage
 * Dateien, Datenbanken und Sicherungen je Webseite kommen aus website_usage.
 *
 * Was sich keinem Bereich zuordnen lässt, steht als „System und Übriges“ da, statt zu verschwinden.
 */
final class ResourceFlow
{
    public const HELPER = '/usr/local/sbin/sernuvio-usage';
    /** Feste Reihenfolge, feste Farbe: Ein Bereich sieht in jeder Ansicht gleich aus. */
    public const GROUPS = ['websites', 'databases', 'mail', 'backups', 'games', 'vms', 'containers', 'panel', 'system'];
    private const CGROUP = '/sys/fs/cgroup';
    /** Ältere Stände zeigen wir nicht mehr als „jetzt“. */
    private const LOAD_MAX_AGE = 1800;

    // --- Messen (nur Planer) -----------------------------------------------------------------------------------

    /** Arbeitsspeicher und Prozessorzeit je Dienst. Prozessor braucht zwei Messungen. */
    public static function measureLoad(string $root = self::CGROUP, ?int $now = null): void
    {
        $now ??= time();
        $units = self::units($root);
        if ($units === []) {
            return;
        }
        $old = self::read('flow-load.json');
        $all = self::counter($root . '/cpu.stat', 'usage_usec');
        $span = $now - (int) ($old['at'] ?? 0);
        $usable = $span >= 60 && $span <= self::LOAD_MAX_AGE && $all >= (int) ($old['cpu_all'] ?? PHP_INT_MAX);
        $cpu = null;
        if ($usable) {
            $cpu = [];
            foreach ($units as $name => $unit) {
                // Neu gestartete Dienste zählen wieder von null
                $before = (int) ($old['counters'][$name] ?? 0);
                $cpu[$name] = ($unit['cpu'] >= $before ? $unit['cpu'] - $before : $unit['cpu']) / 1e6 / $span;
            }
        }
        self::write('flow-load.json', [
            'at' => $now, 'cpu_all' => $all, 'counters' => array_map(static fn (array $u): int => $u['cpu'], $units),
            'memory' => array_map(static fn (array $u): int => $u['memory'], $units),
            // Ausgelastete Kerne, nicht Prozent
            'cpu' => $cpu, 'cpu_used' => $usable ? ($all - (int) $old['cpu_all']) / 1e6 / $span : null,
        ]);
    }

    /** Ordner, die nur root lesen darf. Dauert bei großen Postfächern Minuten, deshalb nie in einer Anfrage. */
    public static function measureDisk(): void
    {
        if (!is_executable(self::HELPER)) {
            return;
        }
        $r = ProcessRunner::run(['sudo', '-n', self::HELPER], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 1800, 4194304);
        $areas = json_decode(trim($r['output']), true);
        if (is_array($areas)) {
            self::write('flow-disk.json', ['at' => time(), 'areas' => $areas]);
        }
    }

    /** Einmal je Stunde im Hintergrund, damit der Takt des Planers nicht wartet; nach dem Einrichten sofort. */
    public static function startDisk(int $minute): void
    {
        if (!is_executable(self::HELPER) || $minute !== 40 && self::read('flow-disk.json') !== []) {
            return;
        }
        $handle = @popen(escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/monitor.php') . ' --flow > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Dienste und Container der cgroup-Hierarchie (Version 2).
     *
     * @return array<string, array{memory: int, cpu: int}>
     */
    public static function units(string $root): array
    {
        $found = [];
        $walk = static function (string $dir, int $depth) use (&$walk, &$found): void {
            foreach (@scandir($dir) ?: [] as $name) {
                $path = $dir . '/' . $name;
                if ($name[0] === '.' || !is_dir($path) || is_link($path)) {
                    continue;
                }
                if (preg_match('/\.(?:service|scope)$|^lxc\.|^sernuvio-svs_[0-9a-f]{20}\.slice$/D', $name) === 1) {
                    $stat = (string) @file_get_contents($path . '/memory.stat');
                    $memory = 0;
                    // Ohne den Dateicache: Den gibt der Kernel her, sobald jemand Speicher braucht
                    foreach (['anon', 'shmem', 'kernel_stack', 'pagetables', 'slab_unreclaimable', 'sock'] as $field) {
                        $memory += preg_match('/^' . $field . ' (\d+)$/m', $stat, $m) === 1 ? (int) $m[1] : 0;
                    }
                    $unit = $found[$name] ?? ['memory' => 0, 'cpu' => 0];
                    $found[$name] = ['memory' => $unit['memory'] + $memory, 'cpu' => $unit['cpu'] + self::counter($path . '/cpu.stat', 'usage_usec')];
                } elseif ($depth < 5) {
                    $walk($path, $depth + 1);
                }
            }
        };
        $walk($root, 0);

        return $found;
    }

    private static function counter(string $file, string $field): int
    {
        return preg_match('/^' . $field . ' (\d+)$/m', (string) @file_get_contents($file), $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * Zu welchem Bereich gehört ein Dienst? Rein, getestet.
     *
     * @param bool $wings Container dieses Servers gehören Spieleservern (Pterodactyl)
     * @return array{0: string, 1: string} Bereich und Kennung für name()
     */
    public static function classify(string $unit, bool $wings = false): array
    {
        $name = preg_replace('/\.(?:service|scope|slice)$/D', '', $unit);

        return match (true) {
            preg_match('/^sernuvio-(?:[a-z]+-)?(svs_[0-9a-f]{20})/', $name, $m) === 1 => ['websites', 'account:' . $m[1]],
            preg_match('/^php.*fpm/', $name) === 1 => ['websites', 'php'],
            str_starts_with($name, 'mariadb'), str_starts_with($name, 'mysql') => ['databases', 'MySQL / MariaDB'],
            str_starts_with($name, 'postgresql') => ['databases', 'PostgreSQL'],
            str_starts_with($name, 'redis'), str_starts_with($name, 'valkey') => ['databases', 'Redis'],
            str_starts_with($name, 'postfix') => ['mail', 'Postfix'],
            str_starts_with($name, 'dovecot') => ['mail', 'Dovecot'],
            str_starts_with($name, 'rspamd') => ['mail', 'Rspamd'],
            preg_match('/^(?:opendkim|sernuvio-dav|sernuvio-mail|clamav)/', $name) === 1 => ['mail', 'other'],
            preg_match('/^sernuvio-steam-(\d+)$/D', $name, $m) === 1 => ['games', 'steam:' . $m[1]],
            in_array($name, ['wings', 'pteroq'], true) => ['games', 'Pterodactyl'],
            preg_match('/^lxc\.payload\.(?:.*_)?sv(\d+)$/D', $name, $m) === 1 => ['vms', 'vm:' . $m[1]],
            preg_match('/^(?:lxc|incus|qemu|machine-)/', $name) === 1 => ['vms', 'Incus'],
            preg_match('/^(?:docker|cri-containerd|libpod)-/', $name) === 1 => $wings ? ['games', 'containers'] : ['containers', 'containers'],
            in_array($name, ['docker', 'containerd'], true) => ['containers', 'Docker'],
            preg_match('/^(?:nginx|apache2|httpd|haproxy)/', $name, $m) === 1 => ['panel', $m[0]],
            preg_match('/^(?:pdns|proftpd|cron|crond|sernuvio|fail2ban)/', $name, $m) === 1 => ['panel', $m[0] === 'crond' ? 'cron' : $m[0]],
            default => ['system', ''],
        };
    }

    // --- Anzeigen ----------------------------------------------------------------------------------------------

    /**
     * Alle Ansichten für Administratoren. Was nie gemessen wurde, fehlt.
     *
     * @param array<string, int|float|null> $server aktuelle Werte dieses Servers: mem_used, disk_used
     * @return array<string, array{groups: list<array<string, mixed>>, total: float, at: int, unit: string}>
     */
    public static function views(array $server): array
    {
        $names = self::names();
        $views = [];
        $sites = (new UsageRepository())->all();
        if (($server['disk_used'] ?? null) !== null) {
            $disk = self::read('flow-disk.json');
            $dev = (int) (@stat((new MonitorManager())->diskPath())['dev'] ?? 0);
            $values = self::disk($sites, is_array($disk['areas'] ?? null) ? $disk['areas'] : [], $dev);
            $views['disk'] = ['unit' => 'bytes', 'at' => (int) ($disk['at'] ?? 0)] + self::build($values, (float) $server['disk_used'], $names);
        }
        $load = self::read('flow-load.json');
        if ((int) ($load['at'] ?? 0) >= time() - self::LOAD_MAX_AGE) {
            $docker = (new DockerAppRepository())->all() === [];
            foreach (['memory' => $server['mem_used'] ?? null, 'cpu' => $load['cpu_used'] ?? null] as $view => $total) {
                if ($total !== null && is_array($load[$view] ?? null)) {
                    $views[$view] = ['unit' => $view === 'cpu' ? 'cores' : 'bytes', 'at' => (int) $load['at']]
                        + self::build(self::load($load[$view], $docker), (float) $total, $names);
                }
            }
        }

        return array_filter($views, static fn (array $v): bool => $v['total'] > 0 && count($v['groups']) > 1);
    }

    /**
     * Ansicht eines Kunden: nur seine eigenen Webseiten, gegen nichts weiter gerechnet.
     *
     * @param list<array<string, mixed>> $websites
     * @return array<string, array<string, mixed>>
     */
    public static function own(array $websites): array
    {
        $ids = array_flip(array_map(static fn (array $w): int => (int) $w['id'], $websites));
        $sites = $ids === [] ? [] : array_values(array_filter((new UsageRepository())->all(), static fn (array $s): bool => isset($ids[(int) $s['id']])));
        $view = self::build(self::disk($sites, [], 0), 0, self::names($sites));

        return $view['total'] > 0 ? ['disk' => ['unit' => 'bytes', 'at' => 0] + $view] : [];
    }

    /**
     * Belegte Bytes je Bereich. Rein, getestet.
     *
     * @param list<array<string, mixed>> $sites Zeilen aus UsageRepository::all()
     * @param array<string, array{dev?: int, bytes?: int, items?: array<string, int>}> $areas Antwort von sernuvio-usage
     * @param int $dev Dateisystem der Webseiten; Ordner auf anderen Platten zählen hier nicht mit
     * @return array<string, array<string, float>> Bereich => Kennung => Bytes
     */
    public static function disk(array $sites, array $areas, int $dev): array
    {
        $out = [];
        foreach ($sites as $site) {
            if (($site['hosting_server_id'] ?? null) !== null) {
                continue;
            }
            foreach (['websites' => 'disk_bytes', 'databases' => 'db_bytes', 'backups' => 'backup_bytes'] as $group => $column) {
                $out[$group]['site:' . $site['id']] = (float) ($site[$column] ?? 0);
            }
        }
        $sum = static fn (string $group): float => (float) array_sum($out[$group] ?? []);
        $known = $sum('databases');
        $database = 0.0;
        foreach ($areas as $area => $data) {
            if (!is_array($data) || $dev !== 0 && (int) ($data['dev'] ?? 0) !== $dev) {
                continue;
            }
            $bytes = max(0.0, (float) ($data['bytes'] ?? 0));
            match ($area) {
                'mail' => $out['mail']['mailboxes'] = $bytes,
                'mysql', 'postgresql' => $database += $bytes,
                'vms' => $out['vms']['Incus'] = $bytes,
                'docker', 'containerd' => $out['containers']['Docker'] = ($out['containers']['Docker'] ?? 0) + $bytes,
                'steam', 'pterodactyl' => $out['games'] = ($out['games'] ?? []) + self::prefixed($area === 'steam' ? 'steam:' : 'game:', $data['items'] ?? []),
                default => null,
            };
        }
        // Der Ordner des Datenbankservers enthält die Datenbanken der Webseiten schon
        if ($database > $known) {
            $out['databases']['other'] = $database - $known;
        }

        return $out;
    }

    /** @param mixed $items @return array<string, float> */
    private static function prefixed(string $prefix, mixed $items): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $name => $bytes) {
            $out[$prefix . $name] = max(0.0, (float) $bytes);
        }

        return $out;
    }

    /**
     * @param array<string, int|float> $units Dienst => Wert
     * @return array<string, array<string, float>>
     */
    public static function load(array $units, bool $noDockerApps): array
    {
        $wings = $noDockerApps && isset($units['wings.service']);
        $out = [];
        foreach ($units as $unit => $value) {
            [$group, $key] = self::classify((string) $unit, $wings);
            $out[$group][$key] = ($out[$group][$key] ?? 0.0) + max(0.0, (float) $value);
        }

        return $out;
    }

    /**
     * Bereiche mit ihren größten Verbrauchern, der Rest gebündelt. Rein, getestet.
     *
     * @param array<string, array<string, float>> $values
     * @param float $used Gesamtverbrauch laut Server; was nicht zugeordnet ist, wird „System“. 0: kein Abgleich
     * @param array<string, array{0: string, 1: string}> $names Kennung => [Name, Adresse]
     * @return array{groups: list<array{key: string, value: float, items: list<array{name: string, url: string, value: float}>}>, total: float}
     */
    public static function build(array $values, float $used, array $names, int $top = 4): array
    {
        $all = max($used, (float) array_sum(array_map(array_sum(...), $values)));
        $groups = [];
        $system = 0.0;
        foreach (self::GROUPS as $group) {
            $items = array_filter($values[$group] ?? [], static fn (float $v): bool => $v > 0);
            $sum = (float) array_sum($items);
            if ($group === 'system') {
                $system = $sum;
                continue;
            }
            if ($sum <= 0) {
                continue;
            }
            arsort($items);
            $list = [];
            $rest = ['count' => 0, 'value' => 0.0];
            // Kleine Bereiche bekommen weniger Zeilen, sonst wird das Bild hoch statt aussagekräftig
            $room = $sum < $all * 0.08 ? min(2, $top) : $top;
            foreach ($items as $key => $value) {
                // „Sonstiges“ gehört ans Ende, auch wenn es groß ist
                if ($key !== 'other' && count($list) < $room && $value >= $sum * 0.04) {
                    [$name, $url] = $names[$key] ?? [self::label((string) $key), ''];
                    $list[] = ['name' => $name, 'url' => $url, 'value' => $value];
                } else {
                    $rest['count'] += $key === 'other' ? 0 : 1;
                    $rest['value'] += $value;
                }
            }
            if ($rest['value'] > 0) {
                $list[] = ['name' => $rest['count'] > 0 ? t('flow.more', ['count' => $rest['count']]) : t('flow.other'), 'url' => '', 'value' => $rest['value']];
            }
            // Ein einziger Eintrag ohne eigene Seite wiederholte nur den Bereich
            $groups[] = ['key' => $group, 'value' => $sum, 'items' => count($list) === 1 && $list[0]['url'] === '' ? [] : $list];
        }
        usort($groups, static fn (array $a, array $b): int => $b['value'] <=> $a['value']);
        $known = (float) array_sum(array_column($groups, 'value'));
        $system = $used > 0 ? max(0.0, $used - $known) : $system;
        if ($system > 0) {
            $groups[] = ['key' => 'system', 'value' => $system, 'items' => []];
        }

        return ['groups' => $groups, 'total' => $known + $system];
    }

    private static function label(string $key): string
    {
        return match (true) {
            in_array($key, ['php', 'mailboxes', 'containers'], true) => t('flow.item_' . $key),
            str_starts_with($key, 'account:'), str_starts_with($key, 'site:') => t('flow.item_removed'),
            preg_match('/^(steam|game|vm):(.+)$/D', $key, $m) === 1 => t('flow.item_' . $m[1], ['id' => mb_substr($m[2], 0, 8)]),
            default => ['nginx' => 'nginx', 'apache2' => 'Apache', 'httpd' => 'Apache', 'haproxy' => 'HAProxy', 'pdns' => 'PowerDNS', 'proftpd' => 'ProFTPD', 'fail2ban' => 'Fail2ban',
                'sernuvio' => 'Sernuvio', 'cron' => t('nav.cron')][$key] ?? $key,
        };
    }

    /**
     * @param ?list<array<string, mixed>> $sites nur diese Webseiten (Kunde), sonst alles
     * @return array<string, array{0: string, 1: string}>
     */
    private static function names(?array $sites = null): array
    {
        $names = [];
        foreach ($sites ?? (new UsageRepository())->all() as $site) {
            $names['site:' . $site['id']] = $names['account:' . SiteIsolation::account($site)] = [(string) $site['name'], '/websites/' . (int) $site['id']];
        }
        if ($sites !== null) {
            return $names;
        }
        // Namen sind Beiwerk: Fehlt eine Tabelle, steht die Nummer da
        foreach ([
            static fn (): array => array_map(static fn (array $s): array => ['steam:' . $s['id'], (string) $s['name'], '/steam/' . (int) $s['id']], (new SteamRepository())->all()),
            static fn (): array => array_map(static fn (array $s): array => ['vm:' . $s['id'], (string) $s['name'], '/vms/' . (int) $s['id']], (new VmRepository())->all()),
            static fn (): array => array_map(static fn (array $s): array => ['game:' . ($s['ptero_uuid'] ?? ''), (string) $s['name'], '/games'], (new GameServerRepository())->all()),
        ] as $source) {
            try {
                foreach ($source() as [$key, $name, $url]) {
                    $names[$key] = [$name, $url];
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $names;
    }

    /** @return array<string, mixed> */
    private static function read(string $file): array
    {
        try {
            $data = json_decode((string) @file_get_contents((new MonitorManager())->runDir() . '/' . $file), true);
        } catch (Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    private static function write(string $file, array $data): void
    {
        $path = (new MonitorManager())->runDir() . '/' . $file;
        if (@file_put_contents($path . '.new', json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)) !== false) {
            @rename($path . '.new', $path);
        }
    }
}
