<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class WebsiteMirrorRepository extends Repository
{
    public function all(): array
    {
        return array_column($this->fetchAll('SELECT * FROM website_mirrors'), null, 'source_id');
    }

    public function byWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_mirrors WHERE website_id = ?', [$websiteId]);
    }

    public function start(int $id, string $domain, int $time): void
    {
        if ($this->execute('UPDATE website_mirrors SET last_attempt = ?, status = ? WHERE source_id = ? AND domain = ?',
            [$time, 'running', $id, $domain]) === 0) {
            $this->insert('INSERT INTO website_mirrors (source_id, domain, last_attempt, status) VALUES (?, ?, ?, ?)',
                [$id, $domain, $time, 'running']);
        }
    }

    public function link(int $sourceId, int $websiteId, string $revision): void
    {
        $this->execute('UPDATE website_mirrors SET website_id = ?, local_revision = ? WHERE source_id = ?',
            [$websiteId, $revision, $sourceId]);
    }

    public function recordSource(int $sourceId, string $revision, int $time): void
    {
        $this->execute('UPDATE website_mirrors SET source_revision = ?, received_at = ? WHERE source_id = ?',
            [$revision, $time, $sourceId]);
    }

    public function finish(int $sourceId, string $status): void
    {
        $this->execute('UPDATE website_mirrors SET status = ? WHERE source_id = ?', [$status, $sourceId]);
    }

    public function publish(int $sourceId, string $revision, int $time): void
    {
        $this->execute('UPDATE website_mirrors SET local_revision = ?, last_return = ?, local_dirty = 1 WHERE source_id = ?',
            [$revision, $time, $sourceId]);
    }

    public function setReturnEnabled(int $websiteId, bool $enabled): void
    {
        $this->execute('UPDATE website_mirrors SET return_enabled = ? WHERE website_id = ?', [$enabled ? 1 : 0, $websiteId]);
    }

    public function resume(int $websiteId): void
    {
        $this->execute("UPDATE website_mirrors SET status = 'pending', last_attempt = 0
            WHERE website_id = ? AND status = 'repair'", [$websiteId]);
    }
}
