<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Spieleserver mit SteamCMD. `settings` ist verschlüsselt, siehe SteamManager. */
final class SteamRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM steam_servers ORDER BY name, id');
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM steam_servers WHERE id = ?', [$id]);
    }

    /** @param int $minId Nummern, die es auf dem Server schon gibt, werden übersprungen */
    public function create(string $name, string $game, int $memoryMb, int $cpu, string $settings, int $minId): int
    {
        $naechste = max($minId, (int) ($this->fetchOne('SELECT COALESCE(MAX(id), 0) AS n FROM steam_servers')['n'] ?? 0)) + 1;
        $this->insert('INSERT INTO steam_servers (id, name, game, memory_mb, cpu, settings) VALUES (?, ?, ?, ?, ?, ?)', [$naechste, $name, $game, $memoryMb, $cpu, $settings]);

        return $naechste;
    }

    public function update(int $id, string $name, int $memoryMb, int $cpu, string $settings): void
    {
        $this->execute('UPDATE steam_servers SET name = ?, memory_mb = ?, cpu = ?, settings = ? WHERE id = ?', [$name, $memoryMb, $cpu, $settings, $id]);
    }

    public function markDeleting(int $id, bool $deleting = true): void
    {
        $this->execute('UPDATE steam_servers SET deleting = ? WHERE id = ?', [$deleting ? 1 : 0, $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM steam_servers WHERE id = ?', [$id]);
    }

    /** Wie viele es sind, für die Meldung an sernuvio.de (UsageReport). */
    public function total(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS n FROM steam_servers WHERE deleting = 0')['n'];
    }
}
