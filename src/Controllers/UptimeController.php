<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Repositories\UptimeRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Erreichbarkeits-Wächter einer Webseite an- oder abschalten (etwa während
 * einer geplanten Wartung). Prüfen und Melden macht der Planer.
 */
final class UptimeController
{
    public function save(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repo = new WebsiteRepository();
        $website = Auth::isAdmin() ? $repo->find($id) : $repo->findForUser($id, CustomerAccess::userId());
        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        (new UptimeRepository())->setEnabled($id, Input::bool('enabled'));
        AuditLog::record('uptime_settings', (string) $website['domain'], Input::bool('enabled') ? 'on' : 'off');
        Flash::set('success', t(Input::bool('enabled') ? 'uptime.enabled_saved' : 'uptime.disabled_saved'));
        Response::redirect('/websites/' . $id . '?tab=settings#sv-uptime');
    }
}
