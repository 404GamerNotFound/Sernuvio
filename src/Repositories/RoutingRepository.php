<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Weiterleitungen und Hotlink-Einstellungen einer Webseite. */
final class RoutingRepository extends Repository
{
    // --- Weiterleitungen ---------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function redirects(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT * FROM website_redirects WHERE website_id = ? ORDER BY source_path',
            [$websiteId]
        );
    }

    public function findRedirect(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM website_redirects WHERE id = ?', [$id]);
    }

    public function redirectExists(int $websiteId, string $sourcePath): bool
    {
        return $this->fetchOne(
            'SELECT id FROM website_redirects WHERE website_id = ? AND source_path = ?',
            [$websiteId, $sourcePath]
        ) !== null;
    }

    public function createRedirect(int $websiteId, string $sourcePath, string $targetUrl, int $statusCode): int
    {
        return $this->insert(
            'INSERT INTO website_redirects (website_id, source_path, target_url, status_code) VALUES (?, ?, ?, ?)',
            [$websiteId, $sourcePath, $targetUrl, $statusCode]
        );
    }

    public function deleteRedirect(int $id): bool
    {
        return $this->execute('DELETE FROM website_redirects WHERE id = ?', [$id]) > 0;
    }

    // --- Hotlink -----------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function hotlink(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_hotlink WHERE website_id = ?', [$websiteId]);
    }

    public function saveHotlink(int $websiteId, bool $enabled, string $allowedHosts): void
    {
        $this->execute(
            'INSERT INTO website_hotlink (website_id, enabled, allowed_hosts, updated_at)
             VALUES (?, ?, ?, datetime(\'now\'))
             ON CONFLICT(website_id) DO UPDATE SET
                enabled = excluded.enabled,
                allowed_hosts = excluded.allowed_hosts,
                updated_at = excluded.updated_at',
            [$websiteId, $enabled ? 1 : 0, $allowedHosts]
        );
    }

    // --- Fehlerseiten ------------------------------------------------------

    /** @return array<int, string> Code => HTML */
    public function errorPages(int $websiteId): array
    {
        $aus = [];

        foreach ($this->fetchAll(
            'SELECT status_code, html FROM website_error_pages WHERE website_id = ?',
            [$websiteId]
        ) as $zeile) {
            $aus[(int) $zeile['status_code']] = (string) $zeile['html'];
        }

        return $aus;
    }

    public function saveErrorPage(int $websiteId, int $code, string $html): void
    {
        $this->execute(
            'INSERT INTO website_error_pages (website_id, status_code, html, updated_at)
             VALUES (?, ?, ?, datetime(\'now\'))
             ON CONFLICT(website_id, status_code) DO UPDATE SET
                html = excluded.html,
                updated_at = excluded.updated_at',
            [$websiteId, $code, $html]
        );
    }

    public function deleteErrorPage(int $websiteId, int $code): bool
    {
        return $this->execute(
            'DELETE FROM website_error_pages WHERE website_id = ? AND status_code = ?',
            [$websiteId, $code]
        ) > 0;
    }
}
