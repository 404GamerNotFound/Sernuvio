<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Eigene Firewall-Regeln des Servers. */
final class FirewallRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM firewall_rules ORDER BY action DESC, id');
    }

    public function count(): int
    {
        return (int) ($this->fetchOne('SELECT COUNT(*) AS n FROM firewall_rules')['n'] ?? 0);
    }

    public function add(string $action, string $source, string $ports, string $proto, string $service, string $note): int
    {
        return $this->insert(
            'INSERT INTO firewall_rules (action, source, ports, proto, service, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$action, $source, $ports, $proto, $service, $note, gmdate('Y-m-d H:i:s')]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM firewall_rules WHERE id = ?', [$id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM firewall_rules WHERE id = ?', [$id]);
    }
}
