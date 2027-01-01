<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Terminal;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;
use Sernuvio\Core\VmCatalog;
use Sernuvio\Core\VmManager;
use Sernuvio\Core\VmQuota;
use Sernuvio\Core\VmSupport;
use Sernuvio\Core\VmWindows;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\VmRepository;

/** Virtuelle Maschinen: Kunden sehen und bedienen ihre eigenen, Administratoren alle. */
final class VmController
{
    private const TABS = ['overview', 'console', 'screen', 'network', 'snapshots', 'settings'];

    public function index(array $params = []): void
    {
        $user = (array) Auth::user();
        $admin = Auth::isAdmin();
        $bereit = VmManager::ready();
        $stand = null;
        $fehler = null;
        if ($bereit) {
            try {
                $stand = VmManager::status();
            } catch (RuntimeException $e) {
                $fehler = $e->getMessage();
            }
        }
        $maschinen = (new VmRepository())->all($admin ? null : (int) $user['id']);
        $job = $admin ? VmManager::setupJob() : null;

        View::render('vms/index', [
            'title' => t('vms.title'),
            'breadcrumb' => [['label' => t('vms.title')]],
            'admin' => $admin,
            'support' => VmSupport::check(),
            'ready' => $bereit,
            'state' => $stand,
            'error' => $fehler,
            'vms' => $maschinen,
            // Maschinen, deren Eintrag hier fehlt, etwa nach dem Einspielen einer alten Panel-Datenbank
            'orphans' => $admin && $stand !== null ? array_values(array_diff(array_keys($stand['machines']), array_map(static fn (array $v): int => (int) $v['id'], $maschinen))) : [],
            'free' => $admin && $stand !== null ? VmManager::free($stand) : null,
            'quota' => $admin ? [] : VmQuota::state($user),
            'mayCreate' => $bereit && VmManager::mayCreate($user),
            'users' => $admin ? (new UserRepository())->all() : [],
            'job' => $job,
            'setupProblem' => !$admin || $bereit ? '' : self::setupProblem(),
            'freeGb' => $admin ? VmManager::freeGb() : 0,
            'windows' => $stand !== null && VmManager::mayUseWindows($user, $stand),
            'myAddress' => self::myAddress(),
            'scripts' => ['/assets/vms.js'],
        ]);
    }

    /** Vorschlag für den Remotedesktop: die Adresse, von der man gerade kommt. */
    private static function myAddress(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false ? $ip : '';
    }

    /** Ein Schritt des Uploads der ISO-Datei: start, chunk oder finish. */
    public function windowsUpload(array $params = []): void
    {
        // Ein Stück braucht seine Zeit; andere Seiten derselben Sitzung sollen nicht warten
        session_write_close();
        try {
            Response::json(match (Input::text('step')) {
                'start' => VmWindows::start(Input::text('name'), Input::int('size')),
                'chunk' => ['offset' => VmWindows::append(Input::text('id'), Input::int('offset'), self::uploaded())],
                'finish' => (static function (): array {
                    VmWindows::finish(Input::text('id'), Input::int('size'));

                    return ['done' => true];
                })(),
                default => throw new RuntimeException(t('vms.error.request')),
            });
        } catch (RuntimeException $e) {
            Response::json(['error' => $e->getMessage()], 409);
        }
    }

    private static function uploaded(): string
    {
        $datei = $_FILES['data'] ?? null;
        if (!is_array($datei) || ($datei['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($datei['tmp_name']) || !is_uploaded_file($datei['tmp_name'])) {
            throw new RuntimeException(t('vms.windows_upload_failed'));
        }

        return $datei['tmp_name'];
    }

    public function windowsDelete(array $params = []): void
    {
        $this->run('/vms#vm-windows', static fn () => VmManager::deleteWindows(Input::text('image')), 'vms.windows_deleted');
    }

    public function screen(array $params = []): void
    {
        $user = Auth::user();
        $vm = $user === null ? null : VmManager::find((int) ($params['id'] ?? 0), $user);
        if ($vm === null || !VmCatalog::isWindows((string) $vm['image'])) {
            Response::json(['error' => t('vms.error.unknown')], 404);

            return;
        }
        session_write_close();
        $eingaben = json_decode(Input::raw('events'), true, 4);
        try {
            Response::json(VmManager::screen($vm, is_array($eingaben) ? array_values($eingaben) : [], Input::text('since')));
        } catch (RuntimeException $e) {
            Response::json(['error' => $e->getMessage()], 409);
        }
    }

    public function desktop(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'network'), static fn () => VmManager::desktop($vm, Input::raw('rdp_from')), 'vms.saved');
    }

    private static function setupProblem(): string
    {
        if (VmSupport::check()['level'] === VmSupport::NONE) {
            return '-';
        }
        if (!UpdateManager::isEnabled()) {
            return t('vms.setup_by_hand', ['path' => App::root()]);
        }

        return (string) ((new UpdateManager())->readiness()['reason'] ?? '');
    }

    public function setup(array $params = []): void
    {
        try {
            if (self::setupProblem() !== '') {
                throw new RuntimeException(t('vms.setup_impossible'));
            }
            VmManager::startSetup(Input::int('size'));
            AuditLog::record('vm_setup', Input::int('size') . ' GB');
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect('/vms');
    }

    public function grow(array $params = []): void
    {
        $this->run('/vms', static fn () => VmManager::growPool(Input::int('gb')), 'vms.pool_grown');
    }

    public function store(array $params = []): void
    {
        try {
            $id = VmManager::create((array) Auth::user(), self::form(), Input::int('owner_id'));
        } catch (RuntimeException $e) {
            // Die Eingaben nicht verlieren; das Kennwort bleibt draußen
            $_SESSION['vm_form'] = array_diff_key(self::form(), ['password' => 1, 'product_key' => 1]);
            Flash::set('error', $e->getMessage());
            Response::redirect('/vms#vm-create');
        }
        Flash::set('success', t('vms.creating'));
        Response::redirect('/vms/' . $id);
    }

    public function show(array $params = []): void
    {
        $vm = $this->vm($params);
        $tab = in_array(Input::query('tab'), self::TABS, true) ? Input::query('tab') : 'overview';
        $stand = null;
        $fehler = null;
        try {
            $stand = VmManager::status();
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        $m = $stand['machines'][(int) $vm['id']] ?? null;
        // Linux hat eine Textkonsole, Windows einen Bildschirm
        $windows = VmCatalog::isWindows((string) $vm['image']);
        $tab = in_array($tab, ['console', 'screen'], true) ? ($windows ? 'screen' : 'console') : $tab;
        if ($stand !== null && (int) $vm['deleting'] === 1 && $m === null) {
            Flash::set('success', t('vms.deleted'));
            Response::redirect('/vms');
        }
        $terminal = $tab === 'console' ? ['styles' => ['/assets/vendor/xterm.css'],
            'scripts' => ['/assets/vendor/xterm.js', '/assets/vendor/xterm-addon-fit.js', '/assets/terminal.js']] : ['scripts' => ['/assets/vms.js']];

        View::render('vms/show', [
            'title' => (string) $vm['name'],
            'breadcrumb' => [['label' => t('vms.title'), 'url' => '/vms'], ['label' => (string) $vm['name']]],
            'admin' => Auth::isAdmin(),
            'vm' => $vm,
            'm' => $m,
            'state' => $stand,
            'error' => $fehler,
            'tab' => $tab,
            'windows' => $stand !== null && VmManager::mayUseWindows((array) Auth::user(), $stand),
            'myAddress' => self::myAddress(),
            'users' => Auth::isAdmin() && $tab === 'settings' ? (new UserRepository())->all() : [],
        ] + $terminal);
    }

    public function power(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run('/vms/' . $vm['id'], static fn () => VmManager::power($vm, Input::text('action')));
    }

    public function resize(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'settings'), static fn () => VmManager::resize($vm, self::form()), 'vms.resizing');
    }

    public function rebuild(array $params = []): void
    {
        $vm = $this->confirmed($params);
        $this->run('/vms/' . $vm['id'], static fn () => VmManager::rebuild($vm, self::form(), Auth::isAdmin()), 'vms.creating');
    }

    public function password(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'settings'), static fn () => VmManager::password($vm, Input::raw('password')), 'vms.password_saved');
    }

    public function assign(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'settings'), static fn () => VmManager::assign($vm, strtolower(Input::text('name')), Input::int('owner_id')), 'vms.saved');
    }

    public function snapshot(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'snapshots'), static fn () => VmManager::snapshot($vm, Input::text('action'), Input::text('snapshot'), Auth::isAdmin()));
    }

    public function auto(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'snapshots'), static fn () => VmManager::autoSnapshots($vm, Input::bool('enabled')), 'vms.saved');
    }

    public function addPort(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'network'), static fn () => VmManager::addPort($vm, Input::text('protocol'), Input::int('target'), Input::int('listen'), Auth::isAdmin()), 'vms.saved');
    }

    public function removePort(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'network'), static fn () => VmManager::removePort($vm, Input::text('protocol'), Input::int('listen'), Auth::isAdmin()), 'vms.saved');
    }

    /** Eine eigene Adresse des Servers vergibt nur ein Administrator (Route). */
    public function address(array $params = []): void
    {
        $vm = $this->vm($params);
        $this->run($this->tab($vm, 'network'), static function () use ($vm): void {
            VmManager::network($vm, VmManager::status()['machines'][(int) $vm['id']]['ports'] ?? [], Input::text('address'), true);
        }, 'vms.saved');
    }

    public function destroy(array $params = []): void
    {
        $vm = $this->confirmed($params);
        $this->run('/vms', static fn () => VmManager::delete($vm), 'vms.deleting');
    }

    public function openConsole(array $params = []): void
    {
        $user = Auth::user();
        $vm = $user === null ? null : VmManager::find((int) ($params['id'] ?? 0), $user);
        if ($vm === null) {
            Response::json(['error' => t('vms.error.unknown')], 404);

            return;
        }
        try {
            Response::json(['token' => Terminal::beginVm($user, $vm, Input::int('columns'), Input::int('rows'))]);
        } catch (RuntimeException $e) {
            Response::json(['error' => $e->getMessage()], 409);
        }
    }

    /** @return array<string, mixed> */
    private static function form(): array
    {
        return ['name' => Input::text('name'), 'type' => Input::text('type'), 'image' => Input::text('image'), 'cpu' => Input::int('cpu'),
            'memory_mb' => Input::int('memory_mb'), 'disk_gb' => Input::int('disk_gb'), 'password' => Input::raw('password'), 'ssh_keys' => Input::raw('ssh_keys'),
            'owner_id' => Input::int('owner_id'), 'edition' => Input::int('edition'), 'product_key' => Input::text('product_key'), 'rdp_from' => Input::raw('rdp_from')];
    }

    /** Fremde und nicht vorhandene Maschinen sehen gleich aus. @return array<string, mixed> */
    private function vm(array $params): array
    {
        $vm = VmManager::find((int) ($params['id'] ?? 0), (array) Auth::user());
        if ($vm === null) {
            Flash::set('error', t('vms.error.unknown'));
            Response::redirect('/vms');
        }

        return $vm;
    }

    /** Was Daten vernichtet, verlangt den getippten Namen. @return array<string, mixed> */
    private function confirmed(array $params): array
    {
        $vm = $this->vm($params);
        if (Input::text('confirm') !== (string) $vm['name']) {
            Flash::set('error', t('vms.confirm_mismatch'));
            Response::redirect($this->tab($vm, 'settings'));
        }

        return $vm;
    }

    private function tab(array $vm, string $tab): string
    {
        return '/vms/' . (int) $vm['id'] . '?tab=' . $tab;
    }

    private function run(string $back, callable $arbeit, string $erfolg = ''): never
    {
        try {
            $arbeit();
            if ($erfolg !== '') {
                Flash::set('success', t($erfolg));
            }
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($back);
    }
}
