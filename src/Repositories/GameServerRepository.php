<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Crypto;
use Sernuvio\Core\Repository;

/** Verbindungseinstellungen für Pterodactyl und die angelegten Spieleserver. */
final class GameServerRepository extends Repository
{
    /** @return array<string, mixed> */
    public function settings(): array
    {
        return $this->fetchOne('SELECT * FROM game_panel_settings WHERE id = 1') ?? [];
    }

    /** @param array<string, mixed> $v */
    public function saveSettings(array $v): void
    {
        $this->execute(
            'UPDATE game_panel_settings SET
                enabled = ?, base_url = ?, api_key = ?, client_api_key = ?, owner_user_id = ?,
                location_id = ?, port_range = ?, updated_at = ?
             WHERE id = 1',
            [
                (int) $v['enabled'], (string) $v['base_url'], (string) $v['api_key'], $v['client_api_key'],
                (int) $v['owner_user_id'], (int) $v['location_id'], (string) $v['port_range'],
                (string) $v['updated_at'],
            ]
        );
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM game_servers ORDER BY id DESC');
    }

    public function forOwner(int $owner): array
    {
        return $this->fetchAll('SELECT * FROM game_servers WHERE owner_id = ? ORDER BY id DESC', [$owner]);
    }

    public function hasOwned(int $owner): bool
    {
        return $this->fetchOne('SELECT id FROM game_servers WHERE owner_id = ? LIMIT 1', [$owner]) !== null;
    }

    public function ownsIdentifier(int $owner, string $identifier): bool
    {
        return $this->fetchOne('SELECT id FROM game_servers WHERE owner_id = ? AND identifier = ? LIMIT 1', [$owner, $identifier]) !== null;
    }

    public function ownedByUuid(string $uuid): ?array
    {
        return $this->fetchOne('SELECT * FROM game_servers WHERE ptero_uuid = ? AND owner_id IS NOT NULL', [$uuid]);
    }

    public function usage(int $owner, int $exclude = 0): array
    {
        return array_map('intval', $this->fetchOne(
            'SELECT COUNT(*) AS max_games, COALESCE(SUM(memory_mb), 0) AS max_game_memory_mb,
                COALESCE(SUM(disk_mb), 0) AS max_game_disk_mb, COALESCE(SUM(cpu_percent), 0) AS max_game_cpu_percent
             FROM game_servers WHERE owner_id = ? AND id <> ?', [$owner, $exclude],
        ));
    }

    public function pending(int $owner): ?array
    {
        return $this->fetchOne('SELECT * FROM game_provisions WHERE owner_id = ?', [$owner]);
    }

    /** Der Auftrag liegt verschlüsselt: In den Variablen stehen Schlüssel und Kennwörter. @return array<string, mixed> */
    public static function payload(array $pending): array
    {
        $text = (string) $pending['payload'];

        // Aufträge aus der Zeit vor 0.29.1 liegen im Klartext
        return json_decode(str_starts_with($text, '{') ? $text : Crypto::decrypt($text), true, 32, JSON_THROW_ON_ERROR);
    }

    public function reserve(int $owner, string $externalId, string $panel, array $payload, array $record): void
    {
        $this->execute('INSERT INTO game_provisions (owner_id, external_id, panel_url, payload, record) VALUES (?, ?, ?, ?, ?)', [
            $owner, $externalId, $panel, Crypto::encrypt(json_encode($payload, JSON_THROW_ON_ERROR)), json_encode($record, JSON_THROW_ON_ERROR),
        ]);
    }

    public function release(string $externalId): void
    {
        $this->execute('DELETE FROM game_provisions WHERE external_id = ?', [$externalId]);
    }

    public function complete(string $externalId, array $server): void
    {
        $this->transaction(function () use ($externalId, $server): void {
            $this->insertServer($server);
            $this->release($externalId);
        });
    }

    /** @param array<string, mixed> $v */
    public function insertServer(array $v): int
    {
        return $this->insert(
            'INSERT INTO game_servers (ptero_server_id, identifier, name, egg_id, egg_name,
                memory_mb, disk_mb, cpu_percent, created_by, created_at, owner_id, ptero_uuid)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (int) $v['ptero_server_id'], (string) $v['identifier'], (string) $v['name'],
                (int) $v['egg_id'], (string) $v['egg_name'], (int) $v['memory_mb'],
                (int) $v['disk_mb'], (int) $v['cpu_percent'], (int) $v['created_by'],
                (string) $v['created_at'],
                $v['owner_id'] ?? null, $v['ptero_uuid'] ?? null,
            ]
        );
    }

    public function setResourceUsage(int $id, int $memory, int $disk, int $cpu): void
    {
        $this->execute('UPDATE game_servers SET memory_mb = ?, disk_mb = ?, cpu_percent = ? WHERE id = ?', [$memory, $disk, $cpu, $id]);
    }

    public function removeServer(int $panelId, string $identifier): void
    {
        $this->execute('DELETE FROM game_servers WHERE ptero_server_id = ? AND identifier = ?', [$panelId, $identifier]);
    }

    /** Wie viele es sind, für die Meldung an sernuvio.de (UsageReport). */
    public function total(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS n FROM game_servers')['n'];
    }
}
