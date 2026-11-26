<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;

function fail(string $message): never
{
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
}

if (posix_geteuid() !== 0) {
    fail('Run as root on the Sernuvio server.');
}

App::init(dirname(__DIR__));
$command = $argv[1] ?? '';
$arguments = array_slice($argv, 2);
$file = ClusterLogin::CONFIG_PATH;
$directory = dirname($file);
$metadata = @stat($directory);
if ($metadata === false || $metadata['uid'] !== 0 || ($metadata['mode'] & 0022) !== 0 || is_link($directory)) {
    fail('Run the Sernuvio installer first.');
}
$installed = (string) @file_get_contents($directory . '/installed');
if (preg_match('/^Oberflaeche: ([a-z_][a-z0-9_-]*):/m', $installed, $panel) !== 1) {
    preg_match('/^Webserver: .*Benutzer: ([a-z_][a-z0-9_-]*)$/m', $installed, $panel);
}
$account = posix_getpwnam($panel[1] ?? '');
if ($account === false) {
    fail('The panel system account could not be determined.');
}

umask(0077);
$lock = fopen($directory . '/.cluster-login.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    fail('Could not lock the login configuration.');
}
$config = ClusterLogin::settings();
$exists = file_exists($file) || is_link($file);
if ($command === 'init' && count($arguments) >= 1 && !$exists) {
    $config = [
        'mode' => 'issuer', 'origin' => $arguments[0], 'targets' => array_slice($arguments, 1),
        'signing_seed' => ClusterLogin::encode(random_bytes(SODIUM_CRYPTO_SIGN_SEEDBYTES)),
    ];
} elseif ($command === 'trust' && count($arguments) === 3 && !$exists) {
    $config = [
        'mode' => 'target', 'origin' => $arguments[0], 'issuer' => $arguments[1], 'public_key' => $arguments[2],
    ];
} elseif (in_array($command, ['allow', 'deny'], true) && count($arguments) === 1 && ($config['mode'] ?? null) === 'issuer') {
    $origin = ClusterLogin::origin($arguments[0]);
    if ($origin === null || $origin === $config['origin']) {
        fail('Enter the HTTPS origin of a distinct target panel.');
    }
    $config['targets'] = $command === 'allow'
        ? [...$config['targets'], $origin]
        : array_values(array_diff($config['targets'], [$origin]));
} else {
    fail("Usage: php bin/cluster-login.php init ISSUER_HTTPS [TARGET_HTTPS ...]\n"
        . "       php bin/cluster-login.php trust TARGET_HTTPS ISSUER_HTTPS PUBLIC_KEY\n"
        . "       php bin/cluster-login.php allow|deny TARGET_HTTPS\n"
        . "The init and trust commands require a server without an existing cluster login configuration.");
}
$config = ClusterLogin::validate($config);
if ($config === null) {
    fail('Invalid HTTPS origin or public key.');
}
$json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
if (strlen($json) > 32768) {
    fail('The login configuration is too large.');
}
$temporary = tempnam($directory, '.cluster-login-');
if ($temporary === false) {
    fail('Could not prepare the configuration file.');
}
try {
    $written = file_put_contents($temporary, $json) === strlen($json)
        && chgrp($temporary, $account['gid']) && chmod($temporary, 0640)
        && ($exists ? rename($temporary, $file) : link($temporary, $file));
} finally {
    if (is_file($temporary)) {
        unlink($temporary);
    }
}
if (!$written) {
    fail('Could not save the login configuration.');
}

echo 'Cluster login configured for ' . $config['origin'] . PHP_EOL;
if ($config['mode'] === 'issuer') {
    echo 'Public key for the target panels: ' . ClusterLogin::publicKey($config) . PHP_EOL;
}
