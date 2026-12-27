<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\VmRepository;

/**
 * Virtuelle Maschinen und Container. Die Arbeit macht der root-Helfer sernuvio-vm mit Incus; hier wird entschieden,
 * wer was darf und ob das Kontingent reicht. Fehler als RuntimeException mit übersetzter Meldung.
 *
 * Maschinen laufen nur auf dem Server, auf dem dieses Panel läuft.
 */
final class VmManager
{
    public const HELPER = '/usr/local/sbin/sernuvio-vm';
    private const SETTINGS = '/etc/sernuvio/vm.ini';
    public const ERRORS = ['address', 'addresses_full', 'busy', 'cpu', 'disk', 'disk_full', 'edition', 'exists', 'grow', 'hostname', 'image', 'incus', 'listen', 'memory',
        'memory_full', 'must_stop', 'no_kvm', 'not_installed', 'password', 'password_failed', 'password_windows', 'pool_low', 'ports', 'port_used', 'product_key', 'rdp_from', 'request',
        'root', 'screen', 'snapshot', 'ssh_key', 'start', 'target', 'unknown', 'upload', 'windows_busy', 'windows_missing', 'windows_used', 'write'];
    /** Kunden: so viele Ports und Snapshots je Maschine */
    public const MAX_PORTS = 10;
    public const MAX_SNAPSHOTS = 5;
    public const MIN_PASSWORD = 12;

    public static function ready(): bool
    {
        return is_executable(self::HELPER) && is_file(self::SETTINGS);
    }

    // --- Einrichten --------------------------------------------------------

    /** @return array<string, mixed>|null der letzte Lauf der Einrichtung */
    public static function setupJob(): ?array
    {
        foreach ((new UpdateManager())->jobs(20) as $job) {
            if ($job['action'] === UpdateManager::ACTION_VMS) {
                return $job;
            }
        }

        return null;
    }

    public static function startSetup(int $sizeGb): void
    {
        $frei = self::freeGb();
        if ($sizeGb < 10 || $sizeGb > $frei - 5) {
            throw new RuntimeException(t('vms.setup_size_invalid', ['max' => max(0, $frei - 5)]));
        }
        $updates = new UpdateManager();
        $updates->startWorker($updates->createJob(UpdateManager::ACTION_VMS, ['size' => (string) $sizeGb]));
    }

    public static function freeGb(): int
    {
        return (int) floor((float) @disk_free_space(is_dir('/var/lib') ? '/var/lib' : '/') / 1024 ** 3);
    }

    // --- Stand -------------------------------------------------------------

    /**
     * Stand aller Maschinen. Räumt nebenbei Einträge weg, deren Maschine gelöscht ist, und merkt sich
     * die Belegung des Speichers für Alerts.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $stand = self::normalize(self::call(['action' => 'status']));
        if ($stand['responding']) {
            $repo = new VmRepository();
            foreach ($repo->all() as $vm) {
                $m = $stand['machines'][(int) $vm['id']] ?? null;
                // Eine gescheiterte Größenänderung zählt nicht
                if ($m !== null && !$m['busy'] && $m['created'] && $m['size'] !== [(int) $vm['cpu'], (int) $vm['memory_mb'], (int) $vm['disk_gb']]) {
                    $repo->resize((int) $vm['id'], ...$m['size']);
                }
                if ((int) $vm['deleting'] === 1) {
                    if ($m === null) {
                        $repo->delete((int) $vm['id']);
                    } elseif (($m['job']['state'] ?? '') === 'failed') {
                        $repo->markDeleting((int) $vm['id'], false);
                    }
                }
            }
            $datei = App::root() . '/storage/vms-pool.json';
            @file_put_contents($datei, json_encode($stand['pool']), LOCK_EX);
        }

        return $stand;
    }

    /** Füllstand des Speichers in Prozent aus der letzten Abfrage, sonst 0. */
    public static function poolPercent(): int
    {
        $pool = json_decode((string) @file_get_contents(App::root() . '/storage/vms-pool.json'), true);

        return is_array($pool) && ($pool['total'] ?? 0) > 0 ? (int) floor(100 * (int) $pool['used'] / (int) $pool['total']) : 0;
    }

    /**
     * Feste Typen für die Vorlagen, Nummer der Maschine als Schlüssel. Rein, für Tests.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function normalize(array $r): array
    {
        $maschinen = [];
        foreach ((array) ($r['machines'] ?? []) as $name => $m) {
            if (preg_match('/^sv(\d{1,9})$/D', (string) $name, $n) !== 1 || !is_array($m)) {
                continue;
            }
            $job = is_array($m['job'] ?? null) ? $m['job'] : null;
            $status = in_array($m['status'] ?? '', ['running', 'stopped', 'frozen', 'error', 'missing'], true) ? $m['status'] : 'stopped';
            $maschinen[(int) $n[1]] = [
                'status' => $status, 'created' => ($m['created'] ?? false) === true, 'ip' => (string) ($m['ip'] ?? ''), 'address' => (string) ($m['address'] ?? ''),
                'job' => $job === null ? null : ['action' => (string) ($job['action'] ?? ''), 'state' => (string) ($job['state'] ?? ''), 'error' => (string) ($job['error'] ?? '')],
                'busy' => ($job['state'] ?? '') === 'running',
                'ports' => array_values(array_map(static fn (array $p): array => ['protocol' => (string) $p['protocol'], 'listen' => (int) $p['listen'], 'target' => (int) $p['target']], (array) ($m['ports'] ?? []))),
                'snapshots' => array_values(array_map(static fn (array $s): array => ['name' => (string) $s['name'], 'created' => (int) strtotime((string) $s['created_at'])], (array) ($m['snapshots'] ?? []))),
                'rdp_from' => array_values(array_map('strval', (array) ($m['rdp_from'] ?? []))),
                'auto' => ($m['auto'] ?? false) === true, 'size' => array_map('intval', array_values((array) ($m['size'] ?? [0, 0, 0]))),
                'memory_used' => (int) ($m['memory_used'] ?? 0), 'disk_used' => (int) ($m['disk_used'] ?? 0), 'received' => (int) ($m['received'] ?? 0), 'sent' => (int) ($m['sent'] ?? 0),
            ];
        }

        return [
            'installed' => ($r['installed'] ?? false) === true, 'responding' => ($r['responding'] ?? false) === true, 'kvm' => ($r['kvm'] ?? false) === true,
            'version' => (string) ($r['version'] ?? ''), 'address' => (string) ($r['address'] ?? ''), 'extra' => array_values(array_map('strval', (array) ($r['extra'] ?? []))),
            'ports' => array_map('intval', array_values((array) ($r['ports'] ?? [0, 0]))),
            'pool' => array_map('intval', array_intersect_key((array) ($r['pool'] ?? []), ['used' => 1, 'total' => 1, 'gb' => 1])) + ['used' => 0, 'total' => 0, 'gb' => 0],
            'memory' => array_map('intval', array_intersect_key((array) ($r['memory'] ?? []), ['total' => 1, 'reserve' => 1])) + ['total' => 0, 'reserve' => 0],
            'machines' => $maschinen, 'windows' => self::normalizeWindows((array) ($r['windows'] ?? [])),
        ];
    }

    /**
     * @param array<string, mixed> $w
     * @return array{supported: bool, isos: array<string, array{language: string, eval: bool, size: int, editions: array<int, string>, default: int}>, busy: bool, step: string, error: string}
     */
    private static function normalizeWindows(array $w): array
    {
        $isos = [];
        foreach (array_keys(VmCatalog::WINDOWS) as $id) {
            $i = $w['isos'][$id] ?? null;
            $editionen = [];
            $vorgabe = 0;
            foreach (is_array($i) ? (array) ($i['editions'] ?? []) : [] as $e) {
                $editionen[(int) $e['index']] = (string) $e['name'];
                // Die erste mit Bedienoberfläche: Ohne sie zeigt Windows nur eine Eingabezeile
                $vorgabe = $vorgabe ?: (($e['core'] ?? false) === true ? 0 : (int) $e['index']);
            }
            if ($editionen !== []) {
                $isos[$id] = ['language' => (string) ($i['language'] ?? ''), 'eval' => ($i['eval'] ?? false) === true, 'size' => (int) ($i['size'] ?? 0), 'editions' => $editionen, 'default' => $vorgabe ?: array_key_first($editionen)];
            }
        }
        $job = (array) ($w['job'] ?? []);

        return ['supported' => ($w['supported'] ?? false) === true, 'isos' => $isos, 'busy' => ($job['state'] ?? '') === 'running', 'step' => (string) ($job['step'] ?? ''),
            'error' => ($job['state'] ?? '') === 'failed' ? (string) ($job['error'] ?? '') : ''];
    }

    /** Windows gibt nur ein Administrator frei: Ob seine Lizenz das Vermieten an Kunden deckt, muss er wissen. */
    public static function mayUseWindows(array $user, array $stand): bool
    {
        return Role::isAdmin((string) ($user['role'] ?? '')) && $stand['kvm'] && $stand['windows']['supported'];
    }

    public static function importWindows(string $upload): void
    {
        self::call(['action' => 'windows-import', 'upload' => $upload]);
    }

    public static function deleteWindows(string $image): void
    {
        self::call(['action' => 'windows-delete', 'image' => $image]);
        AuditLog::record('vm_windows_deleted', VmCatalog::name($image));
    }

    /**
     * Bild der Maschine, vorher die Eingaben aus dem Browser.
     *
     * @param list<mixed> $events
     * @return array{id: string, width?: int, height?: int, png?: string}
     */
    public static function screen(array $vm, array $events, string $since): array
    {
        $r = self::call(['action' => 'screen', 'id' => (int) $vm['id'], 'events' => array_slice($events, 0, 100), 'since' => $since]);

        return ['id' => (string) ($r['id'] ?? '')] + (isset($r['png']) ? ['width' => (int) $r['width'], 'height' => (int) $r['height'], 'png' => (string) $r['png']] : []);
    }

    /** Wer von außen auf den Remotedesktop darf. */
    public static function desktop(array $vm, string $from): void
    {
        self::call(['action' => 'desktop', 'id' => (int) $vm['id'], 'rdp_from' => self::sources($from)]);
        AuditLog::record('vm_desktop', (string) $vm['name'], mb_substr($from, 0, 200));
    }

    /** @return list<string> */
    private static function sources(string $text): array
    {
        return array_values(array_filter(preg_split('/[\s,;]+/', $text) ?: [], static fn (string $z): bool => $z !== ''));
    }

    /**
     * Was von Arbeitsspeicher und Platte noch zu vergeben ist.
     *
     * @param array<string, mixed> $stand
     * @return array{memory_mb: int, disk_gb: int}
     */
    public static function free(array $stand): array
    {
        $ram = $platte = 0;
        foreach ((new VmRepository())->all() as $vm) {
            $ram += (int) $vm['memory_mb'];
            $platte += (int) $vm['disk_gb'];
        }

        return ['memory_mb' => max(0, $stand['memory']['total'] - $stand['memory']['reserve'] - $ram), 'disk_gb' => max(0, (int) floor($stand['pool']['gb'] * .95) - $platte)];
    }

    // --- Rechte ------------------------------------------------------------

    /** Wer eine Maschine hat, behält sie auch ohne die Funktion; nur neue gibt es dann nicht mehr. */
    public static function allowed(array $user, array $vm): bool
    {
        return Role::isAdmin((string) ($user['role'] ?? '')) || ((int) ($vm['owner_id'] ?? 0) > 0 && (int) $vm['owner_id'] === (int) $user['id']);
    }

    public static function mayCreate(array $user): bool
    {
        return Role::isAdmin((string) ($user['role'] ?? '')) || FeatureAccess::allows($user, 'vms');
    }

    /** @return array<string, mixed>|null eine Maschine, die dieses Konto verwalten darf */
    public static function find(int $id, array $user): ?array
    {
        $vm = (new VmRepository())->find($id);

        return $vm !== null && self::allowed($user, $vm) ? $vm : null;
    }

    // --- Aktionen ----------------------------------------------------------

    /**
     * @param array<string, mixed> $input name, type, image, cpu, memory_mb, disk_gb, password, ssh_keys
     * @param ?int $ownerId nur für Administratoren; Kunden legen für sich selbst an
     */
    public static function create(array $user, array $input, ?int $ownerId = null): int
    {
        if (!self::mayCreate($user)) {
            throw new RuntimeException(t('vms.not_allowed'));
        }
        $vm = self::input($input);
        $vm += self::access($input, $vm['image'], Role::isAdmin((string) $user['role']));
        $besitzer = Role::isAdmin((string) $user['role']) ? ($ownerId > 0 ? (new UserRepository())->find($ownerId) : null) : $user;

        return self::locked(static function () use ($vm, $besitzer): int {
            $kunde = $besitzer !== null && !Role::isAdmin((string) $besitzer['role']);
            if ($kunde) {
                VmQuota::assertFits($besitzer, $vm);
            }
            $repo = new VmRepository();
            $da = array_keys(self::status()['machines']);
            $id = $repo->create($vm, $besitzer === null ? null : (int) $besitzer['id'], $da === [] ? 0 : max($da));
            try {
                self::call(self::order('create', $id, $vm));
            } catch (RuntimeException $fehler) {
                $repo->delete($id);
                throw $fehler;
            }
            AuditLog::record('vm_created', $vm['name'], VmCatalog::name($vm['image']));

            return $id;
        });
    }

    /** Neu aufsetzen: Alles in der Maschine ist weg, Adresse, Ports und Größe bleiben. Auch der Weg nach einer gescheiterten Anlage. */
    public static function rebuild(array $vm, array $input, bool $admin): void
    {
        $neu = self::input(['name' => $vm['name'], 'type' => $vm['type'], 'cpu' => $vm['cpu'], 'memory_mb' => $vm['memory_mb'], 'disk_gb' => $vm['disk_gb'], 'image' => $input['image'] ?? $vm['image']]);
        $neu += self::access($input, $neu['image'], $admin);
        self::call(self::order('rebuild', (int) $vm['id'], $neu));
        (new VmRepository())->setImage((int) $vm['id'], $neu['type'], $neu['image']);
        AuditLog::record('vm_rebuilt', (string) $vm['name'], VmCatalog::name($neu['image']));
    }

    public static function power(array $vm, string $action): void
    {
        if (!in_array($action, ['start', 'stop', 'restart', 'kill'], true)) {
            throw new RuntimeException(t('vms.error.request'));
        }
        self::call(['action' => $action, 'id' => (int) $vm['id']]);
        AuditLog::record('vm_' . $action, (string) $vm['name']);
    }

    public static function resize(array $vm, array $input): void
    {
        $neu = self::input(['name' => $vm['name'], 'type' => $vm['type'], 'image' => $vm['image']] + $input);
        if ($neu['disk_gb'] < (int) $vm['disk_gb']) {
            throw new RuntimeException(t('vms.error.disk'));
        }
        self::locked(static function () use ($vm, $neu): void {
            $besitzer = (int) ($vm['owner_id'] ?? 0) > 0 ? (new UserRepository())->find((int) $vm['owner_id']) : null;
            if ($besitzer !== null && !Role::isAdmin((string) $besitzer['role'])) {
                VmQuota::assertFits($besitzer, $neu, (int) $vm['id']);
            }
            self::call(['action' => 'resize', 'id' => (int) $vm['id'], 'cpu' => $neu['cpu'], 'memory' => $neu['memory_mb'], 'disk' => $neu['disk_gb']]);
            (new VmRepository())->resize((int) $vm['id'], $neu['cpu'], $neu['memory_mb'], $neu['disk_gb']);
        });
        AuditLog::record('vm_resized', (string) $vm['name'], $neu['cpu'] . ' CPU, ' . $neu['memory_mb'] . ' MB, ' . $neu['disk_gb'] . ' GB');
    }

    public static function snapshot(array $vm, string $action, string $name, bool $admin): void
    {
        $id = (int) $vm['id'];
        if ($action === 'snapshot') {
            $von_hand = array_filter(self::status()['machines'][$id]['snapshots'] ?? [], static fn (array $s): bool => !str_starts_with($s['name'], 'auto-'));
            if (!$admin && count($von_hand) >= self::MAX_SNAPSHOTS) {
                throw new RuntimeException(t('vms.snapshots_full', ['max' => self::MAX_SNAPSHOTS]));
            }
            $name = $name === '' ? 's-' . gmdate('Ymd-His') : $name;
        } elseif (!in_array($action, ['restore', 'snapshot-delete'], true)) {
            throw new RuntimeException(t('vms.error.request'));
        }
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,40}$/D', $name) !== 1) {
            throw new RuntimeException(t('vms.error.snapshot'));
        }
        self::call(['action' => $action, 'id' => $id, 'snapshot' => $name]);
        AuditLog::record('vm_' . str_replace('-', '_', $action), (string) $vm['name'], $name);
    }

    public static function autoSnapshots(array $vm, bool $on): void
    {
        self::call(['action' => 'auto', 'id' => (int) $vm['id'], 'enabled' => $on] + ($on ? ['days' => 7] : []));
        AuditLog::record('vm_auto_snapshots', (string) $vm['name'], $on ? 'on' : 'off');
    }

    /** @param list<array{protocol: string, listen: int, target: int}> $ports @param ?string $address null: unverändert (nur Administratoren vergeben Adressen) */
    public static function network(array $vm, array $ports, ?string $address, bool $admin): void
    {
        $id = (int) $vm['id'];
        $stand = self::status();
        $bisher = $stand['machines'][$id] ?? throw new RuntimeException(t('vms.error.unknown'));
        if (!$admin && count($ports) > self::MAX_PORTS) {
            throw new RuntimeException(t('vms.ports_full', ['max' => self::MAX_PORTS]));
        }
        self::call(['action' => 'network', 'id' => $id, 'ports' => $ports, 'address' => $admin && $address !== null ? $address : $bisher['address']]);
        AuditLog::record('vm_network', (string) $vm['name']);
    }

    /** Eine Weiterleitung dazu. Ohne gewünschten Port nimmt sie den ersten freien. */
    public static function addPort(array $vm, string $protocol, int $target, int $listen, bool $admin): void
    {
        $stand = self::status();
        $ports = $stand['machines'][(int) $vm['id']]['ports'] ?? [];
        $belegt = [];
        foreach ($stand['machines'] as $m) {
            foreach ($m['ports'] as $p) {
                $belegt[$p['listen']] = true;
            }
        }
        for ($listen = $listen > 0 ? $listen : 0, $n = $stand['ports'][0]; $listen === 0 && $n <= $stand['ports'][1]; $n++) {
            $listen = isset($belegt[$n]) ? 0 : $n;
        }
        self::network($vm, [...$ports, ['protocol' => $protocol === 'udp' ? 'udp' : 'tcp', 'listen' => $listen, 'target' => $target]], null, $admin);
    }

    public static function removePort(array $vm, string $protocol, int $listen, bool $admin): void
    {
        $ports = self::status()['machines'][(int) $vm['id']]['ports'] ?? [];
        self::network($vm, array_values(array_filter($ports, static fn (array $p): bool => $p['listen'] !== $listen || $p['protocol'] !== $protocol)), null, $admin);
    }

    public static function password(array $vm, string $password): void
    {
        self::call(['action' => 'password', 'id' => (int) $vm['id'], 'password' => self::hash($password)]);
        AuditLog::record('vm_password', (string) $vm['name']);
    }

    public static function delete(array $vm): void
    {
        $repo = new VmRepository();
        $repo->markDeleting((int) $vm['id']);
        try {
            self::call(['action' => 'delete', 'id' => (int) $vm['id']]);
        } catch (RuntimeException $fehler) {
            $repo->markDeleting((int) $vm['id'], false);
            throw $fehler;
        }
        AuditLog::record('vm_deleted', (string) $vm['name']);
    }

    /** Name und Besitzer; der neue Besitzer braucht Platz in seinem Kontingent. */
    public static function assign(array $vm, string $name, int $ownerId): void
    {
        if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/D', $name) !== 1) {
            throw new RuntimeException(t('vms.error.hostname'));
        }
        $besitzer = $ownerId > 0 ? (new UserRepository())->find($ownerId) : null;
        if ($ownerId > 0 && $besitzer === null) {
            throw new RuntimeException(t('vms.error.request'));
        }
        self::locked(static function () use ($vm, $name, $besitzer): void {
            if ($besitzer !== null && !Role::isAdmin((string) $besitzer['role']) && (int) $besitzer['id'] !== (int) ($vm['owner_id'] ?? 0)) {
                VmQuota::assertFits($besitzer, array_map('intval', array_intersect_key($vm, ['cpu' => 1, 'memory_mb' => 1, 'disk_gb' => 1])));
            }
            (new VmRepository())->rename((int) $vm['id'], $name, $besitzer === null ? null : (int) $besitzer['id']);
        });
        AuditLog::record('vm_assigned', $name, (string) ($besitzer['email'] ?? ''));
    }

    public static function growPool(int $gb): void
    {
        self::call(['action' => 'grow', 'gb' => $gb]);
        AuditLog::record('vm_pool', $gb . ' GB');
    }

    // --- Prüfen und Rufen --------------------------------------------------

    /**
     * @param array<string, mixed> $i
     * @return array{name: string, type: string, image: string, cpu: int, memory_mb: int, disk_gb: int}
     */
    public static function input(array $i): array
    {
        $vm = ['name' => strtolower(trim((string) ($i['name'] ?? ''))), 'type' => ($i['type'] ?? '') === 'container' && !VmCatalog::isWindows((string) ($i['image'] ?? '')) ? 'container' : 'vm', 'image' => (string) ($i['image'] ?? ''),
            'cpu' => (int) ($i['cpu'] ?? 0), 'memory_mb' => (int) ($i['memory_mb'] ?? 0), 'disk_gb' => (int) ($i['disk_gb'] ?? 0)];
        $fehler = match (true) {
            preg_match('/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/D', $vm['name']) !== 1 => 'hostname',
            !isset(VmCatalog::IMAGES[$vm['image']]) && !VmCatalog::isWindows($vm['image']) => 'image',
            VmCatalog::isWindows($vm['image']) && ($vm['memory_mb'] < VmCatalog::WINDOWS_MIN_MEMORY || $vm['disk_gb'] < VmCatalog::WINDOWS_MIN_DISK) => 'windows_small',
            $vm['cpu'] < 1 || $vm['cpu'] > 128 => 'cpu',
            $vm['memory_mb'] < 256 || $vm['memory_mb'] > 1048576 => 'memory',
            $vm['disk_gb'] < 5 || $vm['disk_gb'] > 65536 => 'disk',
            default => '',
        };
        if ($fehler !== '') {
            throw new RuntimeException(t('vms.error.' . $fehler));
        }

        return $vm;
    }

    /** @param array<string, mixed> $i @return array<string, mixed> Angaben für order() */
    private static function access(array $i, string $image, bool $admin): array
    {
        if (VmCatalog::isWindows($image)) {
            if (!$admin) {
                throw new RuntimeException(t('vms.error.image'));
            }

            // Windows setzt das Kennwort selbst und braucht es im Klartext; der Helfer löscht es nach der Einrichtung
            return ['password' => (string) ($i['password'] ?? ''), 'edition' => (int) ($i['edition'] ?? 0), 'product_key' => strtoupper(trim((string) ($i['product_key'] ?? '')))]
                + (isset($i['rdp_from']) ? ['rdp_from' => self::sources((string) $i['rdp_from'])] : []);
        }
        $keys = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($i['ssh_keys'] ?? '')) ?: []), static fn (string $z): bool => $z !== ''));

        return ['password' => self::hash((string) ($i['password'] ?? '')), 'ssh_keys' => $keys];
    }

    private static function hash(string $password): string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD || strlen($password) > 200) {
            throw new RuntimeException(t('vms.error.password', ['count' => self::MIN_PASSWORD]));
        }

        return (string) crypt($password, '$6$' . strtr(substr(base64_encode(random_bytes(12)), 0, 16), '+', '.') . '$');
    }

    /** @param array<string, mixed> $vm @return array<string, mixed> */
    private static function order(string $action, int $id, array $vm): array
    {
        return ['action' => $action, 'id' => $id, 'type' => $vm['type'], 'image' => $vm['image'], 'hostname' => $vm['name'], 'cpu' => $vm['cpu'],
            'memory' => $vm['memory_mb'], 'disk' => $vm['disk_gb']] + array_intersect_key($vm, ['password' => 1, 'ssh_keys' => 1, 'edition' => 1, 'product_key' => 1, 'rdp_from' => 1]);
    }

    /** Prüfen und Reservieren gehören zusammen, sonst überziehen zwei gleichzeitige Anfragen das Kontingent. */
    private static function locked(callable $arbeit): mixed
    {
        $datei = fopen(App::root() . '/storage/vms.lock', 'c');
        if ($datei === false || !flock($datei, LOCK_EX)) {
            throw new RuntimeException(t('vms.error.busy'));
        }
        try {
            return $arbeit();
        } finally {
            fclose($datei);
        }
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag): array
    {
        if (!self::ready()) {
            throw new RuntimeException(t('vms.error.not_installed'));
        }
        $r = ProcessRunner::run(['sudo', '-n', self::HELPER], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'SERNUVIO_VM' => json_encode($auftrag, JSON_THROW_ON_ERROR)],
            60, 16777216, t('vms.error.start'));
        $daten = json_decode(trim($r['output']), true);
        if (!is_array($daten)) {
            throw new RuntimeException(t('vms.no_answer') . ' ' . mb_substr(trim($r['output']), 0, 300));
        }
        if (isset($daten['error'])) {
            $key = in_array($daten['error'], self::ERRORS, true) ? $daten['error'] : 'request';
            $detail = mb_substr((string) ($daten['detail'] ?? ''), 0, 400);
            throw new RuntimeException(t('vms.error.' . $key, ['detail' => $detail, 'count' => self::MIN_PASSWORD]));
        }

        return $daten;
    }
}
