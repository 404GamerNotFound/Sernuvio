<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Einstellungen der PHP-Anwendung (Laravel) je Webseite. */
final class PhpAppRepository extends Repository
{
    /** @return array{worker: bool, scheduler: bool, queues: string, memory: int, migrate_on_deploy: bool, deploy_after_git: bool, configured: bool} */
    public function forWebsite(int $websiteId): array
    {
        $zeile = $this->fetchOne('SELECT * FROM website_phpapp WHERE website_id = ?', [$websiteId]);

        return [
            'worker' => (int) ($zeile['worker'] ?? 0) === 1,
            'scheduler' => (int) ($zeile['scheduler'] ?? 0) === 1,
            'queues' => (string) ($zeile['queues'] ?? ''),
            'memory' => (int) ($zeile['memory'] ?? 256),
            'migrate_on_deploy' => (int) ($zeile['migrate_on_deploy'] ?? 1) === 1,
            'deploy_after_git' => (int) ($zeile['deploy_after_git'] ?? 1) === 1,
            'configured' => $zeile !== null,
        ];
    }

    /** @param array{worker: bool, scheduler: bool, queues: string, memory: int, migrate_on_deploy: bool, deploy_after_git: bool} $werte */
    public function save(int $websiteId, array $werte): void
    {
        $this->execute(
            'INSERT INTO website_phpapp (website_id, worker, scheduler, queues, memory, migrate_on_deploy, deploy_after_git, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(website_id) DO UPDATE SET worker = excluded.worker, scheduler = excluded.scheduler,
                queues = excluded.queues, memory = excluded.memory, migrate_on_deploy = excluded.migrate_on_deploy,
                deploy_after_git = excluded.deploy_after_git, updated_at = excluded.updated_at',
            [$websiteId, (int) $werte['worker'], (int) $werte['scheduler'], $werte['queues'], $werte['memory'],
                (int) $werte['migrate_on_deploy'], (int) $werte['deploy_after_git'], gmdate('Y-m-d H:i:s')]
        );
    }

    public function delete(int $websiteId): void
    {
        $this->execute('DELETE FROM website_phpapp WHERE website_id = ?', [$websiteId]);
    }
}
