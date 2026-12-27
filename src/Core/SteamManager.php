<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\SteamRepository;

/**
 * Spieleserver mit SteamCMD, unabhängig von Pterodactyl. Laden, Starten und Dateien erledigt der root-Helfer
 * sernuvio-steam; hier liegen die Einstellungen. Nur für Administratoren (Routen) und nur auf dem Server mit
 * dem Panel. Fehler als RuntimeException mit übersetzter Meldung.
 */
final class SteamManager
{
    public const HELPER = '/usr/local/sbin/sernuvio-steam';
    private const SETTINGS = '/etc/sernuvio/steam.ini';
    public const ERRORS = ['app', 'beta', 'busy', 'command', 'cpu', 'disk', 'disk_full', 'default_port', 'exists', 'file_binary', 'file_size', 'memory', 'not_installed', 'not_ready', 'not_running',
        'path', 'port', 'port_used', 'request', 'root', 'start', 'unknown', 'write'];
    /** Fehler eines Downloads, die eine eigene Erklärung haben */
    public const JOB_ERRORS = ['login', 'platform', 'disk_full', 'no_file', 'interrupted'];
    public const MAX_FILE = 1048576;
    /** Stunde der automatischen Updates */
    public const AUTO_HOUR = 5;

    public static function ready(): bool
    {
        return is_executable(self::HELPER) && is_file(self::SETTINGS);
    }

    /** Zustand der letzten Abfrage, für Alerts; der Planer frischt ihn jede Minute auf. @return array<int, string> Nummer => Zustand */
    public static function lastStates(): array
    {
        $daten = self::ready() ? json_decode((string) @file_get_contents(App::root() . '/storage/steam-state.json'), true) : null;

        return is_array($daten) ? array_map(strval(...), $daten) : [];
    }

    /** Planer: Zustand merken und zur Stunde AUTO_HOUR laufende Server aktualisieren. */
    public static function tick(\DateTimeImmutable $jetzt): void
    {
        $repo = new SteamRepository();
        $server = self::ready() ? $repo->all() : [];
        if ($server === []) {
            return;
        }
        $stand = self::status()['servers'];
        @file_put_contents(App::root() . '/storage/steam-state.json', json_encode(array_map(static fn (array $m): string => $m['status'], $stand)), LOCK_EX);
        if ((int) $jetzt->format('G') !== self::AUTO_HOUR) {
            return;
        }
        foreach ($server as $s) {
            $m = $stand[(int) $s['id']] ?? null;
            // Wer angehalten ist, bleibt aus; und nach einem Versuch erst am nächsten Tag wieder
            if ($m === null || !self::updateDue($m, $jetzt->getTimestamp()) || (self::find((int) $s['id'])['values']['auto_update'] ?? false) !== true) {
                continue;
            }
            try {
                self::call(['action' => 'update', 'id' => (int) $s['id']]);
            } catch (RuntimeException $fehler) {
                error_log('Steam-Server ' . $s['id'] . ': ' . $fehler->getMessage());
            }
        }
    }

    /** Rein, für Tests. @param array<string, mixed> $m aus normalize() */
    public static function updateDue(array $m, int $jetzt): bool
    {
        return $m['installed'] && !$m['busy'] && $m['status'] === 'running' && max($m['updated'], $m['job']['at'] ?? 0) < $jetzt - 20 * 3600;
    }

    /** SteamCMD gibt es nur für x86-64. Leer: Der Server ist geeignet. */
    public static function unsupported(): string
    {
        $os = @parse_ini_string((string) @file_get_contents('/etc/os-release'), false, INI_SCANNER_RAW) ?: [];

        return match (true) {
            PHP_OS_FAMILY !== 'Linux' || array_intersect(['debian', 'ubuntu'], [(string) ($os['ID'] ?? ''), ...explode(' ', (string) ($os['ID_LIKE'] ?? ''))]) === [] => 'os',
            php_uname('m') !== 'x86_64' => 'arch',
            default => '',
        };
    }

    /** @return array<string, mixed>|null der letzte Lauf der Einrichtung */
    public static function setupJob(): ?array
    {
        foreach ((new UpdateManager())->jobs(20) as $job) {
            if ($job['action'] === UpdateManager::ACTION_STEAM) {
                return $job;
            }
        }

        return null;
    }

    public static function startSetup(): void
    {
        $updates = new UpdateManager();
        $updates->startWorker($updates->createJob(UpdateManager::ACTION_STEAM, ['setup' => '1']));
        AuditLog::record('steam_setup');
    }

    // --- Stand -------------------------------------------------------------

    /** Stand aller Server; räumt nebenbei Einträge weg, deren Server gelöscht ist. @return array<string, mixed> */
    public static function status(): array
    {
        $stand = self::normalize(self::call(['action' => 'status']));
        $repo = new SteamRepository();
        foreach ($repo->all() as $s) {
            $m = $stand['servers'][(int) $s['id']] ?? null;
            if ((int) $s['deleting'] !== 1) {
                continue;
            }
            if ($m === null) {
                $repo->delete((int) $s['id']);
            } elseif (($m['job']['state'] ?? '') === 'failed') {
                $repo->markDeleting((int) $s['id'], false);
            }
        }

        return $stand;
    }

    /**
     * Feste Typen für die Vorlagen, Nummer des Servers als Schlüssel. Rein, für Tests.
     *
     * @param array<string, mixed> $r
     * @return array{address: string, memory: int, free: int, servers: array<int, array<string, mixed>>}
     */
    public static function normalize(array $r): array
    {
        $server = [];
        foreach ((array) ($r['servers'] ?? []) as $id => $m) {
            if ((int) $id < 1 || !is_array($m)) {
                continue;
            }
            $job = is_array($m['job'] ?? null) ? $m['job'] : null;
            $port = (int) ($m['port'] ?? 0);
            $server[(int) $id] = [
                'status' => match ($m['status'] ?? '') { 'active' => 'running', 'activating', 'reloading' => 'starting', 'deactivating' => 'stopping', 'failed' => 'failed', default => 'stopped' },
                'installed' => ($m['installed'] ?? false) === true, 'busy' => ($job['state'] ?? '') === 'running', 'port' => $port,
                'ports' => array_values(array_map(static fn (array $p): string => ($port + (int) ($p['offset'] ?? 0)) . '/' . (($p['protocol'] ?? '') === 'tcp' ? 'tcp' : 'udp'), (array) ($m['ports'] ?? []))),
                'job' => $job === null ? null : ['action' => (string) ($job['action'] ?? ''), 'state' => (string) ($job['state'] ?? ''), 'error' => (string) ($job['error'] ?? ''), 'percent' => max(0, min(100, (int) ($job['percent'] ?? 0))), 'at' => (int) ($job['at'] ?? 0)],
                'memory_used' => (int) ($m['memory_used'] ?? 0), 'size' => (int) ($m['size'] ?? 0), 'restarts' => (int) ($m['restarts'] ?? 0), 'since' => (int) ($m['since'] ?? 0), 'updated' => (int) ($m['updated'] ?? 0),
            ];
        }

        return ['address' => (string) ($r['address'] ?? ''), 'memory' => (int) ($r['memory'] ?? 0), 'free' => (int) ($r['free'] ?? 0), 'servers' => $server];
    }

    public static function jobError(string $error): string
    {
        return in_array($error, self::JOB_ERRORS, true) ? t('steam.job_error_' . $error) : mb_substr($error, 0, 600);
    }

    /** @return array<string, mixed>|null Eintrag mit entschlüsselten Einstellungen in `values` */
    public static function find(int $id): ?array
    {
        $s = (new SteamRepository())->find($id);

        return $s === null ? null : $s + ['values' => (array) json_decode(Crypto::decrypt((string) $s['settings']), true)];
    }

    // --- Aktionen ----------------------------------------------------------

    /** @param array<string, mixed> $i name, memory_mb, cpu, port und die Felder des Spiels */
    public static function create(string $game, array $i): int
    {
        [$name, $speicher, $cpu, $port] = self::common($i);
        $werte = SteamCatalog::settings($game, $i);
        $da = array_keys(self::status()['servers']);
        $repo = new SteamRepository();
        $id = $repo->create($name, $game, $speicher, $cpu, self::seal($werte), $da === [] ? 0 : max($da));
        try {
            self::call(['action' => 'create', 'id' => $id, 'port' => $port, 'memory' => $speicher, 'cpu' => $cpu, 'disk' => SteamCatalog::GAMES[$game]['disk']] + SteamCatalog::definition($game, $name, $werte));
        } catch (RuntimeException $fehler) {
            $repo->delete($id);
            throw $fehler;
        }
        AuditLog::record('steam_created', $name, SteamCatalog::name($game, (int) ($werte['app'] ?? 0)));

        return $id;
    }

    /** Gilt nach dem nächsten Start. @param array<string, mixed> $s aus find() @param array<string, mixed> $i wie bei create() */
    public static function save(array $s, array $i): void
    {
        [$name, $speicher, $cpu, $port] = self::common($i);
        // Ein anderes Spiel wäre ein anderer Server
        $werte = SteamCatalog::settings((string) $s['game'], ['app' => $s['values']['app'] ?? 0] + $i);
        $def = SteamCatalog::definition((string) $s['game'], $name, $werte);
        self::call(['action' => 'configure', 'id' => (int) $s['id'], 'port' => $port, 'memory' => $speicher, 'cpu' => $cpu] + $def);
        (new SteamRepository())->update((int) $s['id'], $name, $speicher, $cpu, self::seal($werte));
        AuditLog::record('steam_saved', $name);
    }

    public static function power(array $s, string $action): void
    {
        if (!in_array($action, ['start', 'stop', 'restart', 'update'], true)) {
            throw new RuntimeException(t('steam.error.request'));
        }
        self::call(['action' => $action, 'id' => (int) $s['id']]);
        AuditLog::record('steam_' . $action, (string) $s['name']);
    }

    /** Eine Zeile an das Spiel. Ob es darauf hört, hängt vom Spiel ab. */
    public static function send(array $s, string $line): void
    {
        self::call(['action' => 'send', 'id' => (int) $s['id'], 'line' => mb_substr(trim($line), 0, 200)]);
        AuditLog::record('steam_command', (string) $s['name']);
    }

    public static function delete(array $s): void
    {
        $repo = new SteamRepository();
        $repo->markDeleting((int) $s['id']);
        try {
            self::call(['action' => 'delete', 'id' => (int) $s['id']]);
        } catch (RuntimeException $fehler) {
            $repo->markDeleting((int) $s['id'], false);
            throw $fehler;
        }
        AuditLog::record('steam_deleted', (string) $s['name']);
    }

    public static function log(int $id): string
    {
        return mb_scrub((string) (self::call(['action' => 'log', 'id' => $id, 'lines' => 200])['log'] ?? ''));
    }

    /** @return array{entries?: list<array{name: string, dir: bool, size: int, time: int}>, content?: string} Ordner oder Textdatei */
    public static function read(int $id, string $path): array
    {
        $r = self::call(['action' => 'files', 'id' => $id, 'path' => $path]);
        if (isset($r['content'])) {
            $text = (string) base64_decode((string) $r['content'], true);
            // Andere Zeichensätze gingen beim Speichern kaputt
            return mb_check_encoding($text, 'UTF-8') ? ['content' => $text] : throw new RuntimeException(t('steam.error.file_binary'));
        }

        return ['entries' => array_values(array_map(static fn (array $e): array => ['name' => (string) $e['name'], 'dir' => (bool) $e['dir'], 'size' => (int) $e['size'], 'time' => (int) $e['time']], (array) ($r['entries'] ?? [])))];
    }

    public static function write(array $s, string $path, string $content): void
    {
        self::call(['action' => 'files', 'id' => (int) $s['id'], 'path' => $path, 'content' => base64_encode($content)]);
        AuditLog::record('steam_file', (string) $s['name'], mb_substr($path, 0, 200));
    }

    // --- Prüfen und Rufen --------------------------------------------------

    /** @return array{0: string, 1: int, 2: int, 3: int} */
    private static function common(array $i): array
    {
        $name = trim((string) ($i['name'] ?? ''));
        $fehler = match (true) {
            preg_match('/^[^\x00-\x1f\x7f"?\\\\]{1,60}$/Du', $name) !== 1 => 'name',
            (int) ($i['memory_mb'] ?? 0) < 256 || (int) $i['memory_mb'] > 1048576 => 'memory',
            (int) ($i['cpu'] ?? 0) < 0 || (int) ($i['cpu'] ?? 0) > 128 => 'cpu',
            (int) ($i['port'] ?? 0) !== 0 && ((int) $i['port'] < 1024 || (int) $i['port'] > 65535) => 'port',
            default => '',
        };
        if ($fehler !== '') {
            throw new RuntimeException(t('steam.error.' . $fehler));
        }

        return [$name, (int) $i['memory_mb'], (int) ($i['cpu'] ?? 0), (int) ($i['port'] ?? 0)];
    }

    private static function seal(array $werte): string
    {
        return Crypto::encrypt(json_encode($werte, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag): array
    {
        if (!self::ready()) {
            throw new RuntimeException(t('steam.error.not_installed'));
        }
        $r = ProcessRunner::run(['sudo', '-n', self::HELPER], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 60, 4194304, t('steam.error.start', ['detail' => '']), json_encode($auftrag, JSON_THROW_ON_ERROR));
        $daten = json_decode(trim($r['output']), true);
        if (!is_array($daten)) {
            throw new RuntimeException(t('steam.no_answer') . ' ' . mb_substr(trim($r['output']), 0, 300));
        }
        if (isset($daten['error'])) {
            $key = in_array($daten['error'], self::ERRORS, true) ? $daten['error'] : 'request';
            throw new RuntimeException(t('steam.error.' . $key, ['detail' => mb_substr((string) ($daten['detail'] ?? ''), 0, 400)]));
        }

        return $daten;
    }
}
