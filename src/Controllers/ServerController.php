<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterOverview;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\ClusterUpdates;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

/** Alle Server des Verbunds. Nur für Administratoren, auch die des Verbunds (admin: true in den Routen). */
final class ServerController
{
    public function index(array $params = []): void
    {
        $servers = ClusterOverview::servers(true);

        View::render('servers/index', [
            'title' => t('nav.servers'),
            'breadcrumb' => [['label' => t('nav.servers')]],
            'servers' => $servers,
            'loginOnly' => ClusterOverview::loginOnly($servers),
            'ha' => ClusterRuntime::enabled() ? (ClusterRuntime::canRunPanel() ? 'active' : 'standby') : null,
        ]);
    }

    /** Den neuen TLS-Schlüssel eines Hosting-Servers annehmen. Danach gehen wieder signierte Aufträge dorthin. */
    public function certificate(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        if (!Auth::confirmPassword(Input::raw('current_password'))) {
            Flash::set('error', t('flash.account_current_wrong'));
            Response::redirect('/servers');
        }
        try {
            ClusterHosting::confirmPin($id, Input::text('pin'));
            ClusterOverview::forget($id);
            ClusterUpdates::forget();
            AuditLog::record('server_certificate', ClusterHosting::nodes()[$id]['name']);
            Flash::set('success', t('servers.certificate_confirmed'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect('/servers');
    }
}
