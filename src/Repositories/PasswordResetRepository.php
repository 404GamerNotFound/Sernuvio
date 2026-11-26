<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/**
 * Die Links zum Zurücksetzen des Passworts.
 *
 * @see database/migrations/033_password_resets.sql
 */
final class PasswordResetRepository extends Repository
{
    /** Wie lange ein Link gilt, in Minuten. */
    public const LIFETIME_MINUTES = 60;

    /** Höchstens so viele Links je Konto in einer Stunde. */
    public const MAX_PER_HOUR = 3;

    public function recentCount(int $userId): int
    {
        $zeile = $this->fetchOne(
            "SELECT COUNT(*) AS n FROM password_resets WHERE user_id = ? AND created_at > datetime('now', '-1 hour')",
            [$userId]
        );

        return (int) ($zeile['n'] ?? 0);
    }

    public function create(int $userId, string $hash): void
    {
        // Abgelaufene Einträge gleich mit aufräumen, sonst wächst die Tabelle ewig.
        $this->execute("DELETE FROM password_resets WHERE created_at < datetime('now', '-1 day')");
        $this->execute('INSERT INTO password_resets (token_hash, user_id) VALUES (?, ?)', [$hash, $userId]);
    }

    /** Der Eintrag, solange er unbenutzt und nicht abgelaufen ist. @return array<string, mixed>|null */
    public function findActive(string $hash): ?array
    {
        return $this->fetchOne(
            "SELECT p.user_id, u.email FROM password_resets p
             JOIN users u ON u.id = p.user_id
             WHERE p.token_hash = ? AND p.used_at IS NULL
               AND p.created_at > datetime('now', ?)",
            [$hash, '-' . self::LIFETIME_MINUTES . ' minutes']
        );
    }

    /** True nur für den Aufruf, der den Eintrag tatsächlich verbraucht. Zwei Einlösungen gehen nie beide durch. */
    public function consume(string $hash): bool
    {
        return $this->execute(
            "UPDATE password_resets SET used_at = datetime('now') WHERE token_hash = ? AND used_at IS NULL",
            [$hash]
        ) === 1;
    }

    /** Alle offenen Links des Kontos entwerten, etwa nach einem erfolgreichen Zurücksetzen. */
    public function invalidateOpen(int $userId): void
    {
        $this->execute(
            "UPDATE password_resets SET used_at = datetime('now') WHERE user_id = ? AND used_at IS NULL",
            [$userId]
        );
    }
}
