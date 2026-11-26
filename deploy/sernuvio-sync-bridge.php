<?php
declare(strict_types=1);

// The local panel socket exposes numbered snapshots and the two fixed status files.
$root = '/var/lib/sernuvio-sync';
$command = fgets(STDIN, 100);
if (!is_string($command)) {
    exit(1);
}

function sendFile(string $file, ?int $maxBytes = null): void
{
    $before = @lstat($file);
    if ($before === false || ($before['mode'] & 0170000) !== 0100000
        || ($maxBytes !== null && $before['size'] > $maxBytes)) {
        exit(1);
    }
    $input = @fopen($file, 'rb');
    $opened = $input === false ? false : fstat($input);
    if ($opened === false || $opened['dev'] !== $before['dev'] || $opened['ino'] !== $before['ino']
        || ($maxBytes !== null && $opened['size'] > $maxBytes)) {
        exit(1);
    }
    fwrite(STDOUT, $opened['size'] . "\n");
    exit(stream_copy_to_stream($input, STDOUT, $opened['size']) === $opened['size'] ? 0 : 1);
}

if ($command === "group\n") {
    sendFile($root . '/incoming/.cluster-status.json', 2097152);
}
if (preg_match('/^sqlite ([1-9][0-9]{0,17}-[a-f0-9]{64})\n$/D', $command, $sqlite) === 1) {
    sendFile($root . '/incoming/sqlite-' . $sqlite[1] . '.sqlite');
}
if (preg_match('/^status ([1-9][0-9]{0,5})\n$/D', $command, $status) === 1 && (int) $status[1] <= 65536) {
    $bytes = (int) $status[1];
    $payload = stream_get_contents(STDIN, $bytes);
    if ($payload === false || strlen($payload) !== $bytes || !is_array(json_decode($payload, true, 12))) {
        exit(1);
    }
    $temporary = tempnam($root . '/backsync', '.status-');
    if ($temporary === false) {
        exit(1);
    }
    try {
        if (file_put_contents($temporary, $payload) === $bytes
            && rename($temporary, $root . '/backsync/.node-status.json')) {
            fwrite(STDOUT, "ok\n");
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
    exit;
}

if (preg_match('/^(get|put) ([1-9][0-9]{0,17})(?: ([1-9][0-9]{0,17}))?\n$/D', $command, $parts) !== 1) {
    exit(1);
}
$incoming = $root . '/incoming/' . $parts[2] . '.tar.gz';
if ($parts[1] === 'get') {
    sendFile($incoming);
}
$before = @lstat($incoming);
if ($before === false || ($before['mode'] & 0170000) !== 0100000) {
    exit(1);
}

$bytes = (int) ($parts[3] ?? 0);
$directory = $root . '/backsync';
$free = disk_free_space($directory);
if ($bytes === 0 || $free === false || $bytes > $free) {
    exit(1);
}
$target = tempnam($directory, '.partial-');
if ($target === false) {
    exit(1);
}
try {
    $out = fopen($target, 'wb');
    if ($out === false) {
        throw new RuntimeException('Cannot open return snapshot');
    }
    $written = stream_copy_to_stream(STDIN, $out, $bytes);
    fclose($out);
    $hash = $written === $bytes ? hash_file('sha256', $target) : false;
    if ($hash === false || !rename($target, $directory . '/' . $parts[2] . '.tar.gz')) {
        throw new RuntimeException('Incomplete return snapshot');
    }
    $pointer = $hash . "\n";
    if (file_put_contents($target, $pointer) !== strlen($pointer)
        || !rename($target, $directory . '/' . $parts[2] . '.sha256')) {
        throw new RuntimeException('Cannot publish the return snapshot');
    }
    fwrite(STDOUT, "ok\n");
} finally {
    if (is_file($target)) {
        unlink($target);
    }
}
