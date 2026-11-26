<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\WebsiteMirrorManager;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\WebsiteMirrorRepository;

App::init(dirname(__DIR__));
if (!ClusterRuntime::canRunPanel() || !is_writable(WebsiteSync::BRIDGE)) {
    exit(0);
}

$lock = fopen((new BackupManager())->runDir() . '/website-mirror.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}
$requested = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($requested === false) {
    exit(1);
}
$repository = new WebsiteMirrorRepository();
$states = $repository->all();
$now = time();
$mirrors = WebsiteSync::received();
$manager = new WebsiteMirrorManager();
usort($mirrors, static fn (array $a, array $b): int => ($states[$a['id'] ?? 0]['last_attempt'] ?? 0)
    <=> ($states[$b['id'] ?? 0]['last_attempt'] ?? 0));

foreach ($mirrors as $incoming) {
    $id = $incoming['id'] ?? 0;
    if (!is_int($id) || $id < 1 || ($requested !== null && $requested !== $id)) {
        continue;
    }
    $link = $states[$id] ?? null;
    if (($link['status'] ?? null) === 'repair') {
        continue;
    }
    if ($requested === null && (empty($incoming['editable'])
        || ($link !== null && (int) $link['last_attempt'] > $now - WebsiteSync::INTERVAL_MINUTES * 60))) {
        continue;
    }

    try {
        $repository->start($id, $incoming['domain'], $now);
        if ($link === null || $link['website_id'] === null) {
            $manager->import($incoming);
            $status = 'ok';
        } else {
            $status = $manager->reconcile($link, $incoming, $requested !== null || (bool) $link['return_enabled']);
        }
        $repository->finish($id, $status);
    } catch (Throwable $error) {
        if (($repository->all()[$id]['status'] ?? null) !== 'repair') {
            $repository->finish($id, 'failed');
        }
        error_log('Website mirror ' . $id . ': ' . $error->getMessage());
        exit(1);
    }
    break;
}
