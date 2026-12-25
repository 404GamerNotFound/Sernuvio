<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Docker-Container einer isolierten Webseite (`/websites/{id}/docker`).
 * Alles synchron: Starten, Stoppen, Image holen gehen über sernuvio-docker.
 */
final class DockerController
{
    public function show(array $params = []): void
    {
        $website = $this->website($params);
        $bereit = DockerApps::allowedOnWebsite($website) && DockerApps::available();
        $config = DockerApps::config($website);
        $status = null;
        $fehler = '';
        $journal = null;
        if ($bereit && $config['configured']) {
            try {
                $status = DockerApps::status($website);
                if (Input::query('journal') === '1') {
                    $journal = mb_substr(DockerApps::logs($website), -60000);
                }
            } catch (RuntimeException $e) {
                $fehler = $e->getMessage();
            }
        }

        View::render('docker/index', [
            'title' => t('docker.title'),
            'breadcrumb' => [
                ['label' => t('nav.websites'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('docker.title')],
            ],
            'website' => $website,
            'ready' => $bereit,
            'reason' => DockerApps::unavailableReason($website),
            'config' => $config,
            'images' => DockerApps::images(),
            'memoryMax' => DockerApps::memoryMax(),
            'cpuMax' => DockerApps::cpuMax(),
            'status' => $status,
            'statusError' => $fehler,
            'journal' => $journal,
        ]);
    }

    public function config(array $params = []): void
    {
        $website = $this->website($params);
        try {
            $hinweis = DockerApps::saveConfig($website, Input::text('image'), Input::int('internal_port'), Input::int('memory'),
                (float) str_replace(',', '.', Input::text('cpus')), Input::raw('env'));
            if ($hinweis !== '') {
                Flash::set('error', t('docker.saved_restart_failed'));
                Flash::set('output', $hinweis);
            } else {
                Flash::set('success', t('docker.saved'));
            }
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->back($website));
    }

    public function service(array $params = []): void
    {
        $website = $this->website($params);
        try {
            $ergebnis = DockerApps::service($website, Input::text('action'));
            if ($ergebnis['ok']) {
                Flash::set('success', t('docker.done_' . Input::text('action')));
            } else {
                Flash::set('error', t('docker.service_failed'));
                Flash::set('output', $ergebnis['output']);
            }
            if ($ergebnis['vhost']) {
                VhostManager::refreshWithFlash((new WebsiteRepository())->find((int) $website['id']) ?? $website, 'docker.not_managed');
            }
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->back($website));
    }

    /** @return array<string, mixed> */
    private function website(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        // Nicht vorhanden und nicht erlaubt sehen gleich aus
        if ($website === null || !DockerApps::allowedOnWebsite($website)) {
            Flash::set('error', t('docker.not_allowed'));
            Response::redirect('/websites');
        }

        return $website;
    }

    private function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . '/docker';
    }
}
