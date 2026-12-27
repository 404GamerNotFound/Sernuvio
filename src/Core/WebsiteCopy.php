<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\HostedDatabaseRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class WebsiteCopy
{
    public function available(array $site): bool
    {
        if (HostedSite::needsRemoteView($site) || !is_dir((string) $site['document_root'])
            || !is_readable((string) $site['document_root']) || (new BackupManager())->tarBinary() === null) {
            return false;
        }
        try {
            $this->sourceLayout($site);
            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    public function databases(array $site): array
    {
        $mysql = array_column((new DatabaseRepository())->forWebsite((int) $site['id']), 'name');
        $sqlite = array_column(WebsiteSqlite::managed($site), 'path', 'name');
        $registered = WebsiteSqlite::info((string) $site['domain']);
        if ($registered !== null) {
            $name = 'website';
            while (isset($sqlite[$name])) {
                $name .= '-legacy';
            }
            $sqlite[$name] = $registered['path'];
        }

        return ['mysql' => $mysql, 'sqlite' => $sqlite];
    }

    public function create(int $sourceId, string $name, string $domain, bool $withDatabases): array
    {
        $placementLock = ClusterHosting::lock();
        $siteLock = CmsInstaller::lockWebsite($sourceId);
        $sites = new WebsiteRepository();
        $source = $sites->find($sourceId);
        if ($source === null || !$this->available($source)) {
            throw new RuntimeException(t('website_copy.unavailable'));
        }
        if (CmsInstaller::busy($sourceId)) {
            throw new RuntimeException(t('website_copy.busy'));
        }
        if ($name === '' || mb_strlen($name) > 180 || !Hosting::isValidHostname($domain)) {
            throw new RuntimeException(t('flash.website_invalid'));
        }
        HostedSite::assertDomainAvailable($domain);

        $isolated = SiteIsolation::enabled($source);
        $layout = $this->sourceLayout($source);
        $databases = $withDatabases ? $this->databases($source) : ['mysql' => [], 'sqlite' => []];
        $owner = (new UserRepository())->find((int) ($source['owner_id'] ?? 0));
        $plan = new PlanManager();
        if ($owner !== null) {
            foreach (['websites' => 1, 'databases' => count($databases['mysql']) + count($databases['sqlite'])] as $limit => $count) {
                if ($count > 0 && ($reason = $plan->check($owner, $limit, $count)) !== '') {
                    throw new RuntimeException($reason);
                }
            }
        }
        $quotas = PlanManager::websiteQuotas($owner === null ? null : $plan->planOf($owner));
        if (($quotas['quota_databases'] ?? 0) > 0
            && count($databases['mysql']) + count($databases['sqlite']) > $quotas['quota_databases']) {
            throw new RuntimeException(t('website_copy.database_quota'));
        }

        $base = realpath((string) App::config('hosting.vhost_root'));
        $home = $base . '/' . $domain;
        if ($base === false || $base === '/' || !Hosting::isValidPath($home)
            || file_exists($home) || is_link($home)) {
            throw new RuntimeException(t('website_copy.destination_exists'));
        }
        $backups = new BackupManager();
        $backupLock = $backups->lock($sourceId);
        if ($backupLock === false) {
            throw new RuntimeException(t('website_copy.busy'));
        }

        $workingDirectory = realpath($backups->runDir());
        $work = $workingDirectory . '/copy-' . bin2hex(random_bytes(12));
        if ($workingDirectory === false || !mkdir($work, 0700)) {
            throw new RuntimeException(t('website_copy.failed'));
        }
        $db = Database::connection();
        $targetId = null;
        $target = null;
        $madeHome = false;
        $mysqlDatabases = [];
        $sqlitePaths = [];
        $mysql = new MysqlManager();
        $dbHost = MysqlManager::userHost();
        $phase = 'snapshot';
        try {
            $result = $backups->create(array_replace($source, ['document_root' => $layout['path']]),
                $databases['mysql'], ['files', 'databases'], $work, $layout['release_base'], websiteCopy: true);
            if (!$result['ok'] || !mkdir($work . '/extracted', 0700)) {
                throw new RuntimeException((string) ($result['message'] ?? 'snapshot'));
            }
            $backups->extractMirror($work . '/' . $result['filename'], $work . '/extracted');
            $snapshot = new MirrorSnapshot($work . '/extracted', $sourceId, (string) $source['domain'], websiteCopy: true);
            $snapshot->normalizeLinks();
            $phase = 'quota';
            $diskLimit = QuotaManager::toBytes($quotas['quota_disk_mb'] ?? 0);
            if ($owner !== null) {
                $bytes = $this->snapshotBytes($snapshot);
                if ($diskLimit > 0 && $bytes > $diskLimit) {
                    throw new RuntimeException(t('website_copy.disk_quota'));
                }
                $reason = $plan->check($owner, 'disk', $bytes);
                if ($reason !== '') {
                    throw new RuntimeException($reason);
                }
            }
            $phase = 'snapshot';
            foreach ($databases['sqlite'] as $label => $path) {
                WebsiteSqlite::snapshot($path, $work . '/' . $label . '.sqlite');
            }

            $phase = 'databases';
            foreach ($snapshot->databases as $original => $dump) {
                $new = $mysql->fullName('copy_' . bin2hex(random_bytes(6)));
                $password = $mysql->generatePassword();
                $mysql->createDatabase($new);
                $mysqlDatabases[$original] = ['name' => $new, 'created_user' => false];
                $mysql->createUser($new, $dbHost, $password, $new);
                $mysqlDatabases[$original]['created_user'] = true;
                $mysqlDatabases[$original]['secret'] = Crypto::encrypt($password);
                $backups->importMirrorDatabase($new, $dump, $new, $password);
            }

            $phase = 'destination';
            $php = (string) $source['php_version'];
            $ownerId = $owner === null ? null : (int) $owner['id'];
            if ($isolated) {
                $targetId = $sites->reserveHosted($name, $domain, bin2hex(random_bytes(32)), $ownerId, null);
                $target = $sites->find($targetId);
                $php = Hosting::phpVersion($php);
                (new SiteIsolation())->run($target, 'prepare', ['version' => $php]);
                $root = SiteIsolation::root($target);
            } else {
                if (!@mkdir($home, 0700)) {
                    throw new RuntimeException('destination exists');
                }
                $madeHome = true;
                $relative = $snapshot->manifest['files_dir'];
                $path = $home . '/' . $relative;
                if (!mkdir($path, 0750, true)) {
                    throw new RuntimeException('Cannot prepare destination');
                }
                $root = $path;
                if ($layout['release_base'] !== null) {
                    $root = $home . '/current';
                    if (!symlink($relative, $root)) {
                        throw new RuntimeException('Cannot prepare release link');
                    }
                }
            }

            $phase = 'files';
            $backups->restoreMirrorFiles($snapshot, $root, false, websiteCopy: true);
            if (!$isolated && !Hosting::shareTree($home)) {
                throw new RuntimeException('Cannot share destination');
            }
            if ($isolated && !Hosting::shareTree($root)) {
                throw new RuntimeException('Cannot share isolated destination');
            }

            $phase = 'register';
            $db->beginTransaction();
            if (!$isolated) {
                $targetId = $sites->create($name, $domain, $root, vhostManaged: true, phpVersion: $php, status: 'suspended');
                if ($ownerId !== null) {
                    $sites->setOwner($targetId, $ownerId);
                }
            } else {
                $sites->updateSettings($targetId, [
                    'name' => $name,
                    'php_version' => $php, 'ssl_enabled' => false, 'status' => 'suspended',
                    'document_root' => $root, 'aliases' => '', 'vhost_managed' => true,
                ]);
            }
            $target = $sites->find($targetId);
            if ($quotas !== []) {
                $sites->updateQuotas($targetId, $quotas);
            }
            $repository = new DatabaseRepository();
            foreach ($mysqlDatabases as $record) {
                $databaseId = $repository->create($targetId, $record['name']);
                $repository->createUser($databaseId, $record['name'], $dbHost, $record['secret']);
            }
            foreach ($databases['sqlite'] as $label => $path) {
                $sqlitePaths[] = WebsiteSqlite::create($target, $label, snapshot: $work . '/' . $label . '.sqlite');
                (new HostedDatabaseRepository())->reserve($targetId, 'sqlite', $label, $label);
            }
            $db->commit();

            return ['id' => $targetId, 'mysql' => array_map(static fn (array $record): string => $record['name'], $mysqlDatabases)];
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            foreach ($sqlitePaths as $path) {
                @unlink($path);
            }
            foreach ($mysqlDatabases as $record) {
                try {
                    if ($record['created_user']) {
                        $mysql->dropUser($record['name'], $dbHost);
                    }
                    $mysql->dropDatabase($record['name']);
                } catch (Throwable $cleanupError) {
                    error_log('Sernuvio website copy cleanup failed for ' . $record['name']);
                }
            }
            if ($madeHome) {
                $backups->removeTree($home);
            }
            if ($isolated && $targetId !== null) {
                try {
                    HostedSite::retire($sites->find($targetId));
                } catch (Throwable $cleanupError) {
                    error_log('Sernuvio website copy retained draft ' . $targetId);
                    throw new RuntimeException(t('website_copy.draft_retained', ['domain' => $domain]));
                }
            }
            error_log('Sernuvio website copy ' . $sourceId . ' failed at ' . $phase . ': ' . get_class($error));
            if ($phase === 'quota') {
                throw $error;
            }
            throw new RuntimeException($phase === 'snapshot' ? t('website_copy.snapshot_failed') : t('website_copy.failed'));
        } finally {
            $backups->removeTree($work);
            fclose($backupLock);
        }
    }

    private function sourceLayout(array $site): array
    {
        $root = (string) $site['document_root'];
        if (!SiteIsolation::enabled($site)) {
            return WebsiteSync::sourcePaths($root);
        }
        if (realpath($root) !== $root) {
            throw new RuntimeException(t('website_copy.unavailable'));
        }

        return ['path' => $root, 'release_base' => null];
    }

    private function snapshotBytes(MirrorSnapshot $snapshot): int
    {
        $total = 0;
        foreach (array_filter([$snapshot->files, $snapshot->shared]) as $root) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isLink() && $file->isFile()) {
                    $total += $file->getSize();
                }
            }
        }

        return $total;
    }
}
