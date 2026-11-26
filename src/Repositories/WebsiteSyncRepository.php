<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Database;
use Sernuvio\Core\Repository;
use Throwable;

final class WebsiteSyncRepository extends Repository
{
    public function servers(): array
    {
        return $this->fetchAll('SELECT id, name, address, port FROM sync_servers ORDER BY name, address, port');
    }

    public function peers(): array
    {
        return $this->fetchAll('SELECT id, name, address, port, host_key FROM sync_servers ORDER BY name, address, port');
    }

    public function addServer(string $name, string $address, int $port, string $hostKey): void
    {
        $this->execute('INSERT INTO sync_servers (name, address, port, host_key) VALUES (?, ?, ?, ?)',
            [$name, $address, $port, $hostKey]);
    }

    public function hasServer(string $address, int $port): bool
    {
        return $this->fetchOne('SELECT id FROM sync_servers WHERE address = ? AND port = ?', [$address, $port]) !== null;
    }

    public function forWebsite(int $websiteId): array
    {
        return array_column($this->fetchAll('SELECT * FROM website_sync_targets WHERE website_id = ?', [$websiteId]), null, 'server_id');
    }

    /** @param list<int> $serverIds */
    public function replace(int $websiteId, array $serverIds): void
    {
        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            $current = array_keys($this->forWebsite($websiteId));
            foreach (array_diff($current, $serverIds) as $id) {
                $this->execute('DELETE FROM website_sync_targets WHERE website_id = ? AND server_id = ?', [$websiteId, $id]);
            }
            foreach (array_diff($serverIds, $current) as $id) {
                $this->execute('INSERT INTO website_sync_targets (website_id, server_id) VALUES (?, ?)', [$websiteId, $id]);
            }
            $connection->commit();
        } catch (Throwable $error) {
            $connection->rollBack();
            throw $error;
        }
    }

    public function nextWebsite(int $before, ?int $websiteId = null): ?array
    {
        return $this->fetchOne(
            'SELECT w.* FROM websites w JOIN website_sync_targets t ON t.website_id = w.id
             WHERE t.last_attempt <= ? AND (? IS NULL OR w.id = ?) ORDER BY t.last_attempt, w.id LIMIT 1',
            [$before, $websiteId, $websiteId]
        );
    }

    public function request(int $websiteId): void
    {
        $this->execute(
            "UPDATE website_sync_targets SET last_attempt = 0, status = 'pending'
             WHERE website_id = ? AND status <> 'running'",
            [$websiteId]
        );
    }

    public function dueTargets(int $websiteId, int $before): array
    {
        return $this->fetchAll(
            'SELECT s.*, t.last_attempt, t.return_revision FROM sync_servers s JOIN website_sync_targets t ON s.id = t.server_id
             WHERE t.website_id = ? AND t.last_attempt <= ? ORDER BY s.id',
            [$websiteId, $before]
        );
    }

    public function recordReturn(int $websiteId, int $id, string $revision, int $time): void
    {
        $this->execute('UPDATE website_sync_targets SET return_revision = ?, last_return = ? WHERE website_id = ? AND server_id = ?',
            [$revision, $time, $websiteId, $id]);
    }

    public function markStarted(int $websiteId, int $id, int $previous, int $started): bool
    {
        return $this->execute(
            "UPDATE website_sync_targets SET last_attempt = ?, status = 'running'
             WHERE website_id = ? AND server_id = ? AND last_attempt = ?",
            [$started, $websiteId, $id, $previous]
        ) > 0;
    }

    public function isCurrentAttempt(int $websiteId, int $id, int $started): bool
    {
        return $this->fetchOne(
            "SELECT server_id FROM website_sync_targets WHERE website_id = ? AND server_id = ?
             AND last_attempt = ? AND status = 'running'",
            [$websiteId, $id, $started]
        ) !== null;
    }

    public function finish(int $websiteId, int $serverId, int $started, string $status): void
    {
        $this->execute(
            'UPDATE website_sync_targets SET status = ?, last_success = CASE WHEN ? IN (?, ?) THEN ? ELSE last_success END
             WHERE website_id = ? AND server_id = ? AND last_attempt = ?',
            [$status, $status, 'ok', 'warning', time(), $websiteId, $serverId, $started]
        );
    }
}
