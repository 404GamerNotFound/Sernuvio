<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\BotBlocker;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\MaintenanceMode;
use Sernuvio\Core\Response;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Wartungsmodus einer Webseite speichern und die Webserver-Konfiguration neu
 * schreiben. Bedienen dürfen Administratoren und Besitzer mit der Funktion
 * »robots« — dieselbe wie bei der IP-/Bot-Sperre, da beides die Sichtbarkeit
 * der Webseite nach außen regelt und nur deren Webserver-Konfiguration anfasst.
 */
final class MaintenanceController
{
    public function save(array $params = []): void
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($website === null || !FeatureAccess::canOperate($website, 'robots')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        $id = (int) $website['id'];
        $back = '/websites/' . $id . '?tab=security#sv-maintenance';

        $liste = BotBlocker::parseIps(Input::raw('ips'));
        if ($liste['invalid'] !== []) {
            Flash::set('error', t('maintenance.invalid_ips', ['list' => implode(', ', array_slice($liste['invalid'], 0, 5))]));
            Response::redirect($back);
        }
        if (count($liste['ips']) > MaintenanceMode::MAX_IPS) {
            Flash::set('error', t('maintenance.too_many', ['max' => MaintenanceMode::MAX_IPS]));
            Response::redirect($back);
        }

        $enabled = Input::bool('enabled');

        try {
            MaintenanceMode::save($website, $enabled, $liste['ips']);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($back);
        }

        AuditLog::record('maintenance_saved', (string) $website['domain'], ($enabled ? 'an' : 'aus') . ' ips=' . count($liste['ips']));
        Flash::set('success', t('maintenance.saved'));

        // Eigene Adresse nicht in der Liste und Wartung an: Hinweis, nicht Verbot —
        // die Oberfläche selbst läuft unter einer anderen Webseite weiter.
        $eigene = LoginGuard::clientIp();
        if ($enabled && $eigene !== '' && !\Sernuvio\Core\AdminNetworks::contains($eigene, $liste['ips'])) {
            Flash::set('error', t('maintenance.own_ip_missing', ['ip' => $eigene]));
        }

        VhostManager::refreshWithFlash($website, 'maintenance.not_managed');

        Response::redirect($back);
    }
}
