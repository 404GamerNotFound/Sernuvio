<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class WebsiteSync
{
    public const INTERVAL_MINUTES = 15;
    public const DEFAULT_PORT = 2222;
    public const KEY_PATH = '/etc/sernuvio/sync.key';
    public const BRIDGE = '/run/sernuvio-sync-bridge.sock';

    public static function start(string $worker, int $id): void
    {
        if (!in_array($worker, ['website-sync', 'website-mirror', 'website-sqlite'], true) || $id < 1 || !function_exists('popen')) {
            return;
        }

        $command = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/' . $worker . '.php');
        $process = @popen($command . ' ' . $id . ' > /dev/null 2>&1 &', 'r');
        if (is_resource($process)) {
            pclose($process);
        }
    }

    /** @return list<array{id?: int, domain: string, received_at: int, size: int}> */
    public static function received(): array
    {
        $json = @file_get_contents('/run/sernuvio-sync-catalog/mirrors.json', false, null, 0, 8 * 1024 * 1024);
        $mirrors = $json === false ? null : json_decode($json, true, 8);
        if (!is_array($mirrors) || !array_is_list($mirrors)) {
            return [];
        }

        return array_values(array_filter($mirrors, static fn (mixed $entry): bool => is_array($entry)
            && is_string($entry['domain'] ?? null) && Hosting::isValidHostname($entry['domain'])
            && is_int($entry['received_at'] ?? null) && $entry['received_at'] > 0
            && is_int($entry['size'] ?? null) && $entry['size'] > 0));
    }

    public static function privateAddress(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        $bytes = inet_pton($address);
        $first = ord($bytes[0]);
        $second = ord($bytes[1]);
        $private = strlen($bytes) === 4
            ? ($first === 10 || ($first === 172 && $second >= 16 && $second <= 31) || ($first === 192 && $second === 168))
            : (($first & 0xfe) === 0xfc);

        return $private ? inet_ntop($bytes) : null;
    }

    public static function publicKey(string $value): ?string
    {
        if (preg_match('/^ssh-ed25519\h+([A-Za-z0-9+\/]{68})(?:\h+[^\r\n]*)?$/D', trim($value), $match) !== 1) {
            return null;
        }
        $blob = base64_decode($match[1], true);
        if ($blob === false || strlen($blob) !== 51 || !str_starts_with($blob, "\0\0\0\x0bssh-ed25519\0\0\0\x20")) {
            return null;
        }

        return 'ssh-ed25519 ' . $match[1];
    }

    public static function identity(): ?string
    {
        if (!is_readable(self::KEY_PATH) || !is_readable(self::KEY_PATH . '.pub')) {
            return null;
        }

        return self::publicKey((string) @file_get_contents(self::KEY_PATH . '.pub', false, null, 0, 512));
    }

    public static function probe(array $server): bool
    {
        $path = '/incoming/.check-' . bin2hex(random_bytes(8));

        try {
            return self::transfer($server, "mkdir $path\nrmdir $path\n", 12);
        } catch (RuntimeException) {
            return false;
        }
    }

    public static function upload(array $server, string $archive, int $websiteId): bool
    {
        $filename = basename($archive);
        if (!BackupManager::isValidFilename($filename) || $websiteId < 1) {
            return false;
        }
        $temporary = '/incoming/.' . $websiteId . '.part';
        $final = '/incoming/' . $websiteId . '.tar.gz';

        return self::transfer($server, "put -f $filename $temporary\nrename $temporary $final\n", 900, dirname($archive));
    }

    public static function uploadSqlite(array $server, string $database, int $websiteId, string $domain): bool
    {
        $key = self::sqliteKey($websiteId, $domain);
        if (basename($database) !== 'snapshot.sqlite') {
            return false;
        }
        $temporary = '/incoming/.sqlite-' . bin2hex(random_bytes(8)) . '.part';
        $final = '/incoming/sqlite-' . $key . '.sqlite';

        return self::transfer($server, "put -f snapshot.sqlite $temporary\nrename $temporary $final\n", 900, dirname($database));
    }

    private static function sqliteKey(int $websiteId, string $domain): string
    {
        if ($websiteId < 1 || !Hosting::isValidHostname($domain)) {
            throw new RuntimeException('Invalid SQLite website identity');
        }

        return $websiteId . '-' . hash('sha256', $domain);
    }

    public static function fetchReturn(array $server, string $directory, int $websiteId, string $previous): ?string
    {
        if ($websiteId < 1 || !self::transfer($server, "get /backsync/$websiteId.sha256 revision\n", 15, $directory)) {
            return null;
        }
        $revision = trim((string) file_get_contents($directory . '/revision', false, null, 0, 100));
        if ($revision === $previous || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1) {
            return null;
        }
        $archive = $directory . '/snapshot.tar.gz';
        if (!self::transfer($server, "get /backsync/$websiteId.tar.gz snapshot.tar.gz\n", 900, $directory)
            || hash_file('sha256', $archive) !== $revision) {
            throw new RuntimeException('The return snapshot changed during the transfer');
        }

        return $revision;
    }

    public static function fetchNodeStatus(array $server, string $directory): bool
    {
        return self::transfer($server, "get /backsync/.node-status.json node.json\n", 6, $directory);
    }

    public static function sendGroupStatus(array $server, string $directory): bool
    {
        $batch = "put cluster.json /incoming/.cluster-status.part\n"
            . "rename /incoming/.cluster-status.part /incoming/.cluster-status.json\n";

        return self::transfer($server, $batch, 8, $directory);
    }

    public static function publishNodeStatus(string $json): bool
    {
        $socket = self::openBridge(3);
        try {
            $frame = 'status ' . strlen($json) . "\n" . $json;

            return fwrite($socket, $frame) === strlen($frame) && fgets($socket, 8) === "ok\n";
        } finally {
            fclose($socket);
        }
    }

    public static function readGroupStatus(): ?string
    {
        $socket = self::openBridge(3);
        try {
            if (fwrite($socket, "group\n") !== 6) {
                return null;
            }
            $size = filter_var(trim((string) fgets($socket, 24)), FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1, 'max_range' => 2097152]]);
            $data = $size === false ? false : stream_get_contents($socket, $size);

            return is_string($data) && strlen($data) === $size ? $data : null;
        } finally {
            fclose($socket);
        }
    }

    public static function readIncoming(int $id, string $destination): bool
    {
        return self::receive("get $id\n", $destination);
    }

    public static function readSqlite(int $id, string $domain, string $destination): bool
    {
        return self::receive('sqlite ' . self::sqliteKey($id, $domain) . "\n", $destination);
    }

    private static function receive(string $request, string $destination): bool
    {
        $socket = self::openBridge();
        $output = fopen($destination, 'xb');
        try {
            if ($output === false || fwrite($socket, $request) !== strlen($request)) {
                return false;
            }
            $bytes = filter_var(trim((string) fgets($socket, 24)), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            return $bytes !== false && stream_copy_to_stream($socket, $output, $bytes) === $bytes;
        } finally {
            fclose($socket);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    public static function publishReturn(int $id, string $archive): bool
    {
        $size = filesize($archive);
        $input = fopen($archive, 'rb');
        if ($size === false || $input === false) {
            return false;
        }
        try {
            $socket = self::openBridge();
            try {
                $header = "put $id $size\n";
                return fwrite($socket, $header) === strlen($header)
                    && stream_copy_to_stream($input, $socket, $size) === $size
                    && fgets($socket, 8) === "ok\n";
            } finally {
                fclose($socket);
            }
        } finally {
            fclose($input);
        }
    }

    private static function openBridge(int $timeout = 900)
    {
        $socket = @stream_socket_client('unix://' . self::BRIDGE, $code, $error, min(5, $timeout));
        if ($socket === false) {
            throw new RuntimeException('Mirror receiver unavailable');
        }
        stream_set_timeout($socket, $timeout);

        return $socket;
    }

    private static function transfer(array $server, string $batch, int $seconds, ?string $directory = null): bool
    {
        $address = self::privateAddress((string) $server['address']);
        $hostKey = self::publicKey((string) $server['host_key']);
        $port = (int) $server['port'];
        if ($address === null || $hostKey === null || $port < 1 || $port > 65535 || self::identity() === null
            || !function_exists('proc_open') || !is_executable('/usr/bin/sftp') || !is_executable('/usr/bin/timeout')) {
            return false;
        }

        $knownHosts = tempnam((new BackupManager())->runDir(), 'sync-host-');
        if ($knownHosts === false) {
            return false;
        }

        try {
            $entry = $port === 22 ? $address : "[$address]:$port";
            if (file_put_contents($knownHosts, "$entry $hostKey\n") === false) {
                return false;
            }

            $destination = str_contains($address, ':') ? "[$address]" : $address;
            $args = ['/usr/bin/timeout', '--kill-after=3', (string) $seconds, '/usr/bin/sftp',
                '-q', '-b', '-', '-F', '/dev/null', '-S', '/usr/bin/ssh', '-P', (string) $port, '-i', self::KEY_PATH,
                '-oBatchMode=yes', '-oIdentitiesOnly=yes', '-oIdentityAgent=none', '-oConnectTimeout=7',
                '-oStrictHostKeyChecking=yes', '-oGlobalKnownHostsFile=/dev/null',
                '-oUserKnownHostsFile="' . addcslashes($knownHosts, "\\\"") . '"', 'sernuvio-sync@' . $destination];
            $process = @proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w']], $pipes, $directory);
            if (!is_resource($process)) {
                return false;
            }

            $written = @fwrite($pipes[0], $batch);
            fclose($pipes[0]);
            $status = proc_close($process);

            return $written === strlen($batch) && $status === 0;
        } finally {
            @unlink($knownHosts);
        }
    }

    /** @return array{path: string, release_base: ?string} */
    public static function sourcePaths(string $root): array
    {
        $root = rtrim($root, '/');
        $path = realpath($root);
        $panel = realpath(App::root());
        if ($path === false || $panel === false || !is_dir($path)
            || $path === $panel || $path === '/' || str_starts_with($path, $panel . '/')
            || str_starts_with($panel, $path . '/')) {
            throw new RuntimeException('Invalid document root for synchronization');
        }

        $parent = realpath(dirname($root));
        if (is_link($root) && ($parent === false || $parent === '/' || !str_starts_with($path, $parent . '/'))) {
            throw new RuntimeException('Document root link leaves its hosting directory');
        }

        foreach ([(string) App::config('hosting.vhost_root', ''), '/var/www'] as $base) {
            $resolved = $base === '' ? false : realpath($base);
            if ($resolved !== false && $resolved !== '/' && str_starts_with($path, $resolved . '/')) {
                $releaseBase = $parent !== false && str_starts_with($parent, $resolved . '/')
                    && basename($root) === 'current' && str_starts_with($path, $parent . '/releases/')
                    && !str_starts_with($panel, $parent . '/') ? $parent : null;

                return ['path' => $path, 'release_base' => $releaseBase];
            }
        }

        throw new RuntimeException('Document root is outside the hosting directories');
    }
}
