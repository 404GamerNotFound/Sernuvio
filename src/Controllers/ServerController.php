<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\ClusterOverview;
use Sernuvio\Core\ClusterRuntime;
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
}
