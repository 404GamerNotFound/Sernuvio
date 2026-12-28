<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class PostgresRepository extends Repository
{
    /** @return list<array<string, mixed>> ohne Kennwort */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll('SELECT id, website_id, name, created_at FROM site_postgres WHERE website_id = ? ORDER BY name', [$websiteId]);
    }

    /** @return array<string, mixed>|null samt verschlüsseltem Kennwort */
    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM site_postgres WHERE id = ?', [$id]);
    }

    public function count(int $websiteId): int
    {
        return (int) ($this->fetchOne('SELECT COUNT(*) AS n FROM site_postgres WHERE website_id = ?', [$websiteId])['n'] ?? 0);
    }

    public function create(int $websiteId, string $name, string $secret): void
    {
        $this->execute('INSERT INTO site_postgres (website_id, name, secret, created_at) VALUES (?, ?, ?, ?)', [$websiteId, $name, $secret, date('Y-m-d H:i:s')]);
    }

    public function setSecret(int $id, string $secret): void
    {
        $this->execute('UPDATE site_postgres SET secret = ? WHERE id = ?', [$secret, $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM site_postgres WHERE id = ?', [$id]);
    }
}
