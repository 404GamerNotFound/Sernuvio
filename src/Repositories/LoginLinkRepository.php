<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class LoginLinkRepository extends Repository
{
    public function add(string $hash, int $userId, int $expiresAt): void
    {
        $this->execute('DELETE FROM login_links WHERE expires_at < ?', [time()]);
        $this->execute('INSERT INTO login_links (token_hash, user_id, expires_at) VALUES (?, ?, ?)', [$hash, $userId, $expiresAt]);
    }

    /** Einlösen: Nur wer die Zeile löscht, bekommt das Konto. Zwei gleichzeitige Aufrufe gewinnen also nicht beide. */
    public function take(string $hash, int $now): ?int
    {
        $zeile = $this->fetchOne('SELECT user_id FROM login_links WHERE token_hash = ? AND expires_at >= ?', [$hash, $now]);

        return $zeile !== null && $this->execute('DELETE FROM login_links WHERE token_hash = ?', [$hash]) > 0 ? (int) $zeile['user_id'] : null;
    }
}
