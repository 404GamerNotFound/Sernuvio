<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\PageCache;
use Sernuvio\Core\Response;
use Sernuvio\Core\SecuritySettings;
use Sernuvio\Core\SitePreview;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\View;
use Sernuvio\Core\VulnDb;

/**
 * Serverweite Einstellungen der Hosting-Erweiterungen
 * (`/settings/system/extras`, nur Administratoren): Vorschau-Domain samt
 * Wildcard-Zertifikat, Stand des Seiten-Caches, Schlüssel für den
 * Schwachstellen-Feed. Gespeichert in panel_settings.
 */
final class HostingExtrasController
{
    private const BACK = '/settings/system/extras';

    public function show(array $params = []): void
    {
        View::render('settings/extras', [
            'title' => t('extras.title'),
            'breadcrumb' => [['label' => t('nav.settings'), 'url' => '/settings'], ['label' => t('extras.title')]],
            'preview' => ['domain' => SecuritySettings::get(SitePreview::SETTING_DOMAIN),
                'cert' => SecuritySettings::get(SitePreview::SETTING_CERT), 'key' => SecuritySettings::get(SitePreview::SETTING_KEY)],
            'cacheReady' => PageCache::available(),
            'webserver' => Hosting::webserver(),
            'vulndb' => VulnDb::status() + ['configured' => VulnDb::configured()],
        ]);
    }

    /** Vorschau-Domain speichern und alle verwalteten Webseiten neu schreiben. */
    public function savePreview(array $params = []): void
    {
        $domain = strtolower(trim(Input::text('domain')));
        $zertifikat = trim(Input::text('cert'));
        $schluessel = trim(Input::text('key'));

        if ($domain !== '' && !Hosting::isValidHostname($domain)) {
            Flash::set('error', t('extras.preview_invalid_domain'));
            Response::redirect(self::BACK);
        }
        if (($zertifikat !== '' || $schluessel !== '')
            && (!SitePreview::validPath($zertifikat) || !SitePreview::validPath($schluessel))) {
            Flash::set('error', t('extras.preview_invalid_cert'));
            Response::redirect(self::BACK);
        }

        $vorher = [SecuritySettings::get(SitePreview::SETTING_DOMAIN), SecuritySettings::get(SitePreview::SETTING_CERT),
            SecuritySettings::get(SitePreview::SETTING_KEY)];
        SecuritySettings::save([SitePreview::SETTING_DOMAIN => $domain, SitePreview::SETTING_CERT => $zertifikat,
            SitePreview::SETTING_KEY => $schluessel]);
        AuditLog::record('preview_settings', $domain, $zertifikat !== '' ? 'https' : 'http');

        if ($vorher === [$domain, $zertifikat, $schluessel]) {
            Flash::set('success', t('extras.saved'));
            Response::redirect(self::BACK);
        }

        // Jede verwaltete Webseite bekommt den Vorschau-Block (oder verliert ihn)
        $ergebnis = VhostManager::rewriteAll();
        if ($ergebnis['ok']) {
            Flash::set('success', t('extras.preview_applied', ['count' => $ergebnis['count']]));
        } else {
            Flash::set('error', t('flash.vhost_failed'));
            if ($ergebnis['output'] !== '') {
                Flash::set('output', mb_substr($ergebnis['output'], 0, 2000));
            }
        }
        Response::redirect(self::BACK);
    }

    /** API-Schlüssel für den Schwachstellen-Feed. Leer lassen behält ihn, „entfernen" löscht ihn. */
    public function saveVulnDb(array $params = []): void
    {
        if (Input::bool('remove')) {
            SecuritySettings::save([VulnDb::SETTING_KEY => '']);
            AuditLog::record('vulndb_settings', 'removed');
            Flash::set('success', t('extras.saved'));
            Response::redirect(self::BACK . '#sv-extras-vulndb');
        }
        $schluessel = trim(Input::text('api_key'));
        if ($schluessel !== '') {
            if (!VulnDb::validKey($schluessel)) {
                Flash::set('error', t('vulndb.invalid_key'));
                Response::redirect(self::BACK . '#sv-extras-vulndb');
            }
            SecuritySettings::save([VulnDb::SETTING_KEY => $schluessel]);
            AuditLog::record('vulndb_settings', 'key');
        }
        if (VulnDb::configured()) {
            VulnDb::startRefresh();
            Flash::set('success', t('vulndb.refresh_started'));
        }
        Response::redirect(self::BACK . '#sv-extras-vulndb');
    }
}
