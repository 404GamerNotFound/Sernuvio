<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;
use Sernuvio\Core\Waf;

final class WebsiteRepository extends Repository
{
    /** Zählt die Zugänge pro Webseite, damit die Übersichtskarten sie anzeigen können. */
    private const WITH_COUNTS = 'w.*,
        (SELECT COUNT(*) FROM access_credentials c WHERE c.website_id = w.id) AS credential_count';

    /** Alle Webseiten. Nur für Administratoren. @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->fetchAll('SELECT ' . self::WITH_COUNTS . ' FROM websites w ORDER BY w.name');
    }

    /**
     * Webseiten, für die dem Benutzer mindestens ein Zugang zugewiesen ist.
     * @return list<array<string, mixed>>
     */
    public function allForUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT DISTINCT ' . self::WITH_COUNTS . '
             FROM websites w
             WHERE w.owner_id = ?
                OR EXISTS (
                    SELECT 1 FROM access_credentials c
                    JOIN user_website_access a ON a.access_credential_id = c.id
                    WHERE c.website_id = w.id AND a.user_id = ?
                )
             ORDER BY w.name',
            [$userId, $userId]
        );
    }

    /**
     * Webseiten, die diesem Konto gehören.
     * @return list<array<string, mixed>>
     */
    public function ownedBy(int $userId): array
    {
        return $this->fetchAll(
            'SELECT ' . self::WITH_COUNTS . ' FROM websites w WHERE w.owner_id = ? ORDER BY w.name',
            [$userId]
        );
    }

    /** Unterordner als Webstamm ('' oder 'public'), siehe PhpApp. */
    public function setWebDir(int $id, string $webDir): bool
    {
        return $this->execute('UPDATE websites SET web_dir = ? WHERE id = ?', [$webDir, $id]) > 0;
    }

    public function setOwner(int $id, ?int $ownerId): bool
    {
        return $this->execute('UPDATE websites SET owner_id = ? WHERE id = ?', [$ownerId, $id]) > 0;
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT ' . self::WITH_COUNTS . ' FROM websites w WHERE w.id = ?', [$id]);
    }

    public function findByDomain(string $domain): ?array
    {
        return $this->fetchOne('SELECT * FROM websites WHERE domain = ?', [$domain]);
    }

    public function findHosted(string $key): ?array
    {
        return $this->fetchOne('SELECT * FROM websites WHERE hosting_key = ?', [$key]);
    }

    public function reserveHosted(string $name, string $domain, string $key, ?int $owner, ?int $server, ?string $cms = null): int
    {
        \Sernuvio\Core\License::guard();
        $local = $server === null;
        return $this->insert(
            "INSERT INTO websites (name, domain, owner_id, hosting_server_id, hosting_key, document_root, status, vhost_managed, hosted_cms)
             VALUES (?, ?, ?, ?, ?, ?, 'suspended', ?, ?)",
            [$name, $domain, $owner, $server, $key, $local ? \Sernuvio\Core\Hosting::documentRoot($domain) : '', (int) $local, $cms]
        );
    }

    public function publishHosted(int $id, string $root, string $version): void
    {
        $this->execute(
            "UPDATE websites SET document_root = ?, php_version = ?, status = 'active' WHERE id = ? AND (hosting_key IS NOT NULL OR status = 'suspended')",
            [$root, $version, $id]
        );
    }

    /** Wie find(), aber nur wenn der Benutzer Zugriff auf die Webseite hat. */
    public function findForUser(int $id, int $userId): ?array
    {
        return $this->fetchOne(
            'SELECT ' . self::WITH_COUNTS . '
             FROM websites w
             WHERE w.id = ?
               AND (w.owner_id = ?
                    OR EXISTS (
                        SELECT 1 FROM access_credentials c
                        JOIN user_website_access a ON a.access_credential_id = c.id
                        WHERE c.website_id = w.id AND a.user_id = ?
                    ))',
            [$id, $userId, $userId]
        );
    }

    public function create(
        string $name,
        string $domain,
        string $documentRoot,
        string $aliases = '',
        bool $vhostManaged = false,
        bool $sslEnabled = false,
        string $phpVersion = '',
        string $status = 'active'
    ): int {
        \Sernuvio\Core\License::guard();

        return $this->insert(
            'INSERT INTO websites (name, domain, document_root, aliases, vhost_managed, ssl_enabled, php_version, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$name, $domain, $documentRoot, $aliases, $vhostManaged ? 1 : 0, $sslEnabled ? 1 : 0, $phpVersion, $status]
        );
    }

    /** @param array<string, mixed> $settings */
    public function updateSettings(int $id, array $settings): bool
    {
        return $this->execute(
            'UPDATE websites
             SET name = ?, php_version = ?, ssl_enabled = ?, status = ?, document_root = ?,
                 aliases = ?, vhost_managed = ?, waf_mode = ?, fpm_pool = ?, auto_ssl_next = 0, auto_ssl_tries = 0
             WHERE id = ?',
            [
                (string) $settings['name'],
                (string) $settings['php_version'],
                $settings['ssl_enabled'] ? 1 : 0,
                (string) $settings['status'],
                (string) $settings['document_root'],
                (string) $settings['aliases'],
                $settings['vhost_managed'] ? 1 : 0,
                Waf::normalize($settings['waf_mode'] ?? null),
                !empty($settings['fpm_pool']) ? 1 : 0,
                $id,
            ]
        ) > 0;
    }

    /** Matomo-Seite einer Webseite und ein Prüfwert ihrer Adressen (Core\Analytics). */
    public function setAnalytics(int $id, int $siteId, string $urlsHash): void
    {
        $this->execute('UPDATE websites SET analytics_site_id = ?, analytics_urls = ? WHERE id = ?', [$siteId, $urlsHash, $id]);
    }

    /** PHP-Version und eigener Pool, aus dem Reiter PHP. */
    public function updatePhp(int $id, string $version, bool $fpmPool): void
    {
        $this->execute('UPDATE websites SET php_version = ?, fpm_pool = ? WHERE id = ?', [$version, $fpmPool ? 1 : 0, $id]);
    }

    public function activateIsolation(int $id, string $previous, string $root, string $version): void
    {
        $changed = $this->execute(
            "UPDATE websites SET document_root = ?, php_version = ?
             WHERE id = ? AND document_root = ? AND status = 'suspended' AND vhost_managed = 1",
            [$root, $version, $id, $previous]
        );
        if ($changed !== 1) {
            throw new \RuntimeException(t('isolation.website_changed'));
        }
    }

    /** Zeitplan und Aufbewahrung der Sicherungen. */
    public function updateBackupSettings(int $id, string $schedule, int $keep): bool
    {
        return $this->execute(
            'UPDATE websites SET backup_schedule = ?, backup_keep = ? WHERE id = ?',
            [$schedule, $keep, $id]
        ) > 0;
    }

    /** Webserver-Konfiguration von Sernuvio verwalten lassen (oder nicht). */
    /** @param array<string, mixed> $site aus WebsiteRename::renamed() */
    public function rename(int $id, array $site): void
    {
        $this->execute('UPDATE websites SET domain = ?, aliases = ?, origin_domain = ?, document_root = ?, ssl_enabled = ?,
            name = CASE WHEN name = domain THEN ? ELSE name END WHERE id = ?',
            [$site['domain'], $site['aliases'], $site['origin_domain'], $site['document_root'], (int) $site['ssl_enabled'], $site['domain'], $id]);
    }

    /** Nach einem gescheiterten Umzug hierher: Die Webseite liegt weiter auf ihrem Hosting-Server. @param array<string, mixed> $row */
    public function restoreRemote(int $id, array $row): void
    {
        $this->execute('UPDATE websites SET hosting_server_id = ?, document_root = ?, vhost_managed = ?, status = ?, php_version = ?, aliases = ?, waf_mode = ?, ssl_enabled = ?, web_dir = ? WHERE id = ?',
            [$row['hosting_server_id'], $row['document_root'], $row['vhost_managed'], $row['status'], $row['php_version'], $row['aliases'], $row['waf_mode'], $row['ssl_enabled'], $row['web_dir'], $id]);
    }

    public function setVhostManaged(int $id, bool $managed): void
    {
        $this->execute('UPDATE websites SET vhost_managed = ? WHERE id = ?', [$managed ? 1 : 0, $id]);
    }

    /** HTTPS von selbst, ab sofort oder nicht mehr (Core\AutoCertificate). */
    public function setAutoSsl(int $id, bool $enabled): void
    {
        $this->execute("UPDATE websites SET auto_ssl = ?, auto_ssl_next = 0, auto_ssl_tries = 0, auto_ssl_note = '' WHERE id = ?", [$enabled ? 1 : 0, $id]);
    }

    /** @return list<array<string, mixed>> Webseiten dieses Servers, bei denen ein Versuch ansteht */
    public function autoSslDue(int $now, int $limit): array
    {
        return $this->fetchAll(
            "SELECT * FROM websites WHERE auto_ssl = 1 AND auto_ssl_next <= ? AND status = 'active' AND vhost_managed = 1
             AND hosting_server_id IS NULL ORDER BY auto_ssl_next, id LIMIT " . max(1, $limit),
            [$now]
        );
    }

    public function autoSslResult(int $id, int $next, int $tries, string $note): void
    {
        $this->execute('UPDATE websites SET auto_ssl_next = ?, auto_ssl_tries = ?, auto_ssl_note = ? WHERE id = ?', [$next, $tries, mb_substr($note, 0, 255), $id]);
    }

    public function setSslEnabled(int $id, bool $enabled = true): void
    {
        $this->execute('UPDATE websites SET ssl_enabled = ? WHERE id = ?', [$enabled ? 1 : 0, $id]);
    }

    /** Die sechs Quoten einer Webseite. @param array<string, int> $werte */
    /** Setzt nur den Status (active oder suspended). Die Serverkonfiguration folgt beim Schreiben. */
    /** Zusammen mit dem Konto angehalten: Beim Freischalten geht nur an, was vorher lief. */
    public function markSuspendedByAccount(int $id, bool $marked): void
    {
        $this->execute('UPDATE websites SET suspended_by_account = ? WHERE id = ?', [$marked ? 1 : 0, $id]);
    }

    public function setStatus(int $id, string $status): bool
    {
        return $this->execute('UPDATE websites SET status = ? WHERE id = ?', [$status, $id]) > 0;
    }

    /** Aktion bei erreichtem Traffic-Limit, siehe QuotaManager::TRAFFIC_ACTIONS. */
    public function updateBackupRemote(int $id, string $url, string $user, string $secret): bool
    {
        return $this->execute(
            'UPDATE websites SET backup_remote_url = ?, backup_remote_user = ?, backup_remote_secret = ? WHERE id = ?',
            [$url, $user, $secret, $id]
        ) > 0;
    }

    public function updateBackupCopyDir(int $id, string $dir): bool
    {
        return $this->execute('UPDATE websites SET backup_copy_dir = ? WHERE id = ?', [$dir, $id]) > 0;
    }

    public function updateTrafficAction(int $id, string $aktion): bool
    {
        return $this->execute('UPDATE websites SET traffic_action = ? WHERE id = ?', [$aktion, $id]) > 0;
    }

    /** Prozessor und Arbeitsspeicher; null = aus dem Paket. */
    public function setLimits(int $id, ?int $cpu, ?int $memory): void
    {
        $this->execute('UPDATE websites SET quota_cpu_percent = ?, quota_memory_mb = ?, limits_retry_at = 0 WHERE id = ?', [$cpu, $memory, $id]);
    }

    /** Auf einem Hosting-Server: Die Grenzen kommen vom Hauptserver, der eigene Planer rechnet nicht mit. */
    public function limitsFixed(int $id, bool $fixed): void
    {
        $this->execute('UPDATE websites SET limits_fixed = ? WHERE id = ?', [$fixed ? 1 : 0, $id]);
    }

    public function limitsApplied(int $id, string $stand, int $retryAt): void
    {
        $this->execute('UPDATE websites SET limits_applied = ?, limits_retry_at = ? WHERE id = ?', [$stand, $retryAt, $id]);
    }

    public function updateQuotas(int $id, array $werte): bool
    {
        return $this->execute(
            'UPDATE websites
             SET quota_disk_mb = ?, quota_db_mb = ?, quota_traffic_mb = ?,
                 quota_databases = ?, quota_credentials = ?, quota_tasks = ?
             WHERE id = ?',
            [
                (int) $werte['quota_disk_mb'],
                (int) $werte['quota_db_mb'],
                (int) $werte['quota_traffic_mb'],
                (int) $werte['quota_databases'],
                (int) $werte['quota_credentials'],
                (int) $werte['quota_tasks'],
                $id,
            ]
        ) > 0;
    }

    /** Pfad der Unterseite für das Vorschaubild. Die Prüfung liegt bei ScreenshotManager::pathProblem(). */
    public function updateScreenshotPath(int $id, string $pfad): bool
    {
        return $this->execute('UPDATE websites SET screenshot_path = ? WHERE id = ?', [$pfad, $id]) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM websites WHERE id = ?', [$id]) > 0;
    }

    /** Wie viele es sind, für die Meldung an sernuvio.de (UsageReport). */
    public function total(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS n FROM websites')['n'];
    }
}
