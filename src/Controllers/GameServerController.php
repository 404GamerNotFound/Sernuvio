<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AppBridge;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GameOperations;
use Sernuvio\Core\GameQuota;
use Sernuvio\Core\GameServerManager;
use Sernuvio\Core\GameSetup;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SetupServer;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\SteamManager;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\SteamRepository;

final class GameServerController
{
    public const PATH = '/games';
    private const CONNECTION = '/games/connection';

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
        // Ohne Anbindung und ohne Server gibt es hier noch nichts zu verwalten
        if ($admin && !$settings['enabled'] && $servers === [] && !AppBridge::active()) {
            Response::redirect(self::CONNECTION);
        }
        $eggs = [];
        $error = null;

        // Eggs nur laden, wenn die Verbindung eingerichtet ist.
        // Ein Fehler des Panels soll die Seite nicht unbenutzbar machen.
        if ($canCreate && $settings['enabled'] && $settings['key_set']) {
            try {
                $eggs = $manager->eggs();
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
            'eggs' => $eggs,
            'servers' => $servers,
            'inventory' => $inventory,
            'opsError' => $opsError,
            'error' => $error,
            'admin' => $admin,
            'canCreate' => $canCreate,
            'steam' => $admin ? ['ready' => SteamManager::ready(), 'servers' => (new SteamRepository())->all(), 'states' => SteamManager::lastStates()] : null,
            'quota' => $admin ? [] : GameQuota::state($user),
            'pending' => !$admin && $repo->pending((int) $user['id']) !== null,
        ]);
    }

    /** Die Technik dahinter: Pterodactyl einrichten, verbinden und die Verbindung testen. Nur für Administratoren. */
    public function connection(array $params = []): void
    {
        $manager = new GameServerManager();
        $settings = $manager->settings();
        $locations = [];
        $error = null;
        if ($settings['enabled'] && $settings['key_set']) {
            try {
                $locations = $manager->locations();
            } catch (RuntimeException $fehler) {
                $error = $fehler->getMessage();
            }
        }

        View::render('games/connection', [
            'title' => t('games.connection'),
            'breadcrumb' => [['label' => t('games.title'), 'url' => self::PATH], ['label' => t('games.connection')]],
            'settings' => $settings,
            'locations' => $locations,
            'error' => $error,
            'setup' => $this->setupState($settings),
        ]);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed> für templates/games/setup.php
     */
    private function setupState(array $settings): array
    {
        $mode = GameSetup::mode($settings);
        $stand = $_SESSION['game_setup'] ?? null;
        unset($_SESSION['game_setup']);
        $job = GameSetup::job();
        $bereit = $mode === GameSetup::NONE ? ['ok' => true] : (new UpdateManager())->readiness();

        return ['mode' => $mode, 'job' => $job, 'url' => $settings['base_url'], 'problem' => $bereit['ok'] ? '' : $bereit['reason'] . ' ' . $bereit['hint'],
            'a' => $stand[0] ?? GameSetup::answers((string) (Auth::user()['email'] ?? '')), 'errors' => $stand[1] ?? [], 'checks' => $stand[2] ?? [],
            'ip' => $mode === GameSetup::NONE ? '' : (string) (SetupServer::facts(0)['public_ips'][0] ?? '')];
    }

    /** Pterodactyl auf diesem Server einrichten, oder mit „Nur prüfen“ nachsehen, ob es klappen würde. */
    public function setup(array $params = []): void
    {
        $settings = (new GameServerManager())->settings();
        $mode = GameSetup::mode($settings);
        if ($mode === GameSetup::NONE) {
            Response::redirect(self::CONNECTION);
        }
        $eingabe = [];
        foreach (['game_host', 'game_email', 'game_node', 'node_host', 'dns_anyway'] as $feld) {
            $eingabe[$feld] = Input::text($feld);
        }
        $stand = GameSetup::check($mode, (string) (Auth::user()['email'] ?? ''), $eingabe, $settings['base_url']);
        [$antworten, $fehler, $punkte] = $stand;
        $offen = in_array('fail', array_column($punkte, 'state'), true) && !$antworten['dns_anyway'];
        if ($fehler !== [] || $offen || Input::text('check') === '1') {
            $_SESSION['game_setup'] = $stand;
            Response::redirect(self::CONNECTION . '#game-setup');
        }
        try {
            GameSetup::start($antworten);
            AuditLog::record('games_setup', (string) ($mode === GameSetup::NODE ? $antworten['node_host'] : $antworten['game_host']));
            Flash::set('success', t('games.setup_started'));
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
        }
        Response::redirect(self::CONNECTION . '#game-setup');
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
            Flash::set('error', t($fehler));
            Response::redirect(self::CONNECTION);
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
            Flash::set('error', $failure->getMessage());
        }
        Response::redirect(self::CONNECTION);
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
            Flash::set('error', t('games.test_failed', ['error' => $fehler->getMessage()]));
        }

        Response::redirect(self::CONNECTION);
    }

    /** Anlage: erst das Spiel wählen, dann Name, Größe und dessen Variablen. */
    public function create(array $params = []): void
    {
        $user = Auth::user();
        $admin = Auth::isAdmin();
        $manager = new GameServerManager();
        $settings = $manager->settings();
        $eggId = (int) Input::query('egg');
        $bereit = ($admin || FeatureAccess::allows($user, 'games')) && $settings['enabled'] && $settings['key_set']
            && ($admin || (new GameServerRepository())->pending((int) $user['id']) === null);
        if (!$bereit) {
            Response::redirect(self::PATH);
        }
        $egg = null;
        $eggs = [];
        $nodes = [];
        try {
            if ($eggId < 1) {
                $eggs = $manager->eggs();
            } else {
                $egg = $manager->eggForm($eggId, $admin) ?? throw new RuntimeException(t('games.error_egg'));
                $nodes = $admin && $settings['location_id'] > 0 ? $manager->nodes($settings['location_id']) : [];
            }
        } catch (RuntimeException $fehler) {
            Flash::set('error', $admin ? $fehler->getMessage() : t('games.customer_unavailable'));
            Response::redirect(self::PATH);
        }
        // Nach einem Fehler steht alles noch da, auch der lange Schlüssel
        $alt = $_SESSION['game_create'] ?? null;
        unset($_SESSION['game_create']);

        // Die App zeigt beide Schritte mit demselben Bildschirm
        View::render($egg === null && !AppBridge::active() ? 'games/choose' : 'games/new', [
            'title' => t('games.create_heading'),
            'breadcrumb' => [['label' => t('games.title'), 'url' => self::PATH], ['label' => t('games.create_heading')]],
            'egg' => $egg,
            'eggs' => $eggs,
            'nodes' => $nodes,
            'admin' => $admin,
            'form' => GameQuota::form($admin ? [] : GameQuota::state($user), $admin),
            'old' => is_array($alt) && ($alt['egg'] ?? 0) === $eggId ? $alt : [],
        ]);
    }

    public function store(array $params = []): void
    {
        $eingabe = [
            'name' => Input::text('name'),
            'egg' => Input::int('egg'),
            'memory' => Input::int('memory'),
            'disk' => Input::int('disk'),
            'cpu' => Input::int('cpu'),
            'node' => $_POST['node'] ?? 0,
            'env' => is_array($_POST['env'] ?? null) ? $_POST['env'] : [],
        ];
        try {
            $ergebnis = (new GameServerManager())->create($eingabe, Auth::user());

            Flash::set('success', t('games.created', ['identifier' => $ergebnis['identifier']]));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            if (!AppBridge::active() && $eingabe['egg'] > 0) {
                $_SESSION['game_create'] = $eingabe;
                Response::redirect(self::PATH . '/new?egg=' . $eingabe['egg']);
            }
        }

        Response::redirect(self::PATH);
    }

    public function retry(array $params = []): void
    {
        try {
            $result = (new GameServerManager())->retry(Auth::id() ?? 0);
            Flash::set('success', t('games.created', ['identifier' => $result['identifier']]));
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
        }
        Response::redirect(self::PATH);
    }
}
