<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\UserRepository;

/** Operative Client-API für die Spieleserver des konfigurierten Kontos. */
final class GameOperations
{
    public const TEXT_LIMIT = 524288;
    public const UPLOAD_LIMIT = 8388608;

    private ?PterodactylClient $client = null;
    private array $servers = [];

    public function __construct(private readonly GameServerRepository $repository = new GameServerRepository())
    {
    }

    public function checkAccount(string $url, string $key, int $owner): void
    {
        if ($url === '' || preg_match('/^ptlc_[a-zA-Z0-9]{20,100}$/D', $key) !== 1) {
            throw new RuntimeException(t('games.error_client_key'));
        }
        $account = (new PterodactylClient($url, $key))->get('/api/client/account')['attributes'] ?? [];
        if ((int) ($account['id'] ?? 0) !== $owner) {
            throw new RuntimeException(t('games.error_client_owner'));
        }
    }

    /** @return list<array<string,mixed>> */
    public function inventory(): array
    {
        return array_values(array_filter(
            $this->client()->items('/api/client', ['type' => 'owner']),
            static fn (array $server): bool => !empty($server['server_owner']) && self::validIdentifier($server['identifier'] ?? ''),
        ));
    }

    /** Die lokalen Zuordnungen sind maßgeblich. An Kunden gehen nur Anzeigedaten. */
    public function customerInventory(int $owner): array
    {
        $inventory = [];
        foreach ($this->repository->forOwner($owner) as $record) {
            $uuid = (string) $record['ptero_uuid'];
            try {
                $server = $this->server((string) $record['identifier']);
            } catch (RuntimeException $failure) {
                if ($failure->getCode() !== 404) {
                    throw $failure;
                }
                $inventory[] = $record + ['internal_id' => $record['ptero_server_id']];
                continue;
            }
            if ($server['uuid'] !== $uuid || (int) $server['internal_id'] !== (int) $record['ptero_server_id']) {
                $inventory[] = $record + ['internal_id' => $record['ptero_server_id']];
                continue;
            }
            $address = null;
            foreach ($server['relationships']['allocations']['data'] ?? [] as $entry) {
                $allocation = $entry['attributes'];
                if (!empty($allocation['is_default'])) {
                    $address = (($allocation['ip_alias'] ?? '') ?: $allocation['ip']) . ':' . $allocation['port'];
                    break;
                }
            }
            $inventory[] = ['name' => $server['name'], 'internal_id' => $server['internal_id'], 'address' => $address] + $record;
        }

        return $inventory;
    }

    public function server(string $id): array
    {
        if (!self::validIdentifier($id)) {
            throw new RuntimeException(t('games.error_not_found'), 404);
        }
        if (!isset($this->servers[$id])) {
            $server = $this->client()->get('/api/client/servers/' . $id)['attributes'] ?? [];
            if (empty($server['server_owner'])) {
                throw new RuntimeException(t('games.error_not_found'), 404);
            }
            $this->servers[$id] = $server;
        }

        return $this->servers[$id];
    }

    public function resources(string $id): array
    {
        $data = $this->client()->get($this->path($id, '/resources'))['attributes'] ?? [];
        $usage = $data['resources'] ?? [];

        return [
            'state' => (string) ($data['current_state'] ?? 'unknown'),
            'memory' => (int) ($usage['memory_bytes'] ?? 0),
            'disk' => (int) ($usage['disk_bytes'] ?? 0),
            'cpu' => (float) ($usage['cpu_absolute'] ?? 0),
        ];
    }

    public function power(string $id, string $signal): void
    {
        if (!in_array($signal, ['start', 'stop', 'restart', 'kill'], true)) {
            throw new RuntimeException(t('games.error_action'));
        }
        $this->client()->post($this->path($id, '/power'), ['signal' => $signal]);
    }

    public function command(string $id, string $command): void
    {
        $this->client()->post($this->path($id, '/command'), ['command' => self::commandText($command)]);
    }

    public function socket(string $id): array
    {
        $path = $this->path($id, '/websocket');
        $server = $this->server($id);
        $data = $this->client()->get($path)['data'] ?? [];
        $socket = (string) ($data['socket'] ?? '');
        $uri = $this->nodeUrl($socket, $server, 'wss', '/api/servers/' . $server['uuid'] . '/ws');
        $token = (string) ($data['token'] ?? '');
        if ($token === '' || isset($uri['query'])) {
            throw new RuntimeException(t('games.error_unexpected'));
        }

        return ['socket' => $socket, 'token' => $token, 'origin' => 'wss://' . $uri['host'] . (isset($uri['port']) ? ':' . $uri['port'] : '')];
    }

    /** @return list<array<string,mixed>> */
    public function files(string $id, string $directory): array
    {
        $files = $this->client()->items($this->path($id, '/files/list'), ['directory' => self::filePath($directory)]);
        usort($files, static fn (array $a, array $b): int => ((bool) $a['is_file'] <=> (bool) $b['is_file'])
            ?: strnatcasecmp((string) $a['name'], (string) $b['name']));

        return $files;
    }

    public function readFile(string $id, string $file): string
    {
        $text = $this->client()->text($this->path($id, '/files/contents'), ['file' => self::filePath($file, false)]);
        if (!mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
            throw new RuntimeException(t('games.error_file_text'));
        }

        return $text;
    }

    public function writeFile(string $id, string $file, string $contents, int $limit = self::TEXT_LIMIT): void
    {
        if (strlen($contents) > $limit) {
            throw new RuntimeException(t('games.error_response_size'));
        }
        $this->client()->write($this->path($id, '/files/write'), ['file' => self::filePath($file, false)], $contents);
    }

    public function changeFile(string $id, string $action, string $directory, string $name, string $newName): void
    {
        $directory = self::filePath($directory);
        $name = self::fileName($name);
        [$method, $endpoint, $body] = match ($action) {
            'mkdir' => ['POST', '/create-folder', ['name' => $name]],
            'rename' => ['PUT', '/rename', ['files' => [['from' => $name, 'to' => self::fileName($newName)]]]],
            'remove' => ['POST', '/delete', ['files' => [$name]]],
            'unpack' => ['POST', '/decompress', ['file' => $name]],
            default => throw new RuntimeException(t('games.error_action')),
        };
        $this->client()->change($method, $this->path($id, '/files' . $endpoint), ['root' => $directory] + $body);
    }

    public function fileDownload(string $id, string $file): string
    {
        $file = self::filePath($file, false);
        $url = (string) ($this->client()->get($this->path($id, '/files/download'), ['file' => rawurlencode($file)])['attributes']['url'] ?? '');
        $this->nodeUrl($url, $this->server($id), 'https', '/download/file');

        return $url;
    }

    public function backups(string $id): array
    {
        return $this->client()->items($this->path($id, '/backups'));
    }

    public function backupAction(string $id, string $action, string $backup, string $name): void
    {
        $path = $this->path($id, '/backups');
        if ($action === 'create') {
            $this->client()->post($path, ['name' => self::name($name)]);
            return;
        }
        $path .= '/' . self::backupId($backup);
        match ($action) {
            'restore' => $this->client()->post($path . '/restore', ['truncate' => false]),
            'lock' => $this->client()->post($path . '/lock', []),
            'delete' => $this->client()->change('DELETE', $path),
            default => throw new RuntimeException(t('games.error_action')),
        };
    }

    public function backupDownload(string $id, string $backup): string
    {
        $url = (string) ($this->client()->get($this->path($id, '/backups/' . self::backupId($backup) . '/download'))['attributes']['url'] ?? '');
        $this->nodeUrl($url, $this->server($id), 'https', '/download/backup');

        return $url;
    }

    public function startup(string $id): array
    {
        return $this->client()->get($this->path($id, '/startup'));
    }

    public function allocations(string $id): array
    {
        return $this->client()->items($this->path($id, '/network/allocations'));
    }

    public function networkAction(string $id, string $action, int $allocation, string $notes): void
    {
        $path = $this->path($id, '/network/allocations');
        if ($action === 'add') {
            $this->client()->post($path, []);
            return;
        }
        if ($allocation < 1 || mb_strlen($notes) > 191) {
            throw new RuntimeException(t('games.error_action'));
        }
        $path .= '/' . $allocation;
        match ($action) {
            'primary' => $this->client()->post($path . '/primary', []),
            'notes' => $this->client()->post($path, ['notes' => $notes]),
            'remove' => $this->client()->change('DELETE', $path),
            default => throw new RuntimeException(t('games.error_action')),
        };
    }

    public function schedules(string $id): array
    {
        return $this->client()->items($this->path($id, '/schedules'), ['include' => 'tasks']);
    }

    public function createSchedule(string $id, string $name, string $cron, string $action, string $command, bool $onlyWhenOnline): void
    {
        $fields = preg_split('/\s+/', trim($cron)) ?: [];
        if (count($fields) !== 5 || !CronExpression::isValid($cron)) {
            throw new RuntimeException(t('games.error_schedule'));
        }
        $settings = ['name' => self::name($name), 'is_active' => false, 'only_when_online' => $onlyWhenOnline]
            + array_combine(['minute', 'hour', 'day_of_month', 'month', 'day_of_week'], $fields);
        [$type, $payload] = match ($action) {
            'command' => ['command', self::commandText($command)],
            'restart' => ['power', 'restart'],
            'backup' => ['backup', ''],
            default => throw new RuntimeException(t('games.error_action')),
        };
        $path = $this->path($id, '/schedules');
        $response = $this->client()->post($path, $settings);
        $schedule = (int) ($response['attributes']['id'] ?? 0);
        if ($schedule < 1) {
            throw new RuntimeException(t('games.error_unexpected'));
        }
        $path .= '/' . $schedule;
        try {
            $this->client()->post($path . '/tasks', ['action' => $type, 'payload' => $payload, 'time_offset' => 0]);
        } catch (RuntimeException $failure) {
            try {
                $this->client()->change('DELETE', $path);
            } catch (RuntimeException) {
                throw new RuntimeException(t('games.error_schedule_inactive'), previous: $failure);
            }
            throw $failure;
        }
        $settings['is_active'] = true;
        $this->client()->post($path, $settings);
    }

    public function scheduleAction(string $id, int $schedule, string $action): void
    {
        if ($schedule < 1) {
            throw new RuntimeException(t('games.error_action'));
        }
        $path = $this->path($id, '/schedules/' . $schedule);
        if ($action === 'delete') {
            $this->client()->change('DELETE', $path);
        } elseif ($action === 'execute') {
            $this->client()->post($path . '/execute', []);
        } elseif ($action === 'pause' || $action === 'resume') {
            $scheduleData = $this->client()->get($path)['attributes'] ?? [];
            if ((int) ($scheduleData['id'] ?? 0) !== $schedule || !is_array($scheduleData['cron'] ?? null)) {
                throw new RuntimeException(t('games.error_unexpected'));
            }
            $this->client()->post($path, [
                'name' => $scheduleData['name'], 'is_active' => $action === 'resume', 'only_when_online' => $scheduleData['only_when_online'],
            ] + $scheduleData['cron']);
        } else {
            throw new RuntimeException(t('games.error_action'));
        }
    }

    public function setVariable(string $id, string $key, string $value): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,191}$/D', $key) !== 1 || strlen($value) > 16384) {
            throw new RuntimeException(t('games.error_action'));
        }
        $this->client()->change('PUT', $this->path($id, '/startup/variable'), ['key' => $key, 'value' => $value]);
    }

    public function rename(string $id, string $name): void
    {
        $this->client()->post($this->path($id, '/settings/rename'), ['name' => self::name($name)]);
    }

    public function reinstall(string $id): void
    {
        $this->client()->post($this->path($id, '/settings/reinstall'), []);
    }

    public function updateLimits(string $id, int $memory, int $disk, int $cpu, int $backups, int $allocations): void
    {
        if ($memory < 0 || $disk < 0 || $cpu < 0 || $cpu > 10000 || $backups < 0 || $backups > 100 || $allocations < 0 || $allocations > 100) {
            throw new RuntimeException(t('games.error_build_limits'));
        }
        GameServerManager::withProvisionLock(fn () => $this->applyLimits($id, $memory, $disk, $cpu, $backups, $allocations));
    }

    private function applyLimits(string $id, int $memory, int $disk, int $cpu, int $backups, int $allocations): void
    {
        $server = $this->server($id);
        $path = $this->applicationPath($server);
        $admin = (new GameServerManager($this->repository))->client();
        $remote = $admin->get($path)['attributes'] ?? [];
        $allocation = (int) ($remote['allocation'] ?? 0);
        if (($remote['uuid'] ?? null) !== $server['uuid'] || $allocation < 1) {
            throw new RuntimeException(t('games.error_unexpected'));
        }
        $limits = $remote['limits'];
        $features = $remote['feature_limits'];
        $record = $this->repository->ownedByUuid($server['uuid']);
        if ($record !== null) {
            $owner = (new UserRepository())->find((int) $record['owner_id']);
            if ($owner === null || $memory < 256 || $disk < 512 || $cpu < 1) {
                throw new RuntimeException(t('games.customer_limits'));
            }
            if ($memory > (int) $record['memory_mb'] || $disk > (int) $record['disk_mb'] || $cpu > (int) $record['cpu_percent']) {
                GameQuota::assertFits($owner, ['memory_mb' => $memory, 'disk_mb' => $disk, 'cpu_percent' => $cpu], (int) $record['id']);
            }
        }
        if ($memory > $limits['memory'] || $disk > $limits['disk']) {
            $node = $admin->get('/api/application/nodes/' . (int) $remote['node'])['attributes'] ?? [];
            foreach (['memory' => $memory, 'disk' => $disk] as $resource => $requested) {
                $capacity = GameServerManager::availableCapacity($node, $resource);
                if ($capacity !== null && $requested > $capacity + (int) $limits[$resource]) {
                    throw new RuntimeException(t('games.error_node_capacity'));
                }
            }
        }
        $payload = [
            'allocation' => $allocation,
            'limits' => ['memory' => $memory, 'disk' => $disk, 'cpu' => $cpu, 'swap' => $limits['swap'], 'io' => $limits['io'], 'threads' => $limits['threads']],
            'feature_limits' => ['backups' => $backups, 'databases' => $features['databases'], 'allocations' => $allocations],
        ];
        if ($record !== null) {
            // Bei Verbindungsabbruch darf eine möglicherweise erhöhte Zuteilung
            // kein zweites Mal vergeben werden.
            $this->repository->setResourceUsage((int) $record['id'], max($memory, (int) $record['memory_mb']),
                max($disk, (int) $record['disk_mb']), max($cpu, (int) $record['cpu_percent']));
        }
        $admin->change('PATCH', $path . '/build', $payload);
        if ($record !== null) {
            $this->repository->setResourceUsage((int) $record['id'], $memory, $disk, $cpu);
        }
    }

    public function delete(string $id, string $confirmation): void
    {
        $server = $this->server($id);
        if (!hash_equals($server['name'], $confirmation)) {
            throw new RuntimeException(t('games.error_confirm_name'));
        }
        $admin = (new GameServerManager($this->repository))->client();
        $path = $this->applicationPath($server);
        $applicationServer = $admin->get($path)['attributes'] ?? [];
        if (($applicationServer['uuid'] ?? null) !== $server['uuid']) {
            throw new RuntimeException(t('games.error_not_found'));
        }
        $admin->change('DELETE', $path);
        $this->repository->removeServer((int) $server['internal_id'], (string) ($applicationServer['identifier'] ?? $id));
    }

    public static function validIdentifier(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $id) === 1;
    }

    public static function filePath(string $path, bool $allowRoot = true): string
    {
        if ($path === '' || $path === '/') {
            if ($allowRoot) {
                return '/';
            }
            throw new RuntimeException(t('games.error_file_path'));
        }
        if (strlen($path) > 1024) {
            throw new RuntimeException(t('games.error_file_path'));
        }
        foreach (explode('/', ltrim($path, '/')) as $segment) {
            self::fileName($segment);
        }

        return '/' . ltrim($path, '/');
    }

    public static function fileName(string $name): string
    {
        if ($name === '' || $name === '.' || $name === '..' || strlen($name) > 255 || !mb_check_encoding($name, 'UTF-8')
            || str_contains($name, '/') || str_contains($name, '\\') || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new RuntimeException(t('games.error_file_path'));
        }

        return $name;
    }

    private function client(): PterodactylClient
    {
        if ($this->client !== null) {
            return $this->client;
        }
        $settings = $this->repository->settings();
        if (empty($settings['enabled']) || empty($settings['client_api_key']) || empty($settings['base_url'])) {
            throw new RuntimeException(t('games.ops_not_configured'), 503);
        }

        return $this->client = new PterodactylClient($settings['base_url'], Crypto::decrypt($settings['client_api_key']));
    }

    private function path(string $id, string $suffix): string
    {
        $this->server($id);

        return '/api/client/servers/' . $id . $suffix;
    }

    private function applicationPath(array $server): string
    {
        $id = (int) ($server['internal_id'] ?? 0);
        if ($id < 1) {
            throw new RuntimeException(t('games.error_unexpected'));
        }

        return '/api/application/servers/' . $id;
    }

    private function nodeUrl(string $url, array $server, string $scheme, string $path): array
    {
        $parts = parse_url($url);
        $host = $parts['host'] ?? '';
        if (($parts['scheme'] ?? '') !== $scheme || preg_match('/^[a-z0-9.-]+$/iD', $host) !== 1
            || strcasecmp($host, (string) ($server['sftp_details']['ip'] ?? '')) !== 0
            || ($parts['path'] ?? '') !== $path || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new RuntimeException(t('games.error_node_url'));
        }

        return $parts;
    }

    private static function backupId(string $id): string
    {
        if (preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $id) !== 1) {
            throw new RuntimeException(t('games.error_action'));
        }

        return $id;
    }

    private static function name(string $name): string
    {
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\x00-\x1f\x7f]/', $name) === 1) {
            throw new RuntimeException(t('games.error_name'));
        }

        return $name;
    }

    private static function commandText(string $command): string
    {
        if ($command === '' || strlen($command) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $command) === 1) {
            throw new RuntimeException(t('games.error_command'));
        }

        return $command;
    }
}
