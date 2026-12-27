<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\License;
use Sernuvio\Core\Licenses;
use Sernuvio\Core\Response;
use Sernuvio\Core\UsageReport;
use Sernuvio\Core\View;

/** Einstellungen → Lizenz: Stand ansehen, Schlüssel eintragen. */
final class LicenseController
{
    public function show(): void
    {
        View::render('settings/license', ['title' => t('license.title'), 'state' => License::state(), 'shop' => License::SHOP, 'source' => License::source(),
            'report' => UsageReport::enabled() ? UsageReport::payload() : null]);
    }

    /** Fremde Software samt Themes und Plugins. */
    public function all(): void
    {
        View::render('settings/licenses', ['title' => t('licenses.title'), 'groups' => Licenses::all(),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('licenses.title')]]]);
    }

    public function activate(): void
    {
        $fehler = License::activate(is_string($_POST['key'] ?? null) ? $_POST['key'] : '');
        if ($fehler === '') {
            AuditLog::record('license_activated', License::state()['key_hint']);
        }
        Flash::set($fehler === '' ? 'success' : 'error', $fehler === '' ? t('license.activated') : $fehler);
        Response::redirect('/settings/license');
    }

    public function check(): void
    {
        $fehler = License::refresh();
        Flash::set($fehler === '' ? 'success' : 'error', $fehler === '' ? t('license.checked') : $fehler);
        Response::redirect('/settings/license');
    }
}
