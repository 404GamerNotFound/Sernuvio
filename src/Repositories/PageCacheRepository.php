<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Seiten-Cache je Webseite. */
final class PageCacheRepository extends Repository
{
    /** @return array{website_id: int, enabled: int, minutes: int, gen: int} */
    public function forWebsite(int $websiteId): array
    {
        $zeile = $this->fetchOne('SELECT * FROM website_cache WHERE website_id = ?', [$websiteId]) ?? [];

        return ['website_id' => $websiteId, 'enabled' => (int) ($zeile['enabled'] ?? 0),
            'minutes' => (int) ($zeile['minutes'] ?? 10), 'gen' => (int) ($zeile['gen'] ?? 0)];
    }

    /** @param array<string, int> $werte */
    public function save(int $websiteId, array $werte): void
    {
        $neu = array_intersect_key($werte, ['enabled' => 1, 'minutes' => 1, 'gen' => 1]) + $this->forWebsite($websiteId);
        $this->execute(
            'INSERT INTO website_cache (website_id, enabled, minutes, gen, updated_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET enabled = excluded.enabled, minutes = excluded.minutes,
                gen = excluded.gen, updated_at = excluded.updated_at',
            [$websiteId, (int) $neu['enabled'], (int) $neu['minutes'], (int) $neu['gen'], gmdate('Y-m-d H:i:s')]
        );
    }
}
