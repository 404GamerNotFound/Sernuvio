<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Containers;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecurityAudit;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;
use Sernuvio\Repositories\ContainerRepository;

/** Docker auf diesem Server: eigene Container anlegen und verwalten, alle anderen sehen. Alle Routen nur für Administratoren. */
final class ContainerController
{
    public function index(array $params = []): void
    {
        [$stand, $fehler] = self::state();
        View::render('containers/index', [
            'title' => t('docker.title'),
            'breadcrumb' => [['label' => t('docker.title')]],
            'ready' => Containers::ready(),
            'setupProblem' => Containers::ready() ? '' : self::setupProblem(),
            'job' => Containers::ready() ? null : Containers::setupJob(),
            'state' => $stand,
            'error' => $fehler,
            'rows' => (new ContainerRepository())->all(),
            'images' => DockerApps::images(),
        ]);
    }

    private static function setupProblem(): string
    {
        return !UpdateManager::isEnabled() ? t('ct.setup_by_hand') : (string) ((new UpdateManager())->readiness()['reason'] ?? '');
    }

    /** @return array{0: ?array<string, mixed>, 1: string} */
    private static function state(): array
    {
        if (!Containers::ready()) {
            return [null, ''];
        }
        try {
            return [DockerApps::overview(), ''];
        } catch (RuntimeException $e) {
            return [null, $e->getMessage()];
        }
    }

    public function setup(array $params = []): void
    {
        $this->run('/containers', static function (): void {
            if (($problem = self::setupProblem()) !== '') {
                throw new RuntimeException($problem);
            }
            SecurityAudit::install('docker');
        });
    }

    public function create(array $params = []): void
    {
        if (!Containers::ready()) {
            Response::redirect('/containers');
        }
        $preset = Input::query('preset');
        $werte = $_SESSION['container_form'] ?? Containers::blank($preset);
        unset($_SESSION['container_form']);
        View::render('containers/new', [
            'title' => t('ct.new'),
            'breadcrumb' => [['label' => t('docker.title'), 'url' => '/containers'], ['label' => t('ct.new')]],
            'values' => $werte + Containers::blank(),
            'preset' => isset(Containers::PRESETS[$preset]) ? $preset : '',
        ]);
    }

    public function store(array $params = []): void
    {
        try {
            $id = Containers::save(null, self::form());
        } catch (RuntimeException $e) {
            $_SESSION['container_form'] = self::form();
            Flash::set('error', $e->getMessage());
            Response::redirect('/containers/new');
        }
        Flash::set('success', t('ct.creating'));
        Response::redirect('/containers/' . $id);
    }

    public function show(array $params = []): void
    {
        $c = $this->container($params);
        [$stand, $fehler] = self::state();
        $z = Containers::state($c, $stand);
        $log = '';
        try {
            $log = $z['live'] !== null ? Containers::log($c) : '';
        } catch (RuntimeException $e) {
            $fehler = $fehler ?: $e->getMessage();
        }
        $werte = $_SESSION['container_edit'][(int) $c['id']] ?? $c['values'];
        unset($_SESSION['container_edit'][(int) $c['id']]);
        View::render('containers/show', [
            'title' => (string) $c['name'],
            'breadcrumb' => [['label' => t('docker.title'), 'url' => '/containers'], ['label' => (string) $c['name']]],
            'container' => $c,
            'values' => $werte + Containers::blank(),
            'z' => $z,
            'error' => $fehler,
            'log' => $log,
            'host' => Hosting::accessHost() ?? '',
        ]);
    }

    public function save(array $params = []): void
    {
        $c = $this->container($params);
        $this->run('/containers/' . $c['id'], static function () use ($c): void {
            try {
                Containers::save($c, self::form());
            } catch (RuntimeException $e) {
                // Die Eingaben nicht verlieren
                $_SESSION['container_edit'][(int) $c['id']] = self::form();
                throw $e;
            }
        }, 'ct.saving');
    }

    public function power(array $params = []): void
    {
        $c = $this->container($params);
        $was = Input::text('action');
        $this->run('/containers/' . $c['id'], static fn () => $was === 'update' ? Containers::update($c) : Containers::power($c, $was), $was === 'update' ? 'ct.updating' : '');
    }

    public function destroy(array $params = []): void
    {
        $c = $this->container($params);
        if (Input::text('confirm') !== (string) $c['name']) {
            Flash::set('error', t('steam.confirm_mismatch'));
            Response::redirect('/containers/' . $c['id']);
        }
        $this->run('/containers', static fn () => Containers::delete($c), 'ct.deleted');
    }

    /** Ein Container, den jemand außerhalb von Sernuvio angelegt hat: ansehen, starten, stoppen. */
    public function other(array $params = []): void
    {
        $name = Input::query('name');
        [$stand, $fehler] = self::state();
        $c = self::foreign($stand, $name);
        if ($c === null) {
            Flash::set('error', $fehler ?: t('ct.unknown'));
            Response::redirect('/containers');
        }
        $log = '';
        try {
            $log = Containers::log($name);
        } catch (RuntimeException $e) {
            $fehler = $e->getMessage();
        }
        View::render('containers/other', [
            'title' => $name,
            'breadcrumb' => [['label' => t('docker.title'), 'url' => '/containers'], ['label' => $name]],
            'c' => $c,
            'error' => $fehler,
            'log' => $log,
        ]);
    }

    public function otherPower(array $params = []): void
    {
        $name = Input::text('name');
        $this->run('/containers/other?name=' . rawurlencode($name), static function () use ($name): void {
            if (self::foreign(self::state()[0], $name) === null) {
                throw new RuntimeException(t('ct.unknown'));
            }
            Containers::power($name, Input::text('action'));
        });
    }

    public function prune(array $params = []): void
    {
        $this->run('/containers', static fn () => Containers::prune(), 'ct.pruned');
    }

    /** @return array<string, mixed>|null */
    private static function foreign(?array $stand, string $name): ?array
    {
        foreach ($stand['containers'] ?? [] as $c) {
            if ($c['name'] === $name && ($c['manage'] ?? false)) {
                return $c;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private static function form(): array
    {
        $aus = ['memory' => max(0, min(1048576, Input::int('memory'))), 'autostart' => Input::bool('autostart')];
        foreach (['env', 'ports', 'volumes'] as $feld) {
            $aus[$feld] = Input::raw($feld);
        }
        foreach (['name', 'image', 'command', 'group', 'cpus'] as $feld) {
            $aus[$feld] = Input::text($feld);
        }

        return $aus;
    }

    /** @return array<string, mixed> */
    private function container(array $params): array
    {
        $c = Containers::find((int) ($params['id'] ?? 0));
        if ($c === null) {
            Flash::set('error', t('ct.unknown'));
            Response::redirect('/containers');
        }

        return $c;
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
