<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Zugangsschlüssel der API. Der Schlüssel selbst steht nirgends, nur sein Hash. */
final class ApiTokenRepository extends Repository
{
    /** @return list<array<string, mixed>> ohne Hash, für die Kontoseite */
    public function forUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT id, name, lookup, scope, kind, terminal, expires_at, last_used_at, last_used_ip, created_at
             FROM api_tokens WHERE user_id = ? ORDER BY id DESC',
            [$userId]
        );
    }

    public function findByLookup(string $lookup): ?array
    {
        return $this->fetchOne('SELECT * FROM api_tokens WHERE lookup = ?', [$lookup]);
    }

    /** Auf der Kontoseite angelegte Schlüssel; App-Anmeldungen haben eine eigene Grenze. */
    public function countForUser(int $userId): int
    {
        return (int) ($this->fetchOne(
            "SELECT COUNT(*) AS c FROM api_tokens WHERE user_id = ? AND kind = 'manual'",
            [$userId]
        )['c'] ?? 0);
    }

    /**
     * Schlüssel für eine angemeldete App. Ein früherer Schlüssel desselben Geräts
     * wird ersetzt; über die Höchstzahl hinaus fallen die ältesten App-Schlüssel weg.
     */
    public function createForApp(int $userId, string $name, string $device, string $lookup, string $hash, string $scope,
        ?string $expiresAt, int $sessionVersion, string $now, int $keep): int
    {
        if ($device !== '') {
            $this->execute("DELETE FROM api_tokens WHERE user_id = ? AND kind = 'app' AND device = ?", [$userId, $device]);
        }
        $id = $this->insert(
            "INSERT INTO api_tokens (user_id, name, lookup, token_hash, scope, expires_at, created_at, kind, device, session_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'app', ?, ?)",
            [$userId, $name, $lookup, $hash, $scope, $expiresAt, $now, $device, $sessionVersion]
        );
        $alte = $this->fetchAll(
            "SELECT id FROM api_tokens WHERE user_id = ? AND kind = 'app' ORDER BY id DESC",
            [$userId]
        );
        foreach (array_slice($alte, max(1, $keep)) as $row) {
            $this->execute('DELETE FROM api_tokens WHERE id = ?', [(int) $row['id']]);
        }

        return $id;
    }

    public function create(int $userId, string $name, string $lookup, string $hash, string $scope, ?string $expiresAt, string $now): int
    {
        return $this->insert(
            'INSERT INTO api_tokens (user_id, name, lookup, token_hash, scope, expires_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $name, $lookup, $hash, $scope, $expiresAt, $now]
        );
    }

    /** Alle Schlüssel eines Kontos, nach dem Zurücksetzen des Passworts. */
    public function deleteAll(int $userId): void
    {
        $this->execute('DELETE FROM api_tokens WHERE user_id = ?', [$userId]);
    }

    public function delete(int $id, int $userId): bool
    {
        return $this->execute('DELETE FROM api_tokens WHERE id = ? AND user_id = ?', [$id, $userId]) > 0;
    }

    /** Terminal für eine angemeldete App freigeben oder sperren. */
    public function setTerminal(int $id, int $userId, bool $allowed): bool
    {
        return $this->execute("UPDATE api_tokens SET terminal = ? WHERE id = ? AND user_id = ? AND kind = 'app' AND scope = 'write'",
            [$allowed ? 1 : 0, $id, $userId]) > 0;
    }

    /** Den eigenen Schlüssel zurückgeben (Abmelden einer App). */
    public function revoke(int $id): void
    {
        $this->execute('DELETE FROM api_tokens WHERE id = ?', [$id]);
    }

    /** Nach einem Passwortwechsel in der App: ihr eigener Schlüssel übernimmt den neuen Stand des Kontos. */
    public function refreshSessionVersion(int $id): void
    {
        $this->execute('UPDATE api_tokens SET session_version = (SELECT session_version FROM users WHERE users.id = api_tokens.user_id)
            WHERE id = ? AND kind = \'app\'', [$id]);
    }

    /** Höchstens einmal je Minute schreiben: jeder Abruf wäre sonst ein Schreibzugriff auf SQLite. */
    public function touch(int $id, string $now, string $ip): void
    {
        $this->execute(
            "UPDATE api_tokens SET last_used_at = ?, last_used_ip = ?
             WHERE id = ? AND (last_used_at IS NULL OR last_used_at < datetime(?, '-60 seconds'))",
            [$now, $ip, $id, $now]
        );
    }
}
