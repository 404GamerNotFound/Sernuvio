<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Sicherheits-Header je Webseite. */
final class SecurityHeaderRepository extends Repository
{
    /** @return array<string, mixed>|null */
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_headers WHERE website_id = ?', [$websiteId]);
    }

    public function save(int $websiteId, string $preset, bool $hsts): void
    {
        $this->execute('INSERT INTO website_headers (website_id, preset, hsts, updated_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(website_id) DO UPDATE SET preset = excluded.preset, hsts = excluded.hsts, updated_at = excluded.updated_at',
            [$websiteId, $preset, $hsts ? 1 : 0, gmdate('Y-m-d H:i:s')]);
    }
}
