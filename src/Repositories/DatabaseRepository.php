<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Verzeichnis der von Sernuvio angelegten MySQL-Datenbanken und ihrer Benutzer. */
final class DatabaseRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT d.*,
                    (SELECT COUNT(*) FROM database_users u WHERE u.site_database_id = d.id) AS user_count
             FROM site_databases d
             WHERE d.website_id = ?
             ORDER BY d.name',
            [$websiteId]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM site_databases WHERE id = ?', [$id]);
    }

    public function findByName(string $name): ?array
    {
        return $this->fetchOne('SELECT * FROM site_databases WHERE name = ?', [$name]);
    }

    public function countForWebsite(int $websiteId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS c FROM site_databases WHERE website_id = ?',
            [$websiteId]
        )['c'];
    }

    public function create(int $websiteId, string $name): int
    {
        \Sernuvio\Core\License::guard();

        return $this->insert('INSERT INTO site_databases (website_id, name) VALUES (?, ?)', [$websiteId, $name]);
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM site_databases WHERE id = ?', [$id]) > 0;
    }

    // --- Benutzer ---

    /** Ohne das verschlüsselte Passwort. @return list<array<string, mixed>> */
    public function users(int $databaseId): array
    {
        return $this->fetchAll(
            'SELECT id, site_database_id, username, host, created_at
             FROM database_users WHERE site_database_id = ? ORDER BY username',
            [$databaseId]
        );
    }

    public function findUser(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT u.id, u.site_database_id, u.username, u.host, u.created_at, d.name AS database_name, d.website_id
             FROM database_users u
             JOIN site_databases d ON d.id = u.site_database_id
             WHERE u.id = ?',
            [$id]
        );
    }

    public function findUserSecret(int $id): ?string
    {
        $row = $this->fetchOne('SELECT secret_encrypted FROM database_users WHERE id = ?', [$id]);

        return $row === null ? null : (string) $row['secret_encrypted'];
    }

    public function userExists(string $username, string $host): bool
    {
        return $this->fetchOne(
            'SELECT 1 AS found FROM database_users WHERE username = ? AND host = ?',
            [$username, $host]
        ) !== null;
    }

    public function createUser(int $databaseId, string $username, string $host, string $secretEncrypted): int
    {
        return $this->insert(
            'INSERT INTO database_users (site_database_id, username, host, secret_encrypted) VALUES (?, ?, ?, ?)',
            [$databaseId, $username, $host, $secretEncrypted]
        );
    }

    public function updateUserSecret(int $id, string $secretEncrypted): bool
    {
        return $this->execute(
            'UPDATE database_users SET secret_encrypted = ? WHERE id = ?',
            [$secretEncrypted, $id]
        ) > 0;
    }

    public function deleteUser(int $id): bool
    {
        return $this->execute('DELETE FROM database_users WHERE id = ?', [$id]) > 0;
    }
}
