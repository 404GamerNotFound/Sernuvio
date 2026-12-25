<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedCron;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Der Reiter Geplante Aufgaben für Webseiten auf einem Hosting-Knoten.
 *
 * Wie lokal für alle, die die Webseite sehen dürfen — hier Besitzer und
 * Administratoren, wie bei Dateien und Datenbanken auf dem Knoten.
 */
final class HostedCronController
{
    public static function available(array $site): bool
    {
        return $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])
            && (Auth::isAdmin() || (int) $site['owner_id'] === Auth::id());
    }

    /** @return array{cron: ?array<string, mixed>, cronError: ?string} */
    public static function panel(array $site): array
    {
        try {
            return ['cron' => HostedCron::normalize(ClusterHosting::request($site, 'cron-status', [], 3, 12)), 'cronError' => null];
        } catch (RuntimeException $error) {
            return ['cron' => null, 'cronError' => $error->getMessage()];
        }
    }

    public function store(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            // Die Paketgrenze kennt nur der Hauptserver. Mitgezählt werden die
            // Aufgaben dieser Webseite auf dem Knoten; die Zählung des Pakets
            // sieht sonst nur lokale Aufgaben.
            $count = HostedCron::normalize(ClusterHosting::request($site, 'cron-status'))['count'];
            $quote = PlanManager::withQuota($site, 'tasks', $count + 1);
            if ($quote !== '') {
                throw new RuntimeException($quote);
            }
            ClusterHosting::request($site, 'cron-store', self::fields());
            AuditLog::record('cron_created', (string) $site['domain'], Input::text('name'));
            Flash::set('success', t('flash.cron_created'));
        });
    }

    public function update(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'cron-update', ['task' => (int) ($params['task'] ?? 0)] + self::fields());
            Flash::set('success', t('flash.cron_saved'));
        });
    }

    public function toggle(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'cron-toggle', ['task' => (int) ($params['task'] ?? 0)]);
            Flash::set('success', t('flash.cron_saved'));
        });
    }

    public function start(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'cron-run', ['task' => (int) ($params['task'] ?? 0)]);
            Flash::set('success', t('flash.cron_started'));
        });
    }

    public function destroy(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'cron-delete', ['task' => (int) ($params['task'] ?? 0)]);
            AuditLog::record('cron_deleted', (string) $site['domain']);
            Flash::set('success', t('flash.cron_deleted'));
        });
    }

    public function runs(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        try {
            $data = ClusterHosting::request($site, 'cron-runs', ['task' => (int) ($params['task'] ?? 0)], 3, 15);
            $task = HostedCron::normalizeTask(($data['task'] ?? []) + ['problem' => '', 'runs' => []]);
            if ($task === null) {
                throw new RuntimeException(t('flash.cron_not_found'));
            }
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect(self::back($site));
        }
        View::render('cron/runs', [
            'title' => t('cron.history'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $site['name'], 'url' => self::back($site)],
                ['label' => t('cron.history')],
            ],
            'website' => $site,
            'task' => $task,
            'runs' => HostedCron::normalizeRuns($data['runs'] ?? []),
            'base' => '/websites/' . (int) $site['id'] . '/hosting/cron',
            'back' => self::back($site),
        ]);
    }

    /** @param callable(array<string, mixed>): void $action */
    private function run(array $params, callable $action): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        try {
            $action($site);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        unset($lock);
        Response::redirect(self::back($site));
    }

    private function site(array $params): ?array
    {
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !self::available($site)) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);
            return null;
        }

        return $site;
    }

    /** @return array<string, mixed> */
    private static function fields(): array
    {
        return [
            'name' => Input::text('name'), 'type' => 'url', 'target' => Input::text('target'),
            'arguments' => '', 'schedule' => Input::text('schedule'), 'enabled' => Input::bool('enabled'),
        ];
    }

    private static function back(array $site): string
    {
        return '/websites/' . (int) $site['id'] . '?tab=cron';
    }
}
