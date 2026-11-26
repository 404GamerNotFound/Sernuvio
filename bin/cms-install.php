<?php
declare(strict_types=1);

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\CmsInstaller;

require dirname(__DIR__) . '/vendor/autoload.php';

App::init(dirname(__DIR__));
if (ClusterRuntime::canRunPanel()) {
    (new CmsInstaller())->run();
}
