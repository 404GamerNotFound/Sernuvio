<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Database;
use Sernuvio\Core\Repository;
use Throwable;

final class WebsiteServerRepository extends Repository
{
    /** @return list<string> */
    public function forWebsite(int $websiteId): array
    {
        return array_column($this->fetchAll(
            'SELECT server_id FROM website_servers WHERE website_id = ? ORDER BY server_id',
            [$websiteId]
        ), 'server_id');
    }

    /** @param list<string> $serverIds */
    public function replace(int $websiteId, array $serverIds): void
    {
        $connection = Database::connection();
        $connection->beginTransaction();

        try {
            $this->execute('DELETE FROM website_servers WHERE website_id = ?', [$websiteId]);
            foreach ($serverIds as $serverId) {
                $this->execute('INSERT INTO website_servers (website_id, server_id) VALUES (?, ?)', [$websiteId, $serverId]);
            }
            $connection->commit();
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }

            throw $error;
        }
    }

    /** @return list<array<string, mixed>> */
    public function assignments(): array
    {
        return $this->fetchAll(
            'SELECT w.*, ws.server_id
             FROM website_servers ws JOIN websites w ON w.id = ws.website_id
             ORDER BY w.id, ws.server_id'
        );
    }
}
