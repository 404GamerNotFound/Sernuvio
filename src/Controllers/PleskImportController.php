<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PleskImport;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Umzug aus Plesk (nur Administratoren, die Routen tragen admin: true).
 * Drei Schritte auf einer Seite: verbinden, Bestand lesen, übernehmen.
 */
final class PleskImportController
{
    private const BACK = '/import/plesk';

    public function index(array $params = []): void
    {
        $source = PleskImport::source();
        $inventory = PleskImport::cachedInventory();
        $websites = new WebsiteRepository();
        foreach ($inventory['sites'] as &$site) {
            $site['exists'] = is_array($site) && $websites->findByDomain((string) ($site['domain'] ?? '')) !== null;
        }
        unset($site);
        $import = new PleskImport();
        $jobs = $import->jobs();

        View::render('import/plesk', [
            'title' => t('plesk.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('plesk.title')]],
            'source' => $source,
            'fingerprints' => $source['trusted'] ? [] : PleskImport::fingerprints($source['known_hosts']),
            'inventory' => $inventory,
            'jobs' => $jobs,
            'busy' => array_filter($jobs, static fn (array $job): bool => in_array($job['status'],
                [PleskImport::JOB_PENDING, PleskImport::JOB_RUNNING], true)) !== [],
            'users' => (new UserRepository())->all(),
        ]);
    }

    public function source(array $params = []): void
    {
        $this->attempt(static function (): void {
            PleskImport::configure(strtolower(trim(Input::text('host'))), Input::int('port') ?: 22, trim(Input::text('user')) ?: 'root');
            Flash::set('success', t('plesk.configured'));
        });
    }

    public function trust(array $params = []): void
    {
        $this->attempt(static function (): void {
            PleskImport::trust();
            Flash::set('success', t('plesk.trusted'));
        });
    }

    public function check(array $params = []): void
    {
        $this->attempt(static function (): void {
            Flash::set('success', t('plesk.check_ok', ['version' => PleskImport::check()]));
        });
    }

    public function forget(array $params = []): void
    {
        PleskImport::forget();
        Flash::set('success', t('plesk.forgotten'));
        Response::redirect(self::BACK);
    }

    public function inventory(array $params = []): void
    {
        $this->attempt(static function (): void {
            $sites = PleskImport::inventory();
            Flash::set('success', t('plesk.inventory_read', ['count' => count($sites)]));
        });
    }

    public function start(array $params = []): void
    {
        $this->attempt(static function (): void {
            $parts = array_values(array_intersect(PleskImport::PARTS, (array) ($_POST['parts'] ?? [])));
            $domains = array_values(array_filter((array) ($_POST['domains'] ?? []), 'is_string'));
            $owner = Input::int('owner');
            if ($parts === [] || $domains === []) {
                throw new RuntimeException(t('plesk.invalid_selection'));
            }
            if ($owner < -1 || ($owner > 0 && (new UserRepository())->find($owner) === null)) {
                throw new RuntimeException(t('plesk.invalid_selection'));
            }
            $known = array_column(PleskImport::cachedInventory()['sites'], 'domain');
            $import = new PleskImport();
            $queued = 0;
            foreach ($domains as $domain) {
                if (!in_array($domain, $known, true) || $import->hasUnfinishedJob($domain)) {
                    continue;
                }
                $import->createJob($domain, $parts, $owner);
                AuditLog::record('plesk_import_started', $domain, implode(',', $parts));
                $queued++;
            }
            if ($queued === 0) {
                throw new RuntimeException(t('plesk.nothing_queued'));
            }
            $import->startWorker();
            Flash::set('success', t('plesk.queued', ['count' => $queued]));
        });
    }

    private function attempt(callable $action): void
    {
        try {
            $action();
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        } catch (Throwable $error) {
            error_log('Sernuvio Plesk import: ' . $error->getMessage());
            Flash::set('error', t('plesk.failed'));
        }
        Response::redirect(self::BACK);
    }
}
