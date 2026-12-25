<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Node.js-Anwendungen: eine Zeile je Webseite. */
final class NodeAppRepository extends Repository
{
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM node_apps WHERE website_id = ?', [$websiteId]);
    }

    /** Belegte Ports — Node.js und Docker teilen sich den Bereich. @return list<int> */
    public function usedPorts(): array
    {
        return array_map(static fn (array $zeile): int => (int) $zeile['port'],
            $this->fetchAll('SELECT port FROM node_apps UNION SELECT port FROM docker_apps ORDER BY port'));
    }

    /** Der kleinste freie Port im Bereich, oder null. */
    public function freePort(int $min, int $max): ?int
    {
        $belegt = array_flip($this->usedPorts());
        for ($port = $min; $port <= $max; $port++) {
            if (!isset($belegt[$port])) {
                return $port;
            }
        }

        return null;
    }

    /**
     * Anlegen oder ändern. Der Port bleibt beim Ändern, wie er ist.
     *
     * @param array{app_dir: string, mode: string, entry: string, script: string, memory: int, env: string} $daten
     */
    public function save(int $websiteId, array $daten, int $port): void
    {
        $jetzt = gmdate('Y-m-d H:i:s');
        $this->execute(
            'INSERT INTO node_apps (website_id, app_dir, mode, entry, script, port, memory, env, enabled, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET app_dir = excluded.app_dir, mode = excluded.mode,
                entry = excluded.entry, script = excluded.script, memory = excluded.memory,
                env = excluded.env, updated_at = excluded.updated_at',
            [$websiteId, $daten['app_dir'], $daten['mode'], $daten['entry'], $daten['script'], $port,
                $daten['memory'], $daten['env'], $jetzt, $jetzt]
        );
    }

    public function setEnabled(int $websiteId, bool $enabled): void
    {
        $this->execute('UPDATE node_apps SET enabled = ?, updated_at = ? WHERE website_id = ?',
            [$enabled ? 1 : 0, gmdate('Y-m-d H:i:s'), $websiteId]);
    }

    public function delete(int $websiteId): void
    {
        $this->execute('DELETE FROM node_apps WHERE website_id = ?', [$websiteId]);
    }
}
