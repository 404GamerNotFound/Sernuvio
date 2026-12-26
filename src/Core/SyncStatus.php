<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteSyncRepository;

final class SyncStatus
{
    public const FRESH_SECONDS = 180;
    private const GROUP_BYTES = 2097152;
    private const RECEIVER_CONFIG = '/etc/sernuvio/sync-receiver.conf';
    private const VALUES = [
        'cpu_percent', 'load1', 'load5', 'load15', 'cores', 'mem_used', 'mem_total', 'mem_available',
        'mem_cached', 'swap_used', 'swap_total', 'disk_used', 'disk_total', 'disk_free', 'net_rx', 'net_tx',
        'processes', 'uptime',
    ];

    /** @return array{address: string, port: int, source: string}|null */
    public static function receiver(?string $config = null): ?array
    {
        $config ??= (string) @file_get_contents(self::RECEIVER_CONFIG, false, null, 0, 4096);
        preg_match('/^ListenAddress\h+(\S+)\h*$/m', $config, $listen);
        preg_match('/^AllowUsers\h+sernuvio-sync@(\S+)\h*$/m', $config, $allowed);
        preg_match('/^Port\h+(\d+)\h*$/m', $config, $port);
        $address = WebsiteSync::privateAddress($listen[1] ?? '');
        $source = WebsiteSync::privateAddress($allowed[1] ?? '');
        $port = (int) ($port[1] ?? WebsiteSync::DEFAULT_PORT);
        if ($address === null || $source === null || $address === $source || $port < 1 || $port > 65535) {
            return null;
        }

        return ['address' => $address, 'port' => $port, 'source' => $source];
    }

    /** @return array{source: bool, target: bool, ha: ?string, name: string, address: ?string, peers: list<array>} */
    public static function overview(): array
    {
        $receiver = self::receiver();
        $servers = (new WebsiteSyncRepository())->servers();
        $cache = self::readCache();
        $peers = [];
        $localName = self::hostname();
        if ($receiver !== null) {
            $received = self::readGroup($cache['incoming'] ?? null);
            $source = $received['source'] ?? null;
            $peers[$receiver['source']] = [
                'name' => $source['name'] ?? $receiver['source'],
                'address' => $receiver['source'], 'role' => 'source', 'status' => $source,
            ];
            foreach ($received['targets'] ?? [] as $peer) {
                if ($peer['address'] === $receiver['address'] && $peer['port'] === $receiver['port']) {
                    $localName = $peer['name'];
                } else {
                    $peers[self::endpoint($peer)] = $peer + ['role' => 'target'];
                }
            }
        }
        foreach ($servers as $server) {
            $endpoint = self::endpoint($server);
            $peers[$endpoint] = [
                'name' => $server['name'], 'address' => $server['address'], 'role' => 'target',
                'status' => self::readNode($cache['outgoing'][$endpoint] ?? null),
            ];
        }

        return [
            'source' => $servers !== [],
            'target' => $receiver !== null,
            'ha' => ClusterRuntime::enabled() ? (ClusterRuntime::canRunPanel() ? 'active' : 'standby') : null,
            'name' => $localName,
            'address' => $receiver['address'] ?? null,
            'peers' => array_values($peers),
        ];
    }

    /** Run as the panel user, outside the HTTP request. */
    public static function exchange(): bool
    {
        $receiver = self::receiver();
        $servers = WebsiteSync::identity() === null ? [] : (new WebsiteSyncRepository())->peers();
        if ($receiver === null && $servers === []) {
            return true;
        }
        $monitor = new MonitorManager();
        $directory = $monitor->runDir();
        $lock = fopen($directory . '/sync-status.lock', 'c');
        if ($lock === false) {
            return false;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return true;
            }
            $cache = self::readCache();
            $local = self::measure($monitor);
            $ok = true;
            if ($receiver !== null && is_writable(WebsiteSync::BRIDGE)) {
                $ok = WebsiteSync::publishNodeStatus(json_encode($local, JSON_THROW_ON_ERROR));
                $incoming = self::readGroup(json_decode(WebsiteSync::readGroupStatus() ?? '', true, 16));
                if ($incoming !== null) {
                    $cache['incoming'] = $incoming;
                }
            }
            if ($servers !== []) {
                $work = $directory . '/.sync-status-' . bin2hex(random_bytes(8));
                if (!mkdir($work, 0700)) {
                    return false;
                }
                try {
                    $outgoing = [];
                    $targets = [];
                    foreach ($servers as $server) {
                        $endpoint = self::endpoint($server);
                        $file = $work . '/node.json';
                        if (is_file($file)) {
                            unlink($file);
                        }
                        $status = WebsiteSync::fetchNodeStatus($server, $work) ? self::readNode(self::readJson($file, 65536)) : null;
                        $status ??= self::readNode($cache['outgoing'][$endpoint] ?? null);
                        $outgoing[$endpoint] = $status;
                        $targets[] = [
                            'name' => $server['name'], 'address' => $server['address'], 'port' => (int) $server['port'],
                            'status' => $status,
                        ];
                    }
                    $cache['outgoing'] = $outgoing;
                    $group = json_encode(['version' => 1, 'source' => $local, 'targets' => $targets], JSON_THROW_ON_ERROR);
                    if (strlen($group) <= self::GROUP_BYTES && file_put_contents($work . '/cluster.json', $group) === strlen($group)) {
                        foreach ($servers as $server) {
                            $sent = WebsiteSync::sendGroupStatus($server, $work);
                            $ok = $sent && $ok;
                        }
                    } else {
                        $ok = false;
                    }
                } finally {
                    foreach (['node.json', 'cluster.json'] as $file) {
                        if (is_file($work . '/' . $file)) {
                            unlink($work . '/' . $file);
                        }
                    }
                    rmdir($work);
                }
            }
            self::writeCache($directory, $cache);

            return $ok;
        } finally {
            fclose($lock);
        }
    }

    /** Dieser Server, jetzt gemessen, in der Form des Austauschs. */
    public static function reading(): array
    {
        return self::measure(new MonitorManager());
    }

    /** Eine fremde Messung prüfen; null, wenn sie nicht stimmt. */
    public static function node(mixed $data): ?array
    {
        return self::readNode($data);
    }

    private static function measure(MonitorManager $monitor): array
    {
        $metrics = MonitorManager::isEnabled() ? $monitor->current() : [];

        return [
            'name' => self::hostname(), 'version' => Version::NUMBER, 'taken_at' => time(), 'values' => self::values($metrics),
            'services' => $metrics === [] ? [] : $monitor->services(),
        ];
    }

    /** Normalisiert die Momentaufnahme für den Austausch und den Serververgleich. */
    public static function values(array $metrics): array
    {
        $memory = $metrics['memory'] ?? [];
        $disk = $metrics['disk'] ?? [];
        $load = $metrics['load'] ?? [];

        return array_intersect_key($metrics + $load, array_flip(self::VALUES)) + [
            'mem_used' => $memory['used'] ?? null, 'mem_total' => $memory['total'] ?? null,
            'mem_cached' => $memory['cached'] ?? null, 'mem_available' => $memory['available'] ?? null,
            'swap_used' => $memory['swap_used'] ?? null, 'swap_total' => $memory['swap_total'] ?? null,
            'disk_used' => $disk['used'] ?? null, 'disk_total' => $disk['total'] ?? null,
            'disk_free' => $disk['free'] ?? null,
        ];
    }

    private static function readGroup(mixed $data): ?array
    {
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || !is_array($data['targets'] ?? null)
            || ($source = self::readNode($data['source'] ?? null)) === null) {
            return null;
        }
        $targets = [];
        foreach ($data['targets'] as $peer) {
            if (!is_array($peer)) {
                continue;
            }
            $address = WebsiteSync::privateAddress(is_string($peer['address'] ?? null) ? $peer['address'] : '');
            $port = $peer['port'] ?? null;
            $name = self::name($peer['name'] ?? null);
            if ($address !== null && is_int($port) && $port > 0 && $port <= 65535 && $name !== null) {
                $targets[] = ['name' => $name, 'address' => $address, 'port' => $port,
                    'status' => self::readNode($peer['status'] ?? null)];
            }
        }

        return ['version' => 1, 'source' => $source, 'targets' => $targets];
    }

    private static function readNode(mixed $data): ?array
    {
        if (!is_array($data) || ($name = self::name($data['name'] ?? null)) === null
            || !is_int($data['taken_at'] ?? null) || $data['taken_at'] < 1 || $data['taken_at'] > time() + 120
            || !is_array($data['values'] ?? null) || !is_array($data['services'] ?? null)) {
            return null;
        }
        $values = [];
        foreach (self::VALUES as $key) {
            $metric = $data['values'][$key] ?? null;
            $values[$key] = (is_int($metric) || is_float($metric)) && is_finite((float) $metric)
                && $metric >= 0 && $metric < PHP_INT_MAX ? $metric : null;
        }
        $services = [];
        foreach (array_slice($data['services'], 0, 32) as $service) {
            if (is_array($service) && ($label = self::name($service['name'] ?? null)) !== null
                && is_bool($service['running'] ?? null)) {
                $services[] = ['name' => $label, 'running' => $service['running']];
            }
        }

        $version = $data['version'] ?? null;

        return ['name' => $name, 'taken_at' => $data['taken_at'], 'values' => $values, 'services' => $services,
            // Leer: der Server ist noch auf einer Fassung vor 0.18.1, die das nicht mitschickt
            'version' => is_string($version) && preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/D', $version) === 1 ? $version : ''];
    }

    private static function name(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[^\p{Cc}]{1,120}$/uD', $value) === 1 ? $value : null;
    }

    private static function hostname(): string
    {
        return self::name(gethostname()) ?? 'Sernuvio';
    }

    private static function endpoint(array $server): string
    {
        return $server['address'] . '#' . (int) $server['port'];
    }

    private static function readCache(): array
    {
        $directory = rtrim((string) App::config('monitor.run_dir', ''), '/');

        return $directory === '' ? [] : self::readJson($directory . '/sync-peers.json', self::GROUP_BYTES * 2);
    }

    private static function readJson(string $file, int $limit): array
    {
        $raw = @file_get_contents($file, false, null, 0, $limit + 1);
        if (!is_string($raw) || strlen($raw) > $limit) {
            return [];
        }
        $decoded = json_decode($raw, true, 16);

        return is_array($decoded) ? $decoded : [];
    }

    private static function writeCache(string $directory, array $cache): void
    {
        $temporary = tempnam($directory, '.sync-peers-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot create the Sync status cache');
        }
        try {
            $json = json_encode($cache, JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $directory . '/sync-peers.json')) {
                throw new RuntimeException('Cannot save the Sync status cache');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
