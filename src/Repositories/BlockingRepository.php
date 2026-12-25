<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** IP- und Bot-Sperre je Webseite. */
final class BlockingRepository extends Repository
{
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_blocking WHERE website_id = ?', [$websiteId]);
    }

    /** @param list<string> $ips */
    public function save(int $websiteId, bool $tools, bool $seo, bool $ai, array $ips): void
    {
        $this->execute(
            'INSERT INTO website_blocking (website_id, block_tools, block_seo, block_ai, ips, updated_at) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET block_tools = excluded.block_tools, block_seo = excluded.block_seo,
                block_ai = excluded.block_ai, ips = excluded.ips, updated_at = excluded.updated_at',
            [$websiteId, (int) $tools, (int) $seo, (int) $ai, implode("\n", $ips), gmdate('Y-m-d H:i:s')]
        );
    }
}
