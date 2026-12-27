<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Docker-Container: eine Zeile je Webseite. */
final class DockerAppRepository extends Repository
{
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM docker_apps WHERE website_id = ?', [$websiteId]);
    }

    /** @return array<int, array<string, mixed>> Nummer der Webseite → Zeile */
    public function all(): array
    {
        return array_column($this->fetchAll('SELECT * FROM docker_apps ORDER BY website_id'), null, 'website_id');
    }

    /** @param array{image: string, internal_port: int, memory: int, cpus: float, env: string} $daten */
    public function save(int $websiteId, array $daten, int $port): void
    {
        $jetzt = gmdate('Y-m-d H:i:s');
        $this->execute(
            'INSERT INTO docker_apps (website_id, image, internal_port, port, memory, cpus, env, enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET image = excluded.image, internal_port = excluded.internal_port,
                memory = excluded.memory, cpus = excluded.cpus, env = excluded.env, updated_at = excluded.updated_at',
            [$websiteId, $daten['image'], $daten['internal_port'], $port, $daten['memory'], $daten['cpus'], $daten['env'], $jetzt, $jetzt]
        );
    }

    public function setEnabled(int $websiteId, bool $an): void
    {
        $this->execute('UPDATE docker_apps SET enabled = ?, updated_at = ? WHERE website_id = ?', [$an ? 1 : 0, gmdate('Y-m-d H:i:s'), $websiteId]);
    }

    public function delete(int $websiteId): void
    {
        $this->execute('DELETE FROM docker_apps WHERE website_id = ?', [$websiteId]);
    }
}
