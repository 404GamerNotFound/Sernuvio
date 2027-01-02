<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Offene Aufnahmen neuer Server und was beim Entfernen eines Servers im Weg steht. */
final class ClusterJoinRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM cluster_joins ORDER BY expires_at DESC, id');
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        return $this->fetchOne('SELECT * FROM cluster_joins WHERE id = ?', [$id]);
    }

    public function create(string $id, string $name, string $endpoint, string $hash, string $code, int $expires): void
    {
        $this->execute("INSERT INTO cluster_joins (id, name, endpoint, state, secret_hash, code, data, error, expires_at) VALUES (?, ?, ?, 'open', ?, ?, '{}', '', ?)",
            [$id, $name, $endpoint, $hash, $code, $expires]);
    }

    /**
     * Übergang nur aus einem der erlaubten Zustände: Zwei Server mit demselben Code oder zwei Klicks gleichzeitig
     * kommen so nicht beide durch.
     *
     * @param list<string> $from @param array<string, mixed> $data
     */
    public function move(string $id, array $from, string $to, array $data, string $error, int $expires, ?int $server = null): bool
    {
        return $this->execute('UPDATE cluster_joins SET state = ?, data = ?, error = ?, expires_at = ?, server_id = ?, code = ? WHERE id = ? AND state IN ('
            . implode(', ', array_fill(0, count($from), '?')) . ')',
            [$to, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $error, $expires, $server, '', $id, ...$from]) === 1;
    }

    public function delete(string $id): void
    {
        $this->execute('DELETE FROM cluster_joins WHERE id = ?', [$id]);
    }

    public function prune(int $before): void
    {
        $this->execute('DELETE FROM cluster_joins WHERE expires_at < ?', [$before]);
    }

    /** @return array<string, mixed>|null */
    public function server(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM sync_servers WHERE id = ?', [$id]);
    }

    public function serverIdAt(string $address): ?int
    {
        $zeile = $this->fetchOne('SELECT id FROM sync_servers WHERE address = ?', [$address]);

        return $zeile === null ? null : (int) $zeile['id'];
    }

    public function addServer(string $name, string $address, int $port, string $hostKey): int
    {
        $this->execute('INSERT INTO sync_servers (name, address, port, host_key, joined) VALUES (?, ?, ?, ?, 1)', [$name, $address, $port, $hostKey]);

        return (int) $this->serverIdAt($address);
    }

    public function rename(int $id, string $name): void
    {
        $this->execute('UPDATE sync_servers SET name = ? WHERE id = ?', [$name, $id]);
    }

    public function deleteServer(int $id): void
    {
        $this->execute('DELETE FROM sync_servers WHERE id = ?', [$id]);
    }

    /** @return array{websites: int, users: int, copies: int} was noch an diesem Server hängt */
    public function usage(int $id): array
    {
        $zahl = fn (string $sql): int => (int) ($this->fetchOne($sql, [$id])['n'] ?? 0);

        return ['websites' => $zahl('SELECT COUNT(*) AS n FROM websites WHERE hosting_server_id = ?'),
            'users' => $zahl('SELECT COUNT(*) AS n FROM users WHERE hosting_server_id = ?'),
            'copies' => $zahl('SELECT COUNT(*) AS n FROM website_sync_targets WHERE server_id = ?')];
    }
}
