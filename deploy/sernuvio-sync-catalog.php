<?php
declare(strict_types=1);

// The receiver writes a BackupManager archive with manifest.json as its first entry.
// Read only that entry and never extract or publish the archive itself.
function readMirror(string $path, int $websiteId): ?array
{
    $stat = @lstat($path);
    if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
        return null;
    }
    $input = @fopen($path, 'rb');
    if ($input === false) {
        return null;
    }

    try {
        $opened = fstat($input);
        if ($opened === false || $opened['ino'] !== $stat['ino'] || $opened['dev'] !== $stat['dev']
            || stream_filter_append($input, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]) === false) {
            return null;
        }

        $header = @stream_get_contents($input, 512);
        if ($header === false || strlen($header) !== 512 || rtrim(substr($header, 0, 100), "\0") !== 'manifest.json'
            || !in_array($header[156], ['0', "\0"], true)) {
            return null;
        }
        $length = trim(substr($header, 124, 12), "\0 ");
        if (preg_match('/^[0-7]{1,11}$/D', $length) !== 1 || ($length = octdec($length)) < 2 || $length > 65536) {
            return null;
        }

        $json = @stream_get_contents($input, (int) $length);
        $manifest = is_string($json) && strlen($json) === $length ? json_decode($json, true, 16) : null;
        if (!is_array($manifest) || ($manifest['website_id'] ?? null) !== $websiteId
            || !is_string($manifest['domain'] ?? null) || strlen($manifest['domain']) > 253
            || preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/D', $manifest['domain']) !== 1) {
            return null;
        }

        return [
            'id' => $websiteId,
            'editable' => is_array($manifest['website'] ?? null),
            'domain' => $manifest['domain'],
            'received_at' => $opened['mtime'],
            'size' => $opened['size'],
        ];
    } finally {
        fclose($input);
    }
}

$incoming = '/var/lib/sernuvio-sync/incoming';
$catalog = '/run/sernuvio-sync-catalog/mirrors.json';
$mirrors = [];
foreach (new DirectoryIterator($incoming) as $entry) {
    if (preg_match('/^([1-9][0-9]*)\.tar\.gz$/D', $entry->getFilename(), $match) === 1) {
        $mirror = readMirror($entry->getPathname(), (int) $match[1]);
        if ($mirror !== null) {
            $mirrors[] = $mirror;
        }
    }
}
usort($mirrors, static fn (array $a, array $b): int => $a['domain'] <=> $b['domain']);
$json = json_encode($mirrors, JSON_THROW_ON_ERROR) . "\n";
if ($json === @file_get_contents($catalog)) {
    exit(0);
}

$temporary = tempnam(dirname($catalog), '.mirrors-');
if ($temporary === false) {
    throw new RuntimeException('Cannot create mirror catalog');
}
try {
    if (file_put_contents($temporary, $json) !== strlen($json)
        || !chmod($temporary, 0644) || !rename($temporary, $catalog)) {
        throw new RuntimeException('Cannot publish mirror catalog');
    }
} finally {
    if (is_file($temporary)) {
        unlink($temporary);
    }
}
