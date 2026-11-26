<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use PDOException;
use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\Flash;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SyncStatus;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteSqlite;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;

final class WebsiteSyncController
{
    private const PATH = '/settings/system/sync';

    public function show(array $params = []): void
    {
        $this->render([], '');
    }

    public function addServer(array $params = []): void
    {
        $fields = [
            'name' => Input::text('name'),
            'address' => Input::text('address'),
            'port' => Input::text('port'),
            'host_key' => Input::text('host_key'),
        ];
        $address = WebsiteSync::privateAddress($fields['address']);
        $port = filter_var($fields['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        $hostKey = WebsiteSync::publicKey($fields['host_key']);
        if (preg_match('/^[^\p{Cc}]{1,120}$/uD', $fields['name']) !== 1 || $address === null || $port === false || $hostKey === null) {
            $this->render($fields, 'website_sync.invalid_server');
            return;
        }

        $servers = new WebsiteSyncRepository();
        if ($servers->hasServer($address, $port)) {
            $this->render($fields, 'website_sync.duplicate_server');
            return;
        }
        if (!WebsiteSync::probe(['address' => $address, 'port' => $port, 'host_key' => $hostKey])) {
            $this->render($fields, 'website_sync.connection_failed');
            return;
        }

        try {
            $servers->addServer($fields['name'], $address, $port, $hostKey);
        } catch (PDOException $error) {
            if (!$servers->hasServer($address, $port)) {
                throw $error;
            }
            $this->render($fields, 'website_sync.duplicate_server');
            return;
        }
        Flash::set('success', t('website_sync.server_added'));
        Response::redirect(self::PATH . '#sync-servers');
    }

    public function updateWebsite(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $lock = CmsInstaller::lockWebsite($id);
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            http_response_code(404);
            return;
        }

        $repository = new WebsiteSyncRepository();
        $available = array_column($repository->servers(), null, 'id');
        $input = $_POST['sync_servers'] ?? [];
        $selected = [];
        $return = '/websites/' . $id . '?tab=sync#website-sync';
        if (!is_array($input) || !array_is_list($input)) {
            Flash::set('error', t('website_sync.invalid_selection'));
            Response::redirect($return);
        }
        foreach ($input as $value) {
            if (!is_string($value) || !isset($available[$value])) {
                Flash::set('error', t('website_sync.invalid_selection'));
                Response::redirect($return);
            }
            $selected[] = (int) $value;
        }
        if ($selected !== [] && SiteIsolation::enabled($website)) {
            Flash::set('error', t('isolation.local_only'));
            Response::redirect($return);
        }
        $repository->replace($id, array_values(array_unique($selected)));
        if ($selected !== []) {
            if (Input::text('intent') === 'sync_now') {
                $repository->request($id);
            }
            WebsiteSync::start('website-sync', $id);
            if ((WebsiteSqlite::registrations()[$website['domain']] ?? null) === 0) {
                WebsiteSync::start('website-sqlite', $id);
            }
        }
        Flash::set('success', t('website_sync.saved'));
        Response::redirect($return);
    }

    public function runMirror(array $params = []): void
    {
        $id = (int) ($params['source'] ?? 0);
        if ($id > 0 && in_array($id, array_column(WebsiteSync::received(), 'id'), true)) {
            WebsiteSync::start('website-mirror', $id);
            Flash::set('success', t('website_sync.mirror_job'));
        }
        Response::redirect('/websites#received-mirrors');
    }

    public function updateMirror(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repository = new WebsiteMirrorRepository();
        $link = $repository->byWebsite($id);
        if ($link !== null) {
            $repository->setReturnEnabled($id, Input::bool('return_enabled'));
            $intent = Input::text('intent');
            if ($intent === 'resume') {
                $repository->resume($id);
            }
            if ($intent === 'sync_now') {
                WebsiteSync::start('website-mirror', (int) $link['source_id']);
            }
            Flash::set('success', t('website_sync.saved'));
        }
        Response::redirect('/websites/' . $id . '?tab=sync#website-mirror');
    }

    private function render(array $fields, string $error): void
    {
        $login = ClusterLogin::settings();
        View::render('settings/website-sync', [
            'title' => t('website_sync.server_setup'),
            'breadcrumb' => [
                ['label' => t('settings.system_title'), 'url' => '/settings/system'],
                ['label' => t('website_sync.server_setup')],
            ],
            'topology' => SyncStatus::overview(),
            'identity' => WebsiteSync::identity(),
            'identityCommand' => 'sudo bash ' . escapeshellarg(App::root() . '/deploy/sernuvio-sync') . ' identity',
            'fields' => $fields + ['name' => '', 'address' => '', 'port' => (string) WebsiteSync::DEFAULT_PORT, 'host_key' => ''],
            'error' => $error,
            'clusterLoginMode' => $login['mode'] ?? null,
            'clusterLoginIssuer' => $login['issuer'] ?? null,
            'clusterLoginTargets' => $login['targets'] ?? [],
            'clusterLoginPublicKey' => ($login['mode'] ?? null) === 'issuer' ? ClusterLogin::publicKey($login) : null,
        ]);
    }
}
