<?php
declare(strict_types=1);

/**
 * Paketquelle mit mehreren PHP-Versionen einrichten, wie der Knopf unter Einstellungen → PHP. Für Hosting-Server, die keine
 * eigene Oberfläche zeigen. Aufruf unter dem Panel-Benutzer:
 *
 *   sudo -u sernuvio php /opt/sernuvio/bin/php-source.php
 */

use Sernuvio\Core\App;
use Sernuvio\Core\PhpManager;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    fwrite(STDERR, "Bitte unter dem Panel-Benutzer aufrufen: sudo -u sernuvio php " . __FILE__ . "\n");
    exit(1);
}
App::init(dirname(__DIR__));

if (!PhpManager::sourceMissing()) {
    echo "Hier ist nichts zu tun: Die Paketquelle ist schon da, oder das System ist weder Debian noch Ubuntu.\n";
    exit(0);
}
$manager = new PhpManager();
$id = $manager->createSourceJob();
$manager->startWorker();
echo "Die Paketquelle wird eingerichtet";
for ($i = 0; $i < 150; $i++) {
    sleep(2);
    echo '.';
    $job = array_values(array_filter($manager->jobs(20), static fn (array $j): bool => $j['id'] === $id))[0];
    if (in_array($job['status'], [PhpManager::JOB_DONE, PhpManager::JOB_FAILED], true)) {
        echo "\n" . $job['log'];
        exit($job['status'] === PhpManager::JOB_DONE ? 0 : 1);
    }
}
echo "\nDas dauert länger. Stand: " . $manager->jobsDir() . "/$id.log\n";
