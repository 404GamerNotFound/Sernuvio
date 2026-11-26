<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterPlan;
use Sernuvio\Core\HaproxyConfig;

App::init(dirname(__DIR__));

if (count($argv) !== 2) {
    fwrite(STDERR, "Aufruf: php bin/cluster.php --routes | --haproxy | --vhosts=<server>\n");
    exit(1);
}

try {
    $plan = new ClusterPlan();
    $option = $argv[1];
    if ($option === '--routes') {
        echo json_encode($plan->routes(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    } elseif ($option === '--haproxy') {
        echo (new HaproxyConfig())->render($plan->routes());
    } elseif (str_starts_with($option, '--vhosts=')) {
        $files = $plan->vhosts(substr($option, strlen('--vhosts=')));
        echo "# Sernuvio Cluster-Webseiten\n\n" . implode("\n\n", array_map('rtrim', $files)) . "\n";
    } else {
        throw new InvalidArgumentException('Unbekannte Option: ' . $option);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
