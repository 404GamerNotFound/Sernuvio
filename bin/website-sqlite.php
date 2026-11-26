<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\WebsiteSqlite;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;

App::init(dirname(__DIR__));
if (!ClusterRuntime::canRunPanel()) {
    exit(0);
}

$requested = isset($argv[1]) ? filter_var($argv[1], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
if ($requested === false) {
    exit(1);
}

$registrations = WebsiteSqlite::registrations();
if ($registrations === []) {
    exit(0);
}
$backups = new BackupManager();
$work = realpath($backups->runDir());
if ($work === false) {
    throw new RuntimeException('Cannot locate the SQLite work directory');
}
$lock = fopen($work . '/website-sqlite.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit($requested === null ? 0 : 1);
}

$websites = new WebsiteRepository();
$targets = new WebsiteSyncRepository();
$failed = false;
$matched = false;
foreach ($registrations as $domain => $source) {
    $website = $websites->findByDomain($domain);
    if ($website === null || ($requested !== null && (int) $website['id'] !== $requested)) {
        continue;
    }
    $matched = true;
    $path = WebsiteSqlite::path($domain);
    $stamp = $work . '/sqlite-' . (int) $website['id'] . '.attempt';
    if ($requested === null && (int) @filemtime($stamp) > time() - WebsiteSync::INTERVAL_MINUTES * 60) {
        continue;
    }
    touch($stamp);
    $temporary = null;
    $snapshot = null;
    try {
        if ($source > 0) {
            if (!is_writable(WebsiteSync::BRIDGE) || realpath(dirname($path)) !== dirname($path)
                || is_link($path) || file_exists($path . '-wal') || file_exists($path . '-shm')
                || file_exists($path . '-journal')) {
                throw new RuntimeException('SQLite mirror is not configured or is in use for writing');
            }
            $temporary = dirname($path) . '/.sync-' . bin2hex(random_bytes(8));
            if (!WebsiteSync::readSqlite($source, $domain, $temporary)) {
                throw new RuntimeException('No complete SQLite snapshot received');
            }
            WebsiteSqlite::verify($temporary);
            $hash = hash_file('sha256', $temporary);
            if ($hash === false || !chmod($temporary, 0440)) {
                throw new RuntimeException('Cannot protect the SQLite mirror');
            }
            if ((!is_file($path) || hash_file('sha256', $path) !== $hash) && !rename($temporary, $path)) {
                throw new RuntimeException('Cannot replace the SQLite mirror');
            }
            printf("%s received %s\n", $domain, $hash);
            continue;
        }

        $servers = $targets->dueTargets((int) $website['id'], PHP_INT_MAX);
        if ($servers === []) {
            continue;
        }
        $temporary = $work . '/sqlite-send-' . bin2hex(random_bytes(8));
        if (!mkdir($temporary, 0700)) {
            throw new RuntimeException('Cannot create the SQLite work directory');
        }
        $snapshot = $temporary . '/snapshot.sqlite';
        WebsiteSqlite::snapshot($path, $snapshot);
        foreach ($servers as $server) {
            if (!WebsiteSync::uploadSqlite($server, $snapshot, (int) $website['id'], $domain)) {
                error_log('SQLite sync ' . $domain . ': upload failed for server ' . (int) $server['id']);
                $failed = true;
                continue;
            }
            printf("%s sent %s to server %d\n", $domain, hash_file('sha256', $snapshot), (int) $server['id']);
        }
    } catch (Throwable $error) {
        error_log('SQLite sync ' . $domain . ': ' . $error->getMessage());
        $failed = true;
    } finally {
        if ($snapshot !== null) {
            @unlink($snapshot);
            @rmdir($temporary);
        } elseif ($temporary !== null) {
            @unlink($temporary);
        }
    }
}

exit($failed || ($requested !== null && !$matched) ? 1 : 0);
