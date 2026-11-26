<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\App;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\ClusterSetup;
use Sernuvio\Core\ClusterSetupPreflight;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

final class ClusterSetupController
{
    private const PATH = '/settings/system/cluster';
    private const DRAFT = 'cluster_setup';
    private const EXTENSION_DRAFT = 'cluster_extension';

    public function show(array $params = []): void
    {
        $step = Input::query('step');
        $current = $this->installedCluster();
        if ($current !== null) {
            $review = $step === 'review';
            $server = $this->extensionDraft($current);
            if ($review && $server === null) {
                Response::redirect(self::PATH);
            }
            $this->renderExtension($current, $server, $review);
            return;
        }

        $this->render(in_array($step, ['infrastructure', 'review'], true) ? $step : 'servers');
    }

    public function save(array $params = []): void
    {
        $step = Input::text('step');
        $current = $this->installedCluster();
        if ($current !== null) {
            $this->saveExtension($current, $step);
            return;
        }

        $saved = $_SESSION[self::DRAFT] ?? [];

        if ($step === 'servers') {
            $count = count($saved['servers'] ?? $this->defaults()['servers']);
            $servers = ClusterSetup::serverInput($_POST['servers'] ?? null, $count);
            $resize = Input::text('resize');
            if ($resize === 'add' || ($resize === 'remove' && $count > ClusterSetup::MIN_SERVERS)) {
                if ($resize === 'add') {
                    $servers[] = $this->nextServer($servers);
                } else {
                    array_pop($servers);
                }
                $_SESSION[self::DRAFT]['servers'] = $servers;
                unset($_SESSION[self::DRAFT]['servers_ready']);
                Response::redirect(self::PATH);
            }

            $errors = ClusterSetup::serverErrors($servers);
            if ($errors !== []) {
                $this->render('servers', $servers, null, $errors);
                return;
            }

            $_SESSION[self::DRAFT]['servers'] = $servers;
            $_SESSION[self::DRAFT]['servers_ready'] = true;
            Response::redirect(self::PATH . '?step=infrastructure');
        }

        if (empty($saved['servers_ready'])) {
            Response::redirect(self::PATH);
        }

        if ($step === 'infrastructure') {
            $infrastructure = ClusterSetup::infrastructureInput($_POST['infrastructure'] ?? null);
            $errors = ClusterSetup::infrastructureErrors($infrastructure);
            if ($errors !== []) {
                $this->render('infrastructure', null, $infrastructure, $errors);
                return;
            }

            $_SESSION[self::DRAFT]['infrastructure'] = $infrastructure;
            Response::redirect(self::PATH . '?step=review');
        }

        if ($step === 'download' && isset($saved['infrastructure'])) {
            $this->download(ClusterSetup::configuration($saved['servers'], $saved['infrastructure']));
            return;
        }

        Response::redirect(self::PATH . '?step=infrastructure');
    }

    private function installedCluster(): ?array
    {
        $current = (array) App::config('cluster', []);

        return ClusterRuntime::enabled() && ClusterSetup::formFor($current)['servers'] !== [] ? $current : null;
    }

    private function saveExtension(array $current, string $step): void
    {
        if ($step === 'servers') {
            $server = ClusterSetup::serverInput($_POST['servers'] ?? null, 1)[0];
            $existing = ClusterSetup::formFor($current)['servers'];
            $errors = ClusterSetup::serverErrors([...$existing, $server])[count($existing)] ?? [];
            if ($errors !== []) {
                $this->renderExtension($current, $server, false, [0 => $errors]);
                return;
            }

            $_SESSION[self::EXTENSION_DRAFT] = [
                'base' => hash('sha256', ClusterSetup::json($current)),
                'server' => $server,
            ];
            Response::redirect(self::PATH . '?step=review');
        }

        $server = $this->extensionDraft($current);
        if ($step === 'download' && $server !== null) {
            $this->download(ClusterSetup::withServer($current, $server));
            return;
        }

        Response::redirect(self::PATH);
    }

    private function extensionDraft(array $current): ?array
    {
        $saved = $_SESSION[self::EXTENSION_DRAFT] ?? [];

        return ($saved['base'] ?? null) === hash('sha256', ClusterSetup::json($current)) ? $saved['server'] : null;
    }

    private function renderExtension(array $current, ?array $server, bool $review, array $errors = []): void
    {
        $form = ClusterSetup::formFor($current);
        $existing = $form['servers'];
        $server ??= $this->nextServer($existing);
        $this->view($review ? 'review' : 'servers', $review ? [...$existing, $server] : [$server],
            $form['infrastructure'], $errors, $review ? ClusterSetup::withServer($current, $server) : null, $existing);
    }

    private function nextServer(array $servers): array
    {
        $ids = array_column($servers, 'id');
        $number = count($servers) + 1;
        while (in_array('vps-' . $number, $ids, true)) {
            $number++;
        }

        return ['id' => 'vps-' . $number, 'name' => 'VPS ' . $number, 'address' => '', 'web_port' => '8080', 'panel_port' => '8443'];
    }

    private function download(array $config): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="cluster.json"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo ClusterSetup::json($config);
    }

    private function defaults(): array
    {
        $current = ClusterSetup::formFor((array) App::config('cluster', []));
        $servers = $current['servers'];
        while (count($servers) < ClusterSetup::MIN_SERVERS) {
            $servers[] = $this->nextServer($servers);
        }

        $infrastructure = $current['infrastructure'];
        $infrastructure['panel_device'] = $infrastructure['panel_device'] ?: '/dev/drbd100';
        $infrastructure['website_root'] = $infrastructure['website_root'] ?: '/srv/sernuvio-websites';
        $infrastructure['certificate_dir'] = $infrastructure['certificate_dir'] ?: '/etc/haproxy/certs';

        return ['servers' => $servers, 'infrastructure' => $infrastructure];
    }

    private function render(string $step, ?array $servers = null, ?array $infrastructure = null, array $errors = []): void
    {
        $saved = $_SESSION[self::DRAFT] ?? [];
        if ($step !== 'servers' && empty($saved['servers_ready'])) {
            Response::redirect(self::PATH);
        }
        if ($step === 'review' && !isset($saved['infrastructure'])) {
            Response::redirect(self::PATH . '?step=infrastructure');
        }

        $defaults = $this->defaults();
        $servers ??= $saved['servers'] ?? $defaults['servers'];
        $infrastructure ??= $saved['infrastructure'] ?? $defaults['infrastructure'];
        $this->view($step, $servers, $infrastructure, $errors,
            $step === 'review' ? ClusterSetup::configuration($servers, $infrastructure) : null);
    }

    private function view(string $step, array $servers, array $infrastructure, array $errors, ?array $config, array $existing = []): void
    {
        header('Cache-Control: no-store');
        if ($errors !== []) {
            http_response_code(422);
        }

        $title = $existing === [] ? t('cluster_setup.title') : t('cluster_setup.extend_title');
        View::render('settings/cluster', [
            'title' => $title,
            'breadcrumb' => [
                ['label' => t('settings.system_title'), 'url' => '/settings/system'],
                ['label' => $title],
            ],
            'step' => $step,
            'servers' => $servers,
            'infrastructure' => $infrastructure,
            'errors' => $errors,
            'existingServers' => $existing,
            'configJson' => $config === null ? '' : ClusterSetup::json($config),
            'checks' => $config === null ? [] : ClusterSetupPreflight::summary(ClusterSetupPreflight::local($config, App::root())),
        ]);
    }
}
