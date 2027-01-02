<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AdminVpn;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterJoin;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Response;
use Sernuvio\Core\Security;
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;
use Sernuvio\Repositories\ClusterJoinRepository;
use Throwable;

/** Server in den Verbund aufnehmen, prüfen und entfernen. Nur für Administratoren, außer receive(). */
final class ClusterJoinController
{
    private const ADD = '/servers/add';

    public function show(array $params = []): void
    {
        header('Cache-Control: no-store');
        View::render('servers/add', [
            'title' => t('cluster_join.title'),
            'breadcrumb' => [['label' => t('nav.servers'), 'url' => '/servers'], ['label' => t('cluster_join.title')]],
            'problem' => ClusterJoin::problem(),
            'joins' => ClusterJoin::open(),
            'endpoint' => AdminVpn::endpoint(),
        ]);
    }

    public function create(array $params = []): void
    {
        $name = Input::text('name');
        $endpunkt = strtolower(Input::text('endpoint'));
        $this->do(self::ADD, static function () use ($name, $endpunkt): void {
            if (preg_match('/^[^\p{C}]{1,120}$/Du', $name) !== 1) {
                throw new RuntimeException(t('cluster_join.name_invalid'));
            }
            if (!AdminVpn::validEndpoint($endpunkt)) {
                throw new RuntimeException(t('vpn.endpoint_invalid'));
            }
            ClusterJoin::create($name, $endpunkt);
            AuditLog::record('server_invited', $name);
        });
    }

    public function confirm(array $params): void
    {
        $this->password(self::ADD);
        $this->do(self::ADD, static fn () => ClusterJoin::approve((string) $params['join'], Input::text('public_ip')));
    }

    public function cancel(array $params): void
    {
        $this->do(self::ADD, static fn () => ClusterJoin::cancel((string) $params['join']));
    }

    public function connection(array $params): void
    {
        $id = (int) $params['id'];
        $server = (new ClusterJoinRepository())->server($id);
        if ($server === null) {
            Response::redirect('/servers');
        }
        $knoten = ClusterHosting::configured()[$server['address']] ?? null;
        View::render('servers/connection', [
            'title' => $server['name'],
            'breadcrumb' => [['label' => t('nav.servers'), 'url' => '/servers'], ['label' => $server['name']]],
            'server' => ['id' => $id, 'name' => (string) $server['name'], 'address' => (string) $server['address'], 'joined' => (int) $server['joined'] === 1,
                'public_ip' => (string) ($knoten['public_ip'] ?? '')],
            'hosting' => $knoten !== null,
            'checks' => ClusterJoin::check($id),
            'usage' => (new ClusterJoinRepository())->usage($id),
            'endpoint' => AdminVpn::endpoint(),
        ]);
    }

    /** Name und öffentliche Adresse ändern oder das private Netz auf diesem Server neu aufbauen. */
    public function update(array $params): void
    {
        $id = (int) $params['id'];
        $this->do('/servers/' . $id . '/connection', static function () use ($id): void {
            $repo = new ClusterJoinRepository();
            $server = $repo->server($id) ?? throw new RuntimeException(t('cluster_join.gone'));
            if (Input::text('action') === 'repair') {
                ClusterJoin::helper(['action' => 'repair']);
                Flash::set('success', t('cluster_join.repaired'));

                return;
            }
            $name = Input::text('name');
            $ip = Input::text('public_ip');
            if (preg_match('/^[^\p{C}]{1,120}$/Du', $name) !== 1) {
                throw new RuntimeException(t('cluster_join.name_invalid'));
            }
            $knoten = ClusterHosting::configured()[$server['address']] ?? null;
            if ($knoten !== null && $ip !== ($knoten['public_ip'] ?? '')) {
                if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                    throw new RuntimeException(t('cluster_join.ip_invalid'));
                }
                ClusterJoin::helper(['action' => 'public', 'address' => (string) $server['address'], 'public_ip' => $ip]);
            }
            $repo->rename($id, $name);
            AuditLog::record('server_changed', $name);
            Flash::set('success', t('cluster_join.saved'));
        });
    }

    public function remove(array $params): void
    {
        $id = (int) $params['id'];
        $zurueck = '/servers/' . $id . '/connection';
        $this->password($zurueck);
        $server = (new ClusterJoinRepository())->server($id);
        if ($server === null || Input::text('confirm') !== $server['name']) {
            Flash::set('error', t('cluster_join.confirm_mismatch'));
            Response::redirect($zurueck);
        }
        try {
            $sauber = ClusterJoin::remove($id);
            Flash::set('success', t('cluster_join.removed', ['name' => $server['name']]));
            if (!$sauber && (int) $server['joined'] === 1) {
                Flash::set('info', t('cluster_join.removed_leave'));
            }
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($zurueck);
        }
        Response::redirect('/servers');
    }

    /** Der neue Server meldet sich. Ohne Sitzung; er weist sich mit dem Code aus. */
    public function receive(): void
    {
        $sprache = substr((string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2);
        $roh = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && Security::isHttps() ? file_get_contents('php://input', false, null, 0, 16385) : false;
        $nachricht = is_string($roh) && strlen($roh) <= 16384 ? json_decode($roh, true, 6) : null;
        if (!is_array($nachricht)) {
            Response::json(['error' => 'invalid'], 400);

            return;
        }
        set_time_limit(90);
        try {
            Response::json(ClusterJoin::receive($nachricht, LoginGuard::clientIp()));
        } catch (RuntimeException $e) {
            Response::json(['error' => $e->getMessage()], 409);
        } catch (Throwable $e) {
            error_log('Sernuvio join: ' . $e->getMessage());
            Response::json(['error' => t('hosting.unavailable')], 500);
        }
    }

    private function password(string $zurueck): void
    {
        if (!Auth::confirmPassword(Input::raw('current_password'))) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect($zurueck);
        }
    }

    private function do(string $ziel, callable $arbeit): never
    {
        try {
            $arbeit();
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($ziel);
    }
}
