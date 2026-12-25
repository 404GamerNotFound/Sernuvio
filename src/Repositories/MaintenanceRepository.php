<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Wartungsmodus je Webseite (Core\MaintenanceMode). */
final class MaintenanceRepository extends Repository
{
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_maintenance WHERE website_id = ?', [$websiteId]);
    }

    /** @param list<string> $ips */
    public function save(int $websiteId, bool $enabled, array $ips): void
    {
        $this->execute(
            'INSERT INTO website_maintenance (website_id, enabled, ips, updated_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET enabled = excluded.enabled, ips = excluded.ips,
                updated_at = excluded.updated_at',
            [$websiteId, (int) $enabled, implode("\n", $ips), gmdate('Y-m-d H:i:s')]
        );
    }
}
