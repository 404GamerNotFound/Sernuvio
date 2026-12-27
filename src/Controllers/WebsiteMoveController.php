<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteMove;
use Sernuvio\Repositories\WebsiteRepository;

/** Umzug einer Webseite auf einen anderen eigenen Server. Nur für Administratoren (Routen). */
final class WebsiteMoveController
{
    public function show(array $params = []): void
    {
        $site = $this->site($params);
        $ziele = WebsiteMove::targets($site);
        View::render('websites/move', [
            'title' => t('move.title'),
            'breadcrumb' => [['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $site['name'], 'url' => '/websites/' . (int) $site['id']], ['label' => t('move.title')]],
            'site' => $site,
            'targets' => $ziele,
            'state' => WebsiteMove::state((int) $site['id']),
            'current' => $site['hosting_server_id'] === null ? t('hosting.primary') : (string) (ClusterHosting::nodes()[(int) $site['hosting_server_id']]['name'] ?? t('hosting.unavailable')),
        ]);
    }

    public function start(array $params = []): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->site($params);
        try {
            WebsiteMove::start($site, Input::int('target'));
            AuditLog::record('website_moved', (string) $site['domain'], WebsiteMove::targets($site)[Input::int('target')] ?? '');
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/websites/' . (int) $site['id'] . '/move');
    }

    public function clean(array $params = []): void
    {
        $site = $this->site($params);
        try {
            $rest = WebsiteMove::clean($site);
            Flash::set('success', t('move.cleaned'));
            foreach ($rest as $hinweis) {
                Flash::set('info', $hinweis);
            }
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/websites/' . (int) $site['id'] . '/move');
    }

    /** @return array<string, mixed> */
    private function site(array $params): array
    {
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return $site;
    }
}
