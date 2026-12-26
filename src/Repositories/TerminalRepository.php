<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/**
 * Die Spur der Terminalsitzungen.
 *
 * @see database/migrations/025_terminal.sql
 */
final class TerminalRepository extends Repository
{
    /** @param array<string, mixed> $meta */
    public function record(string $token, array $meta, string $account = '', string $node = ''): int
    {
        return $this->insert(
            'INSERT INTO terminal_sessions (token, user_id, website_id, domain, mode, account, node, ip)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $token,
                (int) $meta['user_id'],
                (int) $meta['website_id'],
                (string) $meta['domain'],
                (string) $meta['mode'],
                $account,
                $node,
                // Nur die Adresse, von der aus geöffnet wurde. Ohne sie ist
                // die Spur im Zweifelsfall wertlos.
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            ]
        );
    }

    public function close(string $token, string $grund): bool
    {
        return $this->execute(
            "UPDATE terminal_sessions SET closed_at = datetime('now'), reason = ?
             WHERE token = ? AND closed_at IS NULL",
            [$grund, $token]
        ) > 0;
    }

    public function countForUser(int $userId): int
    {
        return (int) ($this->fetchOne(
            'SELECT COUNT(*) AS anzahl FROM terminal_sessions WHERE user_id = ? AND closed_at IS NULL',
            [$userId]
        )['anzahl'] ?? 0);
    }

    public function countOpen(): int
    {
        return (int) ($this->fetchOne(
            'SELECT COUNT(*) AS anzahl FROM terminal_sessions WHERE closed_at IS NULL'
        )['anzahl'] ?? 0);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 50): array
    {
        return $this->fetchAll(
            'SELECT * FROM terminal_sessions ORDER BY id DESC LIMIT ?',
            [max(1, min(500, $limit))]
        );
    }

    /**
     * Sitzungen schließen, deren Arbeiter nicht mehr lebt.
     *
     * Ohne das zählte eine Sitzung, deren Prozess bei einem Neustart des
     * Servers verschwunden ist, für immer gegen die Obergrenze — und nach
     * drei Neustarts könnte ein Konto kein Terminal mehr öffnen, ohne dass
     * irgendwo stünde, warum.
     */
    public function prune(): void
    {
        $this->execute(
            "UPDATE terminal_sessions SET closed_at = datetime('now'), reason = 'stale'
             WHERE closed_at IS NULL
               AND opened_at < datetime('now', '-' || ? || ' seconds')",
            [\Sernuvio\Core\Terminal::MAX_SECONDS + 300]
        );
    }

    /** Beendete Sitzungen, die älter sind als das Ereignisprotokoll. */
    public function forget(int $days): void
    {
        $this->execute("DELETE FROM terminal_sessions WHERE closed_at IS NOT NULL AND opened_at < datetime('now', ?)",
            ['-' . max(30, $days) . ' days']);
    }
}
