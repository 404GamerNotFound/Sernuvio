<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\BackupManager;
use Sernuvio\Core\Repository;

/** Sicherungen einer Webseite und die Vorgänge, die dazu gehören. */
final class BackupRepository extends Repository
{
    // --- Archive -----------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT * FROM backups WHERE website_id = ? ORDER BY id DESC',
            [$websiteId]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM backups WHERE id = ?', [$id]);
    }

    public function countForWebsite(int $websiteId): int
    {
        $zeile = $this->fetchOne('SELECT COUNT(*) AS anzahl FROM backups WHERE website_id = ?', [$websiteId]);

        return (int) ($zeile['anzahl'] ?? 0);
    }

    /** Zeitstempel der jüngsten Sicherung. Grundlage für den Zeitplan. */
    public function lastCreatedAt(int $websiteId): ?string
    {
        $zeile = $this->fetchOne(
            'SELECT created_at FROM backups WHERE website_id = ? ORDER BY id DESC LIMIT 1',
            [$websiteId]
        );

        $wert = (string) ($zeile['created_at'] ?? '');

        return $wert === '' ? null : $wert;
    }

    /** @param list<string> $databases */
    public function create(
        int $websiteId,
        string $filename,
        int $size,
        array $contents,
        array $databases,
        string $source,
        string $createdAt
    ): int {
        return $this->insert(
            'INSERT INTO backups (website_id, filename, size_bytes, contents, databases, source, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $websiteId,
                $filename,
                $size,
                implode(',', $contents),
                implode(',', $databases),
                $source,
                $createdAt,
            ]
        );
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM backups WHERE id = ?', [$id]) > 0;
    }

    /**
     * Was über die Aufbewahrung hinausgeht, von alt nach neu.
     *
     * @return list<array<string, mixed>>
     */
    public function beyondKeep(int $websiteId, int $keep): array
    {
        return $this->fetchAll(
            'SELECT * FROM backups WHERE website_id = ?
             AND id NOT IN (
                SELECT id FROM backups WHERE website_id = ? ORDER BY id DESC LIMIT ' . max(0, $keep) . '
             )
             ORDER BY id',
            [$websiteId, $websiteId]
        );
    }

    public function beyondSourceKeep(int $websiteId, string $source, int $keep): array
    {
        $backups = $this->fetchAll(
            'SELECT id, filename FROM backups WHERE website_id = ? AND source = ? ORDER BY id DESC',
            [$websiteId, $source]
        );

        return array_slice($backups, max(1, $keep));
    }

    // --- Vorgänge ----------------------------------------------------------

    /** @return list<array<string, mixed>> */
    public function jobs(int $websiteId, int $limit = 10): array
    {
        return $this->fetchAll(
            'SELECT * FROM backup_jobs WHERE website_id = ? ORDER BY id DESC LIMIT '
                . max(1, min(100, $limit)),
            [$websiteId]
        );
    }

    public function findJob(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM backup_jobs WHERE id = ?', [$id]);
    }

    /** Läuft gerade irgendwo eine Sicherung oder Wiederherstellung? */
    public function anyRunning(): bool
    {
        return $this->fetchOne("SELECT id FROM backup_jobs WHERE status IN ('pending', 'running') LIMIT 1") !== null;
    }

    /** Der Vorgang samt der Webseite, zu der er gehört. Der Arbeiter lädt beides in einem Zug. */
    public function findJobWithWebsite(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT j.*, w.domain, w.origin_domain, w.document_root, w.status AS website_status,
                    w.backup_keep, w.backup_schedule
             FROM backup_jobs j JOIN websites w ON w.id = j.website_id
             WHERE j.id = ?',
            [$id]
        );
    }

    public function hasRunningJob(int $websiteId): bool
    {
        $zeile = $this->fetchOne(
            'SELECT id FROM backup_jobs WHERE website_id = ? AND status = ? LIMIT 1',
            [$websiteId, BackupManager::STATUS_RUNNING]
        );

        return $zeile !== null;
    }

    /** @param list<string> $scope */
    public function startJob(
        int $websiteId,
        string $action,
        array $scope,
        string $source,
        string $startedAt,
        ?int $backupId = null,
        bool $clean = false,
        array $paths = [],
        ?array $onlyDatabases = null
    ): int {
        // Teilweise wiederherstellen: Pfade und Datenbanken als JSON, sonst wie bisher
        if ($paths !== [] || $onlyDatabases !== null) {
            return $this->insert(
                'INSERT INTO backup_jobs (website_id, backup_id, action, scope, clean, status, source, started_at, paths, only_databases)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$websiteId, $backupId, $action, implode(',', $scope), 0, BackupManager::STATUS_RUNNING, $source, $startedAt,
                    $paths === [] ? '' : (string) json_encode(array_values($paths), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $onlyDatabases === null ? '' : (string) json_encode(array_values($onlyDatabases))]
            );
        }

        return $this->insert(
            'INSERT INTO backup_jobs (website_id, backup_id, action, scope, clean, status, source, started_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $websiteId,
                $backupId,
                $action,
                implode(',', $scope),
                $clean ? 1 : 0,
                BackupManager::STATUS_RUNNING,
                $source,
                $startedAt,
            ]
        );
    }

    public function finishJob(int $id, string $status, string $message, int $durationMs, string $finishedAt): bool
    {
        return $this->execute(
            'UPDATE backup_jobs SET status = ?, message = ?, duration_ms = ?, finished_at = ? WHERE id = ?',
            [$status, $message, $durationMs, $finishedAt, $id]
        ) > 0;
    }

    /**
     * Hängengebliebene Vorgänge freigeben. Ein Arbeiter, den es zerlegt hat,
     * soll die Oberfläche nicht für immer als "läuft" dastehen lassen.
     */
    public function releaseStaleJobs(string $aelterAls): int
    {
        return $this->execute(
            'UPDATE backup_jobs SET status = ?, message = ?, finished_at = ?
             WHERE status = ? AND started_at < ?',
            [
                BackupManager::STATUS_FAILED,
                'Abgebrochen: der Vorgang hat sich nicht mehr gemeldet.',
                $aelterAls,
                BackupManager::STATUS_RUNNING,
                $aelterAls,
            ]
        );
    }

    public function pruneJobs(int $websiteId, int $keep): int
    {
        return $this->execute(
            'DELETE FROM backup_jobs WHERE website_id = ? AND id NOT IN (
                SELECT id FROM backup_jobs WHERE website_id = ? ORDER BY id DESC LIMIT ' . max(1, $keep) . '
             )',
            [$websiteId, $websiteId]
        );
    }

    // --- Zeitplan ----------------------------------------------------------

    /**
     * Webseiten mit Zeitplan, samt dem Zeitpunkt ihrer jüngsten Sicherung.
     *
     * @return list<array<string, mixed>>
     */
    public function scheduled(): array
    {
        return $this->fetchAll(
            "SELECT w.*, (SELECT b.created_at FROM backups b WHERE b.website_id = w.id ORDER BY b.id DESC LIMIT 1)
                    AS last_backup_at
             FROM websites w
             WHERE w.backup_schedule <> '' AND w.status = 'active'
             ORDER BY w.id"
        );
    }

    /** @return list<array<string, mixed>> Webseiten, deren jüngster Vorgang scheiterte */
    public function lastFailed(): array
    {
        return $this->fetchAll("SELECT j.website_id, j.message FROM backup_jobs j
             JOIN (SELECT website_id, MAX(id) AS id FROM backup_jobs WHERE action = 'create' GROUP BY website_id) x ON x.id = j.id
             WHERE j.status = 'failed'");
    }
}
