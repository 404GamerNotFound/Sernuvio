<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Zuordnung zwischen Benutzern und einzelnen FTP-/SSH-Zugängen. */
final class AccessRepository extends Repository
{
    public function grant(int $userId, int $credentialId): void
    {
        // Eine bestehende Zuordnung ist kein Fehler, sie wird einfach ignoriert.
        $this->execute(
            'INSERT OR IGNORE INTO user_website_access (user_id, access_credential_id) VALUES (?, ?)',
            [$userId, $credentialId]
        );
    }

    public function revoke(int $userId, int $credentialId): bool
    {
        return $this->execute(
            'DELETE FROM user_website_access WHERE user_id = ? AND access_credential_id = ?',
            [$userId, $credentialId]
        ) > 0;
    }

    public function has(int $userId, int $credentialId): bool
    {
        return $this->fetchOne(
            'SELECT 1 AS found FROM user_website_access WHERE user_id = ? AND access_credential_id = ?',
            [$userId, $credentialId]
        ) !== null;
    }

    /** Zugänge eines Benutzers, mit Angaben zur Webseite. @return list<array<string, mixed>> */
    public function forUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT c.id, c.type, c.host, c.port, c.username,
                    w.id AS website_id, w.name AS website_name, w.domain AS website_domain
             FROM user_website_access a
             JOIN access_credentials c ON c.id = a.access_credential_id
             JOIN websites w ON w.id = c.website_id
             WHERE a.user_id = ?
             ORDER BY w.name, c.type, c.username',
            [$userId]
        );
    }

    /** Benutzer, die einen bestimmten Zugang nutzen dürfen. @return list<array<string, mixed>> */
    public function usersForCredential(int $credentialId): array
    {
        return $this->fetchAll(
            'SELECT u.id, u.name, u.email, u.role
             FROM user_website_access a
             JOIN users u ON u.id = a.user_id
             WHERE a.access_credential_id = ?
             ORDER BY u.name',
            [$credentialId]
        );
    }
}
