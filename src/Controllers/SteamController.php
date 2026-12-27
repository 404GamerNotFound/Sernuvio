<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\SteamManager;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;
use Sernuvio\Repositories\SteamRepository;

/** Spieleserver mit SteamCMD. Alle Routen nur für Administratoren. */
final class SteamController
{
    private const TABS = ['overview', 'files', 'settings'];

    public function index(array $params = []): void
    {
        [$stand, $fehler] = self::state();
        View::render('steam/index', [
            'title' => t('steam.title'),
            'breadcrumb' => [['label' => t('steam.title')]],
            'ready' => SteamManager::ready(),
            'unsupported' => SteamManager::unsupported(),
            'setupProblem' => SteamManager::ready() ? '' : self::setupProblem(),
            'job' => SteamManager::setupJob(),
            'state' => $stand,
            'error' => $fehler,
            'servers' => (new SteamRepository())->all(),
        ]);
    }

    private static function setupProblem(): string
    {
        return !UpdateManager::isEnabled() ? t('steam.setup_by_hand') : (string) ((new UpdateManager())->readiness()['reason'] ?? '');
    }

    /** @return array{0: ?array<string, mixed>, 1: ?string} */
    private static function state(): array
    {
        if (!SteamManager::ready()) {
            return [null, null];
        }
        try {
            return [SteamManager::status(), null];
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    public function setup(array $params = []): void
    {
        $this->run('/steam', static function (): void {
            if (SteamManager::unsupported() !== '' || self::setupProblem() !== '') {
                throw new RuntimeException(self::setupProblem() ?: t('steam.unsupported_' . SteamManager::unsupported()));
            }
            SteamManager::startSetup();
        });
    }

    public function create(array $params = []): void
    {
        $game = Input::query('game');
        if (!isset(SteamCatalog::GAMES[$game]) || !SteamManager::ready()) {
            Response::redirect('/steam');
        }
        $werte = $_SESSION['steam_form'] ?? [];
        unset($_SESSION['steam_form']);
        View::render('steam/new', [
            'title' => t('steam.new', ['game' => SteamCatalog::name($game)]),
            'breadcrumb' => [['label' => t('steam.title'), 'url' => '/steam'], ['label' => SteamCatalog::name($game)]],
            'game' => $game,
            'values' => $werte,
            'state' => self::state()[0],
        ]);
    }

    public function store(array $params = []): void
    {
        $game = Input::text('game');
        try {
            $id = SteamManager::create($game, self::form());
        } catch (RuntimeException $e) {
            // Die Eingaben nicht verlieren; Kennwörter bleiben draußen
            $_SESSION['steam_form'] = array_diff_key(self::form(), array_flip(SteamCatalog::SECRETS));
            Flash::set('error', $e->getMessage());
            Response::redirect(isset(SteamCatalog::GAMES[$game]) ? '/steam/new?game=' . $game : '/steam');
        }
        Flash::set('success', t('steam.creating'));
        Response::redirect('/steam/' . $id);
    }

    public function show(array $params = []): void
    {
        $s = $this->server($params);
        $id = (int) $s['id'];
        $tab = in_array(Input::query('tab'), self::TABS, true) ? Input::query('tab') : 'overview';
        [$stand, $fehler] = self::state();
        $m = $stand['servers'][$id] ?? null;
        if ($stand !== null && (int) $s['deleting'] === 1 && $m === null) {
            Flash::set('success', t('steam.deleted'));
            Response::redirect('/steam');
        }
        $pfad = trim(Input::query('path'), '/');
        $log = '';
        $datei = null;
        try {
            if ($m !== null && $m['installed']) {
                $log = $tab === 'overview' ? SteamManager::log($id) : '';
                $datei = $tab === 'files' ? SteamManager::read($id, $pfad) : null;
            }
        } catch (RuntimeException $e) {
            $fehler ??= $e->getMessage();
        }
        View::render('steam/show', [
            'title' => (string) $s['name'],
            'breadcrumb' => [['label' => t('steam.title'), 'url' => '/steam'], ['label' => (string) $s['name']]],
            'server' => $s,
            'm' => $m,
            'state' => $stand,
            'error' => $fehler,
            'tab' => $tab,
            'log' => $log,
            'path' => $pfad,
            'file' => $datei,
        ]);
    }

    public function save(array $params = []): void
    {
        $s = $this->server($params);
        $this->run('/steam/' . $s['id'] . '?tab=settings', static fn () => SteamManager::save($s, self::form()), 'steam.saved');
    }

    public function power(array $params = []): void
    {
        $s = $this->server($params);
        $this->run('/steam/' . $s['id'], static fn () => SteamManager::power($s, Input::text('action')));
    }

    public function send(array $params = []): void
    {
        $s = $this->server($params);
        $this->run('/steam/' . $s['id'] . '#steam-log', static fn () => SteamManager::send($s, Input::text('line')), 'steam.sent');
    }

    public function file(array $params = []): void
    {
        $s = $this->server($params);
        $pfad = trim(Input::text('path'), '/');
        $this->run('/steam/' . $s['id'] . '?tab=files&path=' . rawurlencode($pfad), static fn () => SteamManager::write($s, $pfad, str_replace("\r\n", "\n", Input::raw('content'))), 'steam.file_saved');
    }

    public function destroy(array $params = []): void
    {
        $s = $this->server($params);
        if (Input::text('confirm') !== (string) $s['name']) {
            Flash::set('error', t('steam.confirm_mismatch'));
            Response::redirect('/steam/' . $s['id'] . '?tab=settings');
        }
        $this->run('/steam', static fn () => SteamManager::delete($s), 'steam.deleting');
    }

    /** @return array<string, mixed> */
    private static function form(): array
    {
        $aus = ['memory_mb' => Input::int('memory_mb'), 'cpu' => Input::int('cpu'), 'port' => Input::int('port'), 'players' => Input::int('players'), 'app' => Input::int('app'), 'arguments' => Input::raw('arguments'), 'auto_update' => Input::bool('auto_update')];
        foreach (['name', 'password', 'admin', 'token', 'map', 'world', 'extra', 'beta', 'file', 'ports'] as $feld) {
            $aus[$feld] = Input::text($feld);
        }

        return $aus;
    }

    /** @return array<string, mixed> */
    private function server(array $params): array
    {
        $s = SteamManager::find((int) ($params['id'] ?? 0));
        if ($s === null) {
            Flash::set('error', t('steam.error.unknown'));
            Response::redirect('/steam');
        }

        return $s;
    }

    private function run(string $zurueck, callable $arbeit, string $meldung = ''): never
    {
        try {
            $arbeit();
            $meldung === '' || Flash::set('success', t($meldung));
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($zurueck);
    }
}
