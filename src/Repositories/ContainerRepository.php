<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Eigene Docker-Container des Administrators. `settings` ist verschlüsselt. */
final class ContainerRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM containers ORDER BY name');
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM containers WHERE id = ?', [$id]);
    }

    public function nameTaken(string $name, int $ausser): bool
    {
        return $this->fetchOne('SELECT id FROM containers WHERE name = ? AND id <> ?', [$name, $ausser]) !== null;
    }

    public function create(string $name, string $image, string $settings): int
    {
        $this->execute('INSERT INTO containers (name, image, settings) VALUES (?, ?, ?)', [$name, $image, $settings]);

        return (int) ($this->fetchOne('SELECT id FROM containers WHERE name = ?', [$name])['id'] ?? 0);
    }

    public function update(int $id, string $name, string $image, string $settings): void
    {
        $this->execute('UPDATE containers SET name = ?, image = ?, settings = ? WHERE id = ?', [$name, $image, $settings, $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM containers WHERE id = ?', [$id]);
    }
}
