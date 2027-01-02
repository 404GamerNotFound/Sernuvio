<?php
declare(strict_types=1);

/**
 * Auskünfte für sernuvio-cluster, das als root läuft: --sites zählt die Webseiten, --version nennt die Fassung.
 * Gezählt wird unter dem Konto der Oberfläche, sonst gehörten die Nebendateien der Datenbank danach root.
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\Database;
use Sernuvio\Core\Version;

if (($argv[1] ?? '') === '--version') {
    echo Version::NUMBER . PHP_EOL;
    exit(0);
}
if (($argv[1] ?? '') !== '--sites') {
    fwrite(STDERR, 'php bin/cluster-node.php --sites|--version' . PHP_EOL);
    exit(1);
}
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    preg_match('/^Oberflaeche: ([a-z_][a-z0-9_-]*):/m', (string) @file_get_contents('/etc/sernuvio/installed'), $m);
    $konto = posix_getpwnam($m[1] ?? '');
    if ($konto === false || !posix_initgroups($konto['name'], $konto['gid']) || !posix_setgid($konto['gid']) || !posix_setuid($konto['uid'])) {
        fwrite(STDERR, 'Panel account not found.' . PHP_EOL);
        exit(1);
    }
}
App::init(dirname(__DIR__));
echo (int) Database::connection()->query('SELECT COUNT(*) FROM websites')->fetchColumn() . PHP_EOL;
