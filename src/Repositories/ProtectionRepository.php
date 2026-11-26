<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Geschützte Verzeichnisse einer Webseite und ihre Benutzer. */
final class ProtectionRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT * FROM protected_dirs WHERE website_id = ? ORDER BY path',
            [$websiteId]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM protected_dirs WHERE id = ?', [$id]);
    }

    public function findByPath(int $websiteId, string $path): ?array
    {
        return $this->fetchOne(
            'SELECT * FROM protected_dirs WHERE website_id = ? AND path = ?',
            [$websiteId, $path]
        );
    }

    public function countForWebsite(int $websiteId): int
    {
        $zeile = $this->fetchOne(
            'SELECT COUNT(*) AS anzahl FROM protected_dirs WHERE website_id = ?',
            [$websiteId]
        );

        return (int) ($zeile['anzahl'] ?? 0);
    }

    public function create(int $websiteId, string $path, string $realm): int
    {
        return $this->insert(
            'INSERT INTO protected_dirs (website_id, path, realm) VALUES (?, ?, ?)',
            [$websiteId, $path, $realm]
        );
    }

    public function updateRealm(int $id, string $realm): bool
    {
        return $this->execute('UPDATE protected_dirs SET realm = ? WHERE id = ?', [$realm, $id]) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM protected_dirs WHERE id = ?', [$id]) > 0;
    }

    // --- Benutzer ----------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function users(int $dirId): array
    {
        return $this->fetchAll(
            'SELECT * FROM protected_users WHERE dir_id = ? ORDER BY username',
            [$dirId]
        );
    }

    public function findUser(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM protected_users WHERE id = ?', [$id]);
    }

    public function userExists(int $dirId, string $username): bool
    {
        return $this->fetchOne(
            'SELECT id FROM protected_users WHERE dir_id = ? AND username = ?',
            [$dirId, $username]
        ) !== null;
    }

    public function addUser(int $dirId, string $username, string $hash): int
    {
        return $this->insert(
            'INSERT INTO protected_users (dir_id, username, password_hash) VALUES (?, ?, ?)',
            [$dirId, $username, $hash]
        );
    }

    public function setPassword(int $id, string $hash): bool
    {
        return $this->execute(
            'UPDATE protected_users SET password_hash = ? WHERE id = ?',
            [$hash, $id]
        ) > 0;
    }

    public function deleteUser(int $id): bool
    {
        return $this->execute('DELETE FROM protected_users WHERE id = ?', [$id]) > 0;
    }

    /**
     * Alle geschützten Verzeichnisse einer Webseite samt ihrer Benutzer —
     * für das Neuschreiben aller Passwortdateien in einem Zug.
     *
     * @return list<array<string, mixed>>
     */
    public function withUsers(int $websiteId): array
    {
        $aus = [];

        foreach ($this->forWebsite($websiteId) as $zeile) {
            $zeile['users'] = $this->users((int) $zeile['id']);
            $aus[] = $zeile;
        }

        return $aus;
    }
}
