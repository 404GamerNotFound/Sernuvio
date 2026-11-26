<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\WebsiteSync;

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if ($argc !== 5 && $argc !== 6) {
    fail('php bin/cluster-hosting.php WIREGUARD-IP WORKER-HTTPS-ORIGIN PUBLIC-IP SHA256-PIN [PANEL-PORT]');
}
if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fail('Run this command as root on the primary server.');
}

App::init(dirname(__DIR__));
$issuer = ClusterLogin::settings();
$private = WebsiteSync::privateAddress($argv[1]);
$origin = ClusterLogin::origin($argv[2]);
$public = filter_var($argv[3], FILTER_VALIDATE_IP);
$pin = $argv[4];
$port = filter_var($argv[5] ?? '8443', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
if (($issuer['mode'] ?? null) !== 'issuer' || $private === null || $origin === null
    || !in_array($origin, $issuer['targets'], true) || $public === false || $port === false
    || !preg_match('~^sha256//[A-Za-z0-9+/]{43}=$~D', $pin)) {
    fail('Enter a valid private IP, a trusted worker origin, its public IP and its TLS public-key pin.');
}

$file = ClusterHosting::CONFIG;
$directory = dirname($file);
$stat = @lstat($directory);
if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || $stat['uid'] !== 0 || ($stat['mode'] & 0022) !== 0) {
    fail('Install Sernuvio first.');
}
$installed = (string) @file_get_contents($directory . '/installed');
preg_match('/^Oberflaeche: ([a-z_][a-z0-9_-]*):/m', $installed, $panel);
$account = posix_getpwnam($panel[1] ?? '');
if ($account === false) {
    fail('Could not determine the panel account.');
}

umask(0077);
$lock = fopen($directory . '/.cluster-hosting.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    fail('Could not lock the hosting configuration.');
}
$config = ['nodes' => []];
if (file_exists($file) || is_link($file)) {
    $stat = lstat($file);
    if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== 0 || ($stat['mode'] & 0027) !== 0
        || $stat['size'] > 65536) {
        fail('Unexpected permissions on the hosting configuration.');
    }
    $config = json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR);
    if (!is_array($config['nodes'] ?? null)) {
        fail('Invalid existing hosting configuration.');
    }
}
$config['nodes'][$private] = ['origin' => $origin, 'public_ip' => $public, 'pin' => $pin, 'port' => $port];
$json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
$temp = tempnam($directory, '.cluster-hosting-');
if ($temp === false) {
    fail('Could not stage hosting configuration.');
}
try {
    $success = strlen($json) <= 65536 && file_put_contents($temp, $json) === strlen($json)
        && chgrp($temp, $account['gid']) && chmod($temp, 0640) && rename($temp, $file);
} finally {
    if (is_file($temp)) {
        unlink($temp);
    }
}
if (!$success) {
    fail('Could not save the hosting node.');
}
echo 'Hosting node configured for ' . $private . PHP_EOL;
