<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** robots.txt je Webseite. */
final class RobotsRepository extends Repository
{
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_robots WHERE website_id = ?', [$websiteId]);
    }

    public function save(int $websiteId, string $mode, string $content, bool $noindex): void
    {
        $this->execute(
            'INSERT INTO website_robots (website_id, mode, content, noindex, updated_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET mode = excluded.mode, content = excluded.content,
                noindex = excluded.noindex, updated_at = excluded.updated_at',
            [$websiteId, $mode, $content, (int) $noindex, gmdate('Y-m-d H:i:s')]
        );
    }
}
