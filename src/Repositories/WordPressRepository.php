<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Einstellungen der WordPress-Verwaltung je Webseite. */
final class WordPressRepository extends Repository
{
    public const DEFAULTS = ['harden' => 0, 'xmlrpc' => 0, 'auto_update' => 'off', 'smart' => 1,
        'cron_task_id' => null, 'last_auto' => null];

    /** @return array<string, mixed> */
    public function forWebsite(int $websiteId): array
    {
        return ($this->fetchOne('SELECT * FROM wordpress_sites WHERE website_id = ?', [$websiteId]) ?? [])
            + self::DEFAULTS + ['website_id' => $websiteId];
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT * FROM wordpress_sites');
    }

    /** @param array<string, mixed> $werte nur die Spalten, die sich ändern */
    public function save(int $websiteId, array $werte): void
    {
        $neu = array_intersect_key($werte, self::DEFAULTS) + $this->forWebsite($websiteId);

        $this->execute(
            'INSERT INTO wordpress_sites (website_id, harden, xmlrpc, auto_update, smart, cron_task_id, last_auto, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET harden = excluded.harden, xmlrpc = excluded.xmlrpc,
                auto_update = excluded.auto_update, smart = excluded.smart, cron_task_id = excluded.cron_task_id,
                last_auto = excluded.last_auto, updated_at = excluded.updated_at',
            [$websiteId, (int) $neu['harden'], (int) $neu['xmlrpc'], (string) $neu['auto_update'], (int) $neu['smart'],
                $neu['cron_task_id'] === null ? null : (int) $neu['cron_task_id'], $neu['last_auto'], gmdate('Y-m-d H:i:s')]
        );
    }
}
