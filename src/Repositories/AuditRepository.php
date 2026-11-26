<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

final class AuditRepository extends Repository
{
    public function add(string $action, string $target, string $detail, ?int $userId, string $userEmail, string $ip): void
    {
        $this->execute(
            'INSERT INTO audit_log (action, target, detail, user_id, user_email, ip) VALUES (?, ?, ?, ?, ?, ?)',
            [$action, $target, $detail, $userId, $userEmail, $ip]
        );
    }

    /** @return list<array<string, mixed>> Neueste zuerst. */
    public function page(int $limit, int $offset): array
    {
        return $this->fetchAll(
            'SELECT * FROM audit_log ORDER BY id DESC LIMIT ? OFFSET ?',
            [$limit, $offset]
        );
    }

    public function count(): int
    {
        $row = $this->fetchOne('SELECT COUNT(*) AS anzahl FROM audit_log');

        return (int) ($row['anzahl'] ?? 0);
    }

    /** @param string $stichtag UTC, Format JJJJ-MM-TT HH:MM:SS. */
    public function prune(string $stichtag): int
    {
        return $this->execute('DELETE FROM audit_log WHERE created_at < ?', [$stichtag]);
    }
}
