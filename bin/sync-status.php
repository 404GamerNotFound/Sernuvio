<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterOverview;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\SyncStatus;

App::init(dirname(__DIR__));
if (!ClusterRuntime::canRunPanel()) {
    exit(0);
}

try {
    // Vor dem Austausch: der wartet auf jeden abgeschalteten Server viel länger
    ClusterOverview::refresh();
    exit(SyncStatus::exchange() ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, 'Sync-Status: ' . $error->getMessage() . "\n");
    exit(1);
}
