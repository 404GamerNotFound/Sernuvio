<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\DockerCatalog;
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
        $images = DockerApps::images();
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
            // Fertige Apps richtet man über ihre Kachel ein, dann stimmen Port und Umgebung
            'images' => $config['configured'] ? $images : array_values(array_filter($images, static fn (string $b): bool => DockerCatalog::keyOf($b) === null)),
            'state' => DockerApps::state($config['configured'], $status),
            'apps' => array_filter(DockerCatalog::apps(), static fn (array $app): bool => in_array($app['image'], $images, true)),
            'memoryMax' => DockerApps::memoryMax(),
            'cpuMax' => DockerApps::cpuMax(),
            'status' => $status,
            'statusError' => $fehler,
            'journal' => $journal,
        ]);
    }

    /** Alle Container des Servers und was freigegeben ist (nur Administratoren). */
    public function overview(array $params = []): void
    {
        $bereit = DockerApps::available();
        $stand = null;
        $fehler = '';
        if ($bereit) {
            try {
                $stand = DockerApps::overview();
            } catch (RuntimeException $e) {
                $fehler = $e->getMessage();
            }
        }
        View::render('settings/docker', [
            'title' => t('docker.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('docker.title')]],
            'ready' => $bereit,
            'images' => DockerApps::images(),
            'overview' => $stand,
            'error' => $fehler,
        ]);
    }

    /** Eine fertige App einrichten und starten. */
    public function install(array $params = []): void
    {
        $website = $this->website($params);
        try {
            $this->report(DockerApps::install($website, Input::text('app')), $website, t('docker.app_started'));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->back($website));
    }

    /** @param array{ok: bool, output: string, vhost: bool} $ergebnis @param array<string, mixed> $website */
    private function report(array $ergebnis, array $website, string $meldung): void
    {
        if ($ergebnis['ok']) {
            Flash::set('success', $meldung);
        } else {
            Flash::set('error', t('docker.service_failed'));
            Flash::set('output', $ergebnis['output']);
        }
        if ($ergebnis['vhost']) {
            VhostManager::refreshWithFlash((new WebsiteRepository())->find((int) $website['id']) ?? $website, 'docker.not_managed');
        }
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
            $aktion = Input::text('action');
            $this->report(DockerApps::service($website, $aktion), $website, t('docker.done_' . $aktion));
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
