<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class HostedDatabaseRepository extends Repository
{
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT kind, name, resource FROM hosted_database_requests WHERE website_id = ? ORDER BY kind, name',
            [$websiteId]
        );
    }

    public function find(int $websiteId, string $kind, string $name): ?array
    {
        return $this->fetchOne(
            'SELECT kind, name, resource FROM hosted_database_requests WHERE website_id = ? AND kind = ? AND name = ?',
            [$websiteId, $kind, $name]
        );
    }

    public function reserve(int $websiteId, string $kind, string $name, string $resource): void
    {
        $this->execute('INSERT INTO hosted_database_requests (website_id, kind, name, resource) VALUES (?, ?, ?, ?)',
            [$websiteId, $kind, $name, $resource]);
    }

    public function forget(int $websiteId, string $kind, string $name): void
    {
        $this->execute('DELETE FROM hosted_database_requests WHERE website_id = ? AND kind = ? AND name = ?',
            [$websiteId, $kind, $name]);
    }

    public function forgetMysqlResource(int $websiteId, string $resource): void
    {
        $this->execute("DELETE FROM hosted_database_requests WHERE website_id = ? AND kind = 'mysql' AND resource = ?",
            [$websiteId, $resource]);
    }
}
