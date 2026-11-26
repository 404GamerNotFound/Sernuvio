<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\WebsiteMirrorManager;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;

App::init(dirname(__DIR__));
if (!ClusterRuntime::canRunPanel() || WebsiteSync::identity() === null) {
    exit(0);
}

$backups = new BackupManager();
$lock = fopen($backups->runDir() . '/website-sync.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$repository = new WebsiteSyncRepository();
$started = time();
$before = $started - WebsiteSync::INTERVAL_MINUTES * 60;
$requested = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($requested === false) {
    exit(1);
}
$website = $repository->nextWebsite($before, $requested);
if ($website === null) {
    exit(0);
}

$websiteId = (int) $website['id'];
$backupLock = $backups->lock($websiteId);
if ($backupLock === false) {
    exit(0);
}

$targets = [];
$directory = $backups->runDir() . '/sync-' . bin2hex(random_bytes(8));
$failed = false;

try {
    foreach ($repository->dueTargets($websiteId, $before) as $server) {
        $serverId = (int) $server['id'];
        if ($repository->markStarted($websiteId, $serverId, (int) $server['last_attempt'], $started)) {
            $targets[$serverId] = $server;
        }
    }
    if ($targets === []) {
        return;
    }

    $source = WebsiteSync::sourcePaths((string) $website['document_root']);
    $website['document_root'] = $source['path'];
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Cannot create synchronization directory');
    }

    $databases = array_column((new DatabaseRepository())->forWebsite($websiteId), 'name');
    $snapshot = $backups->create($website, $databases, BackupManager::SCOPES, $directory, $source['release_base'], true);
    if (!$snapshot['ok']) {
        throw new RuntimeException('Cannot create website snapshot');
    }

    $archive = $directory . '/' . $snapshot['filename'];
    $complete = $snapshot['message'] === '' ? 'ok' : 'warning';
    foreach ($targets as $id => $server) {
        unset($targets[$id]);
        if (!$repository->isCurrentAttempt($websiteId, $id, $started)) {
            continue;
        }
        $status = 'failed';
        try {
            if (WebsiteSync::upload($server, $archive, $websiteId)) {
                $status = $complete;
            }
        } catch (RuntimeException) {
            // Keep sending the archive to the remaining targets.
        }
        $repository->finish($websiteId, $id, $started, $status);
        $failed = $failed || $status === 'failed';
        try {
            $revision = (new WebsiteMirrorManager($backups))->collect($website, $server);
            if ($revision !== null) {
                $repository->recordReturn($websiteId, $id, $revision, time());
            }
        } catch (Throwable $error) {
            $failed = true;
            error_log('Website backsync ' . $websiteId . ': ' . $error->getMessage());
        }
    }
} catch (Throwable) {
    foreach (array_keys($targets) as $id) {
        $repository->finish($websiteId, $id, $started, 'snapshot');
    }
    $failed = true;
} finally {
    foreach (glob($directory . '/*.tar.gz') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($directory);
    fclose($backupLock);
    fclose($lock);
}

exit($failed ? 1 : 0);
