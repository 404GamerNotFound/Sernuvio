<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PackageJobs;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecurityHeaders;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\SecurityHeaderRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Sicherheits-Header einer Webseite: Vorlage und HSTS. Jede Änderung
 * schreibt die Webserver-Konfiguration neu.
 */
final class SecurityHeaderController
{
    public function save(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $repo = new WebsiteRepository();
        $website = Auth::isAdmin() ? $repo->find($id) : $repo->findForUser($id, CustomerAccess::userId());
        if ($website === null || PackageJobs::isRemote($website)) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        $preset = Input::text('preset');
        if (!in_array($preset, SecurityHeaders::PRESETS, true)) {
            Flash::set('error', t('headers.invalid'));
            Response::redirect('/websites/' . $id . '?tab=settings#sv-headers');
        }
        (new SecurityHeaderRepository())->save($id, $preset, Input::bool('hsts'));
        AuditLog::record('headers_settings', (string) $website['domain'], $preset . (Input::bool('hsts') ? ' +hsts' : ''));
        if (VhostManager::refreshWithFlash($website)) {
            Flash::set('success', t('headers.saved'));
        }
        Response::redirect('/websites/' . $id . '?tab=settings#sv-headers');
    }
}
