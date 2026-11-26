<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Gemessene Belegung je Webseite. Eine Zeile je Webseite, wird überschrieben. */
final class UsageRepository extends Repository
{
    public function find(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_usage WHERE website_id = ?', [$websiteId]);
    }

    /** @param array<string, mixed> $werte */
    public function store(int $websiteId, array $werte): void
    {
        $this->execute(
            'INSERT INTO website_usage
                (website_id, disk_bytes, disk_files, db_bytes, backup_bytes, measured_at, duration_ms)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (website_id) DO UPDATE SET
                 disk_bytes = excluded.disk_bytes,
                 disk_files = excluded.disk_files,
                 db_bytes = excluded.db_bytes,
                 backup_bytes = excluded.backup_bytes,
                 measured_at = excluded.measured_at,
                 duration_ms = excluded.duration_ms',
            [
                $websiteId,
                (int) ($werte['disk_bytes'] ?? 0),
                (int) ($werte['disk_files'] ?? 0),
                (int) ($werte['db_bytes'] ?? 0),
                (int) ($werte['backup_bytes'] ?? 0),
                (string) ($werte['measured_at'] ?? ''),
                (int) ($werte['duration_ms'] ?? 0),
            ]
        );
    }

    /**
     * Alle Webseiten samt ihrer gemessenen Belegung — für die Übersicht.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->fetchAll(
            'SELECT w.*, u.disk_bytes, u.disk_files, u.db_bytes, u.backup_bytes, u.measured_at
             FROM websites w LEFT JOIN website_usage u ON u.website_id = w.id
             ORDER BY w.name'
        );
    }

    /**
     * Die Webseite, deren Messung am längsten her ist. Noch nie gemessene
     * zuerst — sonst zeigte die Oberfläche bei einer neuen Webseite ewig null.
     *
     * @return ?array<string, mixed>
     */
    public function oldest(string $aelterAls): ?array
    {
        return $this->fetchOne(
            "SELECT w.*, u.measured_at
             FROM websites w LEFT JOIN website_usage u ON u.website_id = w.id
             WHERE w.status = 'active' AND (u.measured_at IS NULL OR u.measured_at < ?)
             ORDER BY (u.measured_at IS NULL) DESC, u.measured_at
             LIMIT 1",
            [$aelterAls]
        );
    }

    public function delete(int $websiteId): bool
    {
        return $this->execute('DELETE FROM website_usage WHERE website_id = ?', [$websiteId]) > 0;
    }
}
