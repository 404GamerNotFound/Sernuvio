<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\CronManager;
use Sernuvio\Core\Repository;

/** Geplante Aufgaben und ihr Verlauf. */
final class CronRepository extends Repository
{
    /** @return list<array<string, mixed>> */
    public function forWebsite(int $websiteId): array
    {
        return $this->fetchAll(
            'SELECT * FROM cron_tasks WHERE website_id = ? ORDER BY name, id',
            [$websiteId]
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM cron_tasks WHERE id = ?', [$id]);
    }

    /** Adressen geplanter Aufrufe auf die neue Domain umstellen. */
    public function renameDomain(int $websiteId, string $old, string $new): void
    {
        foreach ($this->fetchAll("SELECT id, target FROM cron_tasks WHERE website_id = ? AND type = 'url'", [$websiteId]) as $z) {
            $neu = preg_replace('#^(https?://)' . preg_quote($old, '#') . '(?=[/?]|$)#i', '${1}' . $new, (string) $z['target']);
            if ($neu !== null && $neu !== $z['target']) {
                $this->execute('UPDATE cron_tasks SET target = ? WHERE id = ?', [$neu, (int) $z['id']]);
            }
        }
    }

    /** Eine Aufgabe samt der Webseite, zu der sie gehört. */
    public function findWithWebsite(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT t.*, w.domain, w.origin_domain, w.document_root, w.php_version, w.aliases, w.ssl_enabled, w.status AS website_status
             FROM cron_tasks t JOIN websites w ON w.id = t.website_id
             WHERE t.id = ?',
            [$id]
        );
    }

    /**
     * Alle eingeschalteten Aufgaben, die der Planer prüfen muss, samt den
     * Angaben der Webseite. Angehaltene Webseiten bleiben außen vor.
     *
     * @return list<array<string, mixed>>
     */
    public function dueCandidates(): array
    {
        return $this->fetchAll(
            'SELECT t.*, w.domain, w.origin_domain, w.document_root, w.php_version, w.aliases, w.ssl_enabled, w.status AS website_status
             FROM cron_tasks t JOIN websites w ON w.id = t.website_id
             WHERE t.enabled = 1 AND w.status = \'active\'
             ORDER BY t.id'
        );
    }

    /**
     * Alle Aufgaben, die der Benutzer sehen darf, samt Name und Adresse der Webseite.
     * Ohne Benutzer (null) alle. Sichtbar ist eine Webseite wie in WebsiteRepository::allForUser.
     *
     * @return list<array<string, mixed>>
     */
    public function overview(?int $userId): array
    {
        $select = 'SELECT t.*, w.name AS website_name, w.domain AS website_domain, w.status AS website_status
                   FROM cron_tasks t JOIN websites w ON w.id = t.website_id';
        $order = ' ORDER BY w.name, t.name, t.id';

        if ($userId === null) {
            return $this->fetchAll($select . $order);
        }

        return $this->fetchAll(
            $select . ' WHERE w.owner_id = ?
                OR EXISTS (
                    SELECT 1 FROM access_credentials c
                    JOIN user_website_access a ON a.access_credential_id = c.id
                    WHERE c.website_id = w.id AND a.user_id = ?
                )' . $order,
            [$userId, $userId]
        );
    }

    public function countForWebsite(int $websiteId): int
    {
        return (int) $this->fetchOne(
            'SELECT COUNT(*) AS c FROM cron_tasks WHERE website_id = ?',
            [$websiteId]
        )['c'];
    }

    public function countAll(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS c FROM cron_tasks')['c'];
    }

    public function create(
        int $websiteId,
        string $name,
        string $type,
        string $target,
        string $arguments,
        string $schedule,
        bool $enabled
    ): int {
        return $this->insert(
            'INSERT INTO cron_tasks (website_id, name, type, target, arguments, schedule, enabled, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$websiteId, $name, $type, $target, $arguments, $schedule, $enabled ? 1 : 0, CronManager::stamp()]
        );
    }

    public function update(
        int $id,
        string $name,
        string $type,
        string $target,
        string $arguments,
        string $schedule,
        bool $enabled
    ): bool {
        return $this->execute(
            'UPDATE cron_tasks
             SET name = ?, type = ?, target = ?, arguments = ?, schedule = ?, enabled = ?
             WHERE id = ?',
            [$name, $type, $target, $arguments, $schedule, $enabled ? 1 : 0, $id]
        ) > 0;
    }

    public function setEnabled(int $id, bool $enabled): bool
    {
        return $this->execute(
            'UPDATE cron_tasks SET enabled = ? WHERE id = ?',
            [$enabled ? 1 : 0, $id]
        ) > 0;
    }

    public function delete(int $id): bool
    {
        return $this->execute('DELETE FROM cron_tasks WHERE id = ?', [$id]) > 0;
    }

    /**
     * Belegt eine Aufgabe für einen Lauf. false heißt: sie läuft schon.
     * Die Bedingung steht in der Abfrage selbst, damit zwei Planer, die sich
     * überholen, nicht beide starten.
     */
    public function claim(int $id, string $startedAt): bool
    {
        return $this->execute(
            'UPDATE cron_tasks SET running_since = ? WHERE id = ? AND running_since IS NULL',
            [$startedAt, $id]
        ) > 0;
    }

    public function release(int $id, string $status, ?int $exitCode, int $durationMs, string $finishedAt): bool
    {
        return $this->execute(
            'UPDATE cron_tasks
             SET running_since = NULL, last_run_at = ?, last_status = ?, last_exit_code = ?, last_duration_ms = ?
             WHERE id = ?',
            [$finishedAt, $status, $exitCode, $durationMs, $id]
        ) > 0;
    }

    /** Hängengebliebene Läufe freigeben, etwa nach einem Neustart des Servers. */
    public function releaseStale(string $before): int
    {
        $count = $this->execute(
            'UPDATE cron_tasks SET running_since = NULL, last_status = ?
             WHERE running_since IS NOT NULL AND running_since < ?',
            [CronManager::STATUS_TIMEOUT, $before]
        );

        $this->execute(
            'UPDATE cron_runs SET status = ?, finished_at = ?
             WHERE status = ? AND started_at < ?',
            [CronManager::STATUS_TIMEOUT, CronManager::stamp(), CronManager::STATUS_RUNNING, $before]
        );

        return $count;
    }

    // --- Verlauf -----------------------------------------------------------

    public function startRun(int $taskId, string $startedAt, string $source): int
    {
        return $this->insert(
            'INSERT INTO cron_runs (task_id, started_at, status, source) VALUES (?, ?, ?, ?)',
            [$taskId, $startedAt, CronManager::STATUS_RUNNING, $source]
        );
    }

    public function finishRun(
        int $runId,
        string $status,
        ?int $exitCode,
        int $durationMs,
        string $output,
        string $finishedAt
    ): bool {
        return $this->execute(
            'UPDATE cron_runs
             SET status = ?, exit_code = ?, duration_ms = ?, output = ?, finished_at = ?
             WHERE id = ?',
            [$status, $exitCode, $durationMs, $output, $finishedAt, $runId]
        ) > 0;
    }

    /** @return list<array<string, mixed>> */
    public function runs(int $taskId, int $limit = 10): array
    {
        return $this->fetchAll(
            'SELECT * FROM cron_runs WHERE task_id = ? ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)),
            [$taskId]
        );
    }

    /** Läufe aller Aufgaben einer Webseite, für die Übersicht im Tab. */
    public function recentRuns(int $websiteId, int $limit = 10): array
    {
        return $this->fetchAll(
            'SELECT r.*, t.name FROM cron_runs r
             JOIN cron_tasks t ON t.id = r.task_id
             WHERE t.website_id = ?
             ORDER BY r.id DESC LIMIT ' . max(1, min(100, $limit)),
            [$websiteId]
        );
    }

    /** Alte Läufe wegräumen; je Aufgabe bleiben die jüngsten. */
    public function pruneRuns(int $taskId, int $keep): int
    {
        return $this->execute(
            'DELETE FROM cron_runs WHERE task_id = ? AND id NOT IN (
                SELECT id FROM cron_runs WHERE task_id = ? ORDER BY id DESC LIMIT ' . max(1, $keep) . '
             )',
            [$taskId, $taskId]
        );
    }

    /** @return list<array<string, mixed>> eingeschaltete Aufgaben, deren letzter Lauf scheiterte */
    public function failing(): array
    {
        return $this->fetchAll("SELECT id, website_id, name FROM cron_tasks WHERE enabled = 1 AND last_status IN ('failed', 'timeout') ORDER BY id");
    }
}
