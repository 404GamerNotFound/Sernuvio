<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GameOperations;
use Sernuvio\Core\GameQuota;
use Sernuvio\Core\GameServerManager;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GameServerRepository;

final class GameServerController
{
    public const PATH = '/games';

    public function index(array $params = []): void
    {
        $user = Auth::user();
        $admin = Auth::isAdmin();
        $repo = new GameServerRepository();
        $servers = $admin ? $repo->all() : $repo->forOwner((int) $user['id']);
        $canCreate = $admin || FeatureAccess::allows($user, 'games');
        if (!$canCreate && $servers === []) {
            http_response_code(403);
            View::render('error', ['title' => t('error.title', ['code' => 403]), 'code' => 403, 'message' => t('error.403')]);
            return;
        }
        $manager = new GameServerManager();
        $settings = $manager->settings();
        $locations = [];
        $eggs = [];
        $nodes = [];
        $error = null;

        // Standorte und Eggs nur laden, wenn die Verbindung eingerichtet ist.
        // Ein Fehler des Panels soll die Seite nicht unbenutzbar machen.
        if ($canCreate && $settings['enabled'] && $settings['key_set']) {
            try {
                $locations = $admin ? $manager->locations() : [];
                $eggs = $manager->eggs();
                if ($admin && $eggs !== [] && $settings['location_id'] > 0) {
                    $nodes = $manager->nodes($settings['location_id']);
                }
            } catch (RuntimeException $fehler) {
                $error = $fehler->getMessage();
            }
        }

        $inventory = null;
        $opsError = null;
        if ($settings['enabled'] && $settings['client_key_set']) {
            try {
                $operations = new GameOperations();
                $inventory = $admin ? $operations->inventory() : $operations->customerInventory((int) $user['id']);
            } catch (RuntimeException $failure) {
                $opsError = $failure->getMessage();
            }
        }

        View::render('games/index', [
            'title' => t('games.title'),
            'breadcrumb' => [['label' => t('games.title')]],
            'settings' => $settings,
            'locations' => $locations,
            'eggs' => $eggs,
            'nodes' => $nodes,
            'servers' => $servers,
            'inventory' => $inventory,
            'opsError' => $opsError,
            'error' => $error,
            'admin' => $admin,
            'canCreate' => $canCreate,
            'quota' => $admin ? [] : GameQuota::state($user),
            'pending' => !$admin && $repo->pending((int) $user['id']) !== null,
        ]);
    }

    public function saveSettings(array $params = []): void
    {
        $enabled = Input::bool('enabled');
        $url = Input::text('base_url');
        $key = Input::raw('api_key');
        $clientKey = trim(Input::raw('client_api_key'));
        $owner = Input::int('owner_user_id');
        $location = Input::int('location_id');
        $ports = Input::text('port_range');

        $fehler = null;
        if ($url !== '' && (filter_var($url, FILTER_VALIDATE_URL) === false
            || strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            || parse_url($url, PHP_URL_USER) !== null || parse_url($url, PHP_URL_QUERY) !== null
            || parse_url($url, PHP_URL_FRAGMENT) !== null)) {
            $fehler = 'games.error_url';
        } elseif ($owner < 1) {
            $fehler = 'games.error_owner';
        } elseif (preg_match('/^\d{2,5}(-\d{2,5})?$/', $ports) !== 1) {
            $fehler = 'games.error_port_range';
        } elseif ($enabled && ($url === '' || $location < 1)) {
            $fehler = 'games.error_enabled_needs_url';
        }

        if ($fehler !== null) {
            Flash::set('danger', t($fehler));
            Response::redirect(self::PATH);
        }

        try {
            (new GameServerManager())->saveSettings([
                'enabled' => $enabled,
                'base_url' => rtrim($url, '/'),
                'api_key' => $key,
                'client_api_key' => $clientKey,
                'owner_user_id' => $owner,
                'location_id' => $location,
                'port_range' => $ports,
            ]);
            Flash::set('success', t('games.saved'));
        } catch (RuntimeException $failure) {
            Flash::set('danger', $failure->getMessage());
        }
        Response::redirect(self::PATH);
    }

    public function test(array $params = []): void
    {
        try {
            $manager = new GameServerManager();
            $anzahl = $manager->testConnection();
            if ($manager->settings()['client_key_set']) {
                $count = count((new GameOperations())->inventory());
                Flash::set('success', t('games.test_both_ok', ['count' => (string) $anzahl, 'servers' => (string) $count]));
            } else {
                Flash::set('success', t('games.test_ok', ['count' => (string) $anzahl]));
            }
        } catch (RuntimeException $fehler) {
            Flash::set('danger', t('games.test_failed', ['error' => $fehler->getMessage()]));
        }

        Response::redirect(self::PATH);
    }

    public function store(array $params = []): void
    {
        try {
            $ergebnis = (new GameServerManager())->create([
                'name' => Input::text('name'),
                'egg' => Input::int('egg'),
                'memory' => Input::int('memory'),
                'disk' => Input::int('disk'),
                'cpu' => Input::int('cpu'),
                'node' => $_POST['node'] ?? 0,
            ], Auth::user());

            Flash::set('success', t('games.created', ['identifier' => $ergebnis['identifier']]));
        } catch (RuntimeException $fehler) {
            Flash::set('danger', $fehler->getMessage());
        }

        Response::redirect(self::PATH);
    }

    public function retry(array $params = []): void
    {
        try {
            $result = (new GameServerManager())->retry(Auth::id() ?? 0);
            Flash::set('success', t('games.created', ['identifier' => $result['identifier']]));
        } catch (RuntimeException $failure) {
            Flash::set('danger', $failure->getMessage());
        }
        Response::redirect(self::PATH);
    }
}
