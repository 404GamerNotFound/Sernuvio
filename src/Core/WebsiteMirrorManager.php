<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class WebsiteMirrorManager
{
    public function __construct(private readonly BackupManager $backups = new BackupManager())
    {
    }

    public function import(array $incoming): void
    {
        $id = $incoming['id'];
        $domain = $incoming['domain'];
        $websites = new WebsiteRepository();
        $base = realpath((string) App::config('hosting.vhost_root', ''));
        if ($base === false || $base === '/' || !is_writable($base)) {
            throw new RuntimeException('The target hosting directory is unavailable');
        }
        $destination = $base . '/' . $domain;
        if ($websites->findByDomain($domain) !== null || file_exists($destination) || is_link($destination)) {
            throw new RuntimeException('A local website or directory already uses this domain');
        }

        $work = $this->directory($base);
        $mysql = new MysqlManager();
        $dbs = [];
        $reserved = false;
        $connection = Database::connection();
        try {
            $archive = $work . '/incoming.tar.gz';
            if (!WebsiteSync::readIncoming($id, $archive)) {
                throw new RuntimeException('Cannot read the received snapshot');
            }
            $snapshot = $this->extract($work, $archive, $id, $domain);
            $snapshot->normalizeLinks();
            $sourceRevision = $snapshot->revision();
            $info = is_array($snapshot->manifest['website'] ?? null) ? $snapshot->manifest['website'] : [];
            $name = $info['name'] ?? $domain;
            if (!is_string($name) || preg_match('/^[^\p{Cc}]{1,150}$/uD', $name) !== 1) {
                $name = $domain;
            }
            $php = $info['php_version'] ?? '';
            if (!is_string($php) || preg_match('/^\d{1,2}\.\d{1,2}$/D', $php) !== 1) {
                $php = '';
            }
            $aliases = is_array($info['aliases'] ?? null) ? array_filter($info['aliases'], 'is_string') : [];
            $aliases = implode(' ', Hosting::parseAliases(implode(' ', $aliases), $domain));
            $files = $snapshot->manifest['files_dir'];
            $release = str_contains($files, '/');
            $document = $destination . '/' . ($release ? 'current' : $files);

            foreach ($snapshot->databases as $schema => $sql) {
                if (!str_starts_with($schema, MysqlManager::prefix()) || $mysql->databaseExists($schema)) {
                    throw new RuntimeException('Cannot provision a local database with this name: ' . $schema);
                }
            }
            foreach ($snapshot->databases as $schema => $sql) {
                $user = MysqlManager::prefix() . 'm_' . bin2hex(random_bytes(7));
                $password = $mysql->generatePassword(32);
                $mysql->createDatabase($schema);
                $dbs[$schema] = [$user, $password];
                $mysql->createUser($user, MysqlManager::userHost(), $password, $schema);
                $this->backups->importMirrorDatabase($schema, $sql, $user, $password);
            }

            $connection->beginTransaction();
            $websiteId = $websites->create($name, $domain, $document, $aliases, false, false, $php);
            if (!mkdir($destination, 0750)) {
                throw new RuntimeException('Cannot reserve the target website directory');
            }
            $reserved = true;
            if ($release && (!mkdir($destination . '/releases', 0750) || !symlink($files, $document))) {
                throw new RuntimeException('Cannot create target release layout');
            }
            if (!rename($snapshot->files, $destination . '/' . $files)
                || ($snapshot->shared !== null && !rename($snapshot->shared, $destination . '/shared'))) {
                throw new RuntimeException('Cannot install mirror files');
            }
            $databases = new DatabaseRepository();
            foreach ($dbs as $schema => [$user, $password]) {
                $databaseId = $databases->create($websiteId, $schema);
                $databases->createUser($databaseId, $user, MysqlManager::userHost(), Crypto::encrypt($password));
            }
            $website = ['id' => $id, 'name' => $name, 'domain' => $domain, 'document_root' => $document,
                'aliases' => $aliases, 'php_version' => $php];
            [, $revision] = $this->build($website, array_keys($dbs), $work);
            $repository = new WebsiteMirrorRepository();
            $repository->link($id, $websiteId, $revision);
            $repository->recordSource($id, $sourceRevision, $incoming['received_at']);
            $connection->commit();
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            if ($reserved) {
                $this->backups->removeTree($destination);
            }
            foreach ($dbs as $schema => [$user]) {
                try {
                    $mysql->dropUser($user, MysqlManager::userHost());
                    $mysql->dropDatabase($schema);
                } catch (Throwable $cleanupError) {
                    error_log($cleanupError->getMessage());
                }
            }
            throw $error;
        } finally {
            $this->backups->removeTree($work);
        }
    }

    public function reconcile(array $link, array $incoming, bool $publish): string
    {
        $websiteId = (int) $link['website_id'];
        $website = (new WebsiteRepository())->find($websiteId);
        if ($website === null || $website['domain'] !== $link['domain']) {
            throw new RuntimeException('The editable copy no longer matches the mirror');
        }
        $lock = $this->backups->lock($websiteId);
        if ($lock === false) {
            throw new RuntimeException('Another website operation is running');
        }
        try {
            $work = $this->directory($this->backups->runDir());
            try {
                $sourceId = (int) $link['source_id'];
                $website['id'] = $sourceId;
                $databases = array_column((new DatabaseRepository())->forWebsite($websiteId), 'name');
                [$archive, $revision, $rollback] = $this->build($website, $databases, $work);
                $changed = $revision !== $link['local_revision'];
                $repository = new WebsiteMirrorRepository();
                if ($changed && $publish) {
                    if (!WebsiteSync::publishReturn($sourceId, $archive)) {
                        throw new RuntimeException('Cannot publish the return snapshot');
                    }
                    $repository->publish($sourceId, $revision, time());
                }

                if ($incoming['received_at'] === (int) $link['received_at']) {
                    return $link['status'] === 'conflict' ? 'conflict' : 'ok';
                }
                $received = $work . '/incoming.tar.gz';
                if (!WebsiteSync::readIncoming($sourceId, $received)) {
                    throw new RuntimeException('Cannot read the latest source snapshot');
                }
                $snapshot = $this->extract($work, $received, $sourceId, $link['domain']);
                $snapshot->normalizeLinks();
                $sourceRevision = $snapshot->revision();
                if ($sourceRevision !== $link['source_revision']) {
                    // Keep locally edited copies and externally configured websites intact.
                    if ($changed || (bool) $link['local_dirty'] || (bool) $website['vhost_managed']) {
                        return 'conflict';
                    }
                    $names = array_keys($snapshot->databases);
                    if (array_diff($names, $databases) !== [] || array_diff($databases, $names) !== []) {
                        return 'conflict';
                    }
                    $this->saveBackup($websiteId, $link['domain'], $archive, $databases, 'mirror-safety',
                        'vor-sync-' . bin2hex(random_bytes(5)));
                    try {
                        $this->backups->restoreMirrorFiles($snapshot, $website['document_root'], true);
                        $this->backups->restoreMirrorDatabases($snapshot, $databases);
                        // Build the next baseline in its own directory even in the same second.
                        [, $baseline] = $this->build($website, $databases, $this->directory($work));
                    } catch (Throwable $error) {
                        try {
                            $this->backups->restoreMirrorFiles($rollback, $website['document_root'], true);
                            $this->backups->restoreMirrorDatabases($rollback, $databases);
                        } catch (Throwable $rollbackError) {
                            $repository->finish($sourceId, 'repair');
                            error_log('Website mirror rollback ' . $sourceId . ': ' . $rollbackError->getMessage());
                        }
                        throw $error;
                    }
                    $repository->link($sourceId, $websiteId, $baseline);
                }
                $repository->recordSource($sourceId, $sourceRevision, $incoming['received_at']);

                return 'ok';
            } finally {
                $this->backups->removeTree($work);
            }
        } finally {
            fclose($lock);
        }
    }

    public function collect(array $website, array $server): ?string
    {
        $work = $this->directory($this->backups->runDir());
        try {
            $websiteId = (int) $website['id'];
            $revision = WebsiteSync::fetchReturn($server, $work, $websiteId, (string) $server['return_revision']);
            if ($revision === null) {
                return null;
            }
            $archive = $work . '/snapshot.tar.gz';
            $snapshot = $this->extract($work, $archive, $websiteId, (string) $website['domain']);
            $snapshot->normalizeLinks();
            $databases = array_keys($snapshot->databases);
            $owned = array_column((new DatabaseRepository())->forWebsite($websiteId), 'name');
            if (array_diff($databases, $owned) !== []) {
                throw new RuntimeException('The return snapshot references an unregistered database');
            }
            $this->saveBackup($websiteId, $website['domain'], $archive, $databases, 'mirror',
                'ruecksync-' . substr($revision, 0, 16));

            return $revision;
        } finally {
            $this->backups->removeTree($work);
        }
    }

    private function saveBackup(int $websiteId, string $domain, string $archive, array $databases, string $source, string $label): void
    {
        $filename = $this->backups->filename($label . '-' . $domain);
        $target = $this->backups->path($websiteId, $filename);
        if (file_exists($target) || is_link($target) || !rename($archive, $target)) {
            throw new RuntimeException('Cannot store the mirror snapshot');
        }
        try {
            $scope = $databases === [] ? ['files'] : BackupManager::SCOPES;
            $repository = new BackupRepository();
            $repository->create($websiteId, $filename, (int) filesize($target), $scope, $databases,
                $source, CronManager::stamp());
        } catch (Throwable $error) {
            unlink($target);
            throw $error;
        }
        $website = (new WebsiteRepository())->find($websiteId);
        $keep = BackupManager::clampKeep((int) ($website['backup_keep'] ?? App::config('backups.keep', 7)));
        foreach ($repository->beyondSourceKeep($websiteId, $source, $keep) as $old) {
            if ($this->backups->delete($websiteId, $old['filename'])) {
                $repository->delete((int) $old['id']);
            }
        }
    }

    private function build(array $website, array $databases, string $work): array
    {
        $source = WebsiteSync::sourcePaths((string) $website['document_root']);
        $website['document_root'] = $source['path'];
        $result = $this->backups->create($website, $databases, BackupManager::SCOPES, $work, $source['release_base'], true);
        if (!$result['ok'] || $result['message'] !== '') {
            throw new RuntimeException('Cannot create an exact mirror snapshot');
        }
        $archive = $work . '/' . $result['filename'];
        $snapshot = $this->extract($work, $archive, (int) $website['id'], (string) $website['domain']);
        $snapshot->normalizeLinks();

        return [$archive, $snapshot->revision(), $snapshot];
    }

    private function extract(string $work, string $archive, int $id, string $domain): MirrorSnapshot
    {
        $prepared = $this->directory($work);
        $this->backups->extractMirror($archive, $prepared);

        return new MirrorSnapshot($prepared, $id, $domain);
    }

    private function directory(string $parent): string
    {
        $path = realpath($parent) . '/.mirror-' . bin2hex(random_bytes(8));
        if (!mkdir($path, 0700)) {
            throw new RuntimeException('Cannot create mirror workspace');
        }

        return $path;
    }
}
