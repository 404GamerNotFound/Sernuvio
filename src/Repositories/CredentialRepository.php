<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class CredentialRepository extends Repository
{
    /**
     * Spalten für Listen. Das verschlüsselte Secret ist absichtlich nicht dabei,
     * damit es nicht versehentlich in einer Ansicht landet.
     */
    private const LIST_COLUMNS = 'c.id, c.website_id, c.type, c.host, c.port, c.username, c.created_at, c.managed, c.path,
        w.name AS website_name, w.domain AS website_domain, w.origin_domain, w.document_root AS website_document_root,
        (SELECT COUNT(*) FROM user_website_access a WHERE a.access_credential_id = c.id) AS user_count';

    private const FROM = ' FROM access_credentials c JOIN websites w ON w.id = c.website_id';

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT ' . self::LIST_COLUMNS . self::FROM . ' ORDER BY w.name, c.type, c.username');
    }

    /** Zugänge, die dem Benutzer zugewiesen sind. @return list<array<string, mixed>> */
    public function allForUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . self::FROM . '
             JOIN user_website_access a ON a.access_credential_id = c.id
             WHERE a.user_id = ?
             ORDER BY w.name, c.type, c.username',
            [$userId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . self::FROM . ' WHERE c.website_id = ? ORDER BY c.type, c.username',
            [$websiteId]
        );
    }

    /** Zugänge einer Webseite, aber nur die dem Benutzer zugewiesenen. @return list<array<string, mixed>> */
    public function forWebsiteAndUser(int $websiteId, int $userId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::LIST_COLUMNS . self::FROM . '
             JOIN user_website_access a ON a.access_credential_id = c.id
             WHERE c.website_id = ? AND a.user_id = ?
             ORDER BY c.type, c.username',
            [$websiteId, $userId]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::LIST_COLUMNS . self::FROM . ' WHERE c.id = ?', [$id]);
    }

    /** Liefert das verschlüsselte Secret. Nur aufrufen, wenn es wirklich gebraucht wird. */
    public function findSecret(int $id): ?string
    {
        $row = $this->fetchOne('SELECT secret_encrypted FROM access_credentials WHERE id = ?', [$id]);

        return $row === null ? null : (string) $row['secret_encrypted'];
    }

    public function create(
        int $websiteId,
        string $type,
        string $host,
        int $port,
        string $username,
        string $secretEncrypted
    ): int {
        return $this->insert(
            'INSERT INTO access_credentials (website_id, type, host, port, username, secret_encrypted)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$websiteId, $type, $host, $port, $username, $secretEncrypted]
        );
    }

    /** Namen der eigenen Zugänge enden auf die Domain der Webseite. */
    public function renameDomain(int $websiteId, string $old, string $new): void
    {
        foreach ($this->fetchAll('SELECT id, username FROM access_credentials WHERE website_id = ? AND managed = 1', [$websiteId]) as $z) {
            if (str_ends_with((string) $z['username'], '@' . $old)) {
                $this->execute('UPDATE access_credentials SET username = ? WHERE id = ?', [substr((string) $z['username'], 0, -strlen($old)) . $new, (int) $z['id']]);
            }
        }
    }

    /** Von Sernuvio angelegte Zugänge samt dem, was der FTP-Dienst braucht. @return list<array<string, mixed>> */
    public function managed(): array
    {
        return $this->fetchAll('SELECT c.id, c.website_id, c.username, c.path, c.secret_hash, w.domain AS website_domain, w.origin_domain, w.document_root AS website_document_root,
            w.status AS website_status, w.hosting_server_id' . self::FROM . ' WHERE c.managed = 1 ORDER BY c.username');
    }

    public function findManaged(string $username): ?array
    {
        return $this->fetchOne('SELECT ' . self::LIST_COLUMNS . self::FROM . ' WHERE c.managed = 1 AND c.username = ?', [$username]);
    }

    public function createManaged(int $websiteId, string $host, string $username, string $secretEncrypted, string $hash, string $path): int
    {
        return $this->insert(
            "INSERT INTO access_credentials (website_id, type, host, port, username, secret_encrypted, managed, path, secret_hash) VALUES (?, 'ftp', ?, 21, ?, ?, 1, ?, ?)",
            [$websiteId, $host, $username, $secretEncrypted, $path, $hash]
        );
    }

    public function setManagedPassword(int $id, string $secretEncrypted, string $hash): void
    {
        $this->execute('UPDATE access_credentials SET secret_encrypted = ?, secret_hash = ? WHERE id = ? AND managed = 1', [$secretEncrypted, $hash, $id]);
    }

    /** Ändert Benutzer und Port. Das Passwort wird nur ersetzt, wenn ein verschlüsseltes Secret kommt. */
    public function update(int $id, string $username, int $port, ?string $secretEncrypted): bool
    {
        if ($secretEncrypted === null) {
            return $this->execute(
                'UPDATE access_credentials SET username = ?, port = ? WHERE id = ? AND managed = 0',
                [$username, $port, $id]
            ) > 0;
        }

        return $this->execute(
            'UPDATE access_credentials SET username = ?, port = ?, secret_encrypted = ? WHERE id = ? AND managed = 0',
            [$username, $port, $secretEncrypted, $id]
        ) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM access_credentials WHERE id = ?', [$id]) > 0;
    }

    public function countForWebsite(int $websiteId): int
    {
        $zeile = $this->fetchOne(
            'SELECT COUNT(*) AS anzahl FROM access_credentials WHERE website_id = ?',
            [$websiteId]
        );

        return (int) ($zeile['anzahl'] ?? 0);
    }

    public function count(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS c FROM access_credentials')['c'];
    }

    public function countForUser(int $userId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS c FROM user_website_access WHERE user_id = ?',
            [$userId]
        )['c'];
    }
}
