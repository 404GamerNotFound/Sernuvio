<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AdminNetworks;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\BotBlocker;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\BlockingRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * IP- und Bot-Sperre einer Webseite speichern und die Webserver-Konfiguration
 * neu schreiben. Bedienen dürfen Administratoren und Besitzer mit der Funktion
 * »robots«: was hier entsteht, landet nur in der Konfiguration dieser einen
 * Webseite und wird von sernuvio-apply Zeile für Zeile geprüft.
 */
final class BlockingController
{
    public function save(array $params = []): void
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        // Besitz und Freischaltung (Funktion »robots«); Administratoren dürfen immer
        if ($website === null || !FeatureAccess::canOperate($website, 'robots')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        $id = (int) $website['id'];
        $back = '/websites/' . $id . '?tab=security#sv-blocking';

        $liste = BotBlocker::parseIps(Input::raw('ips'));
        if ($liste['invalid'] !== []) {
            Flash::set('error', t('blocking.invalid_ips', ['list' => implode(', ', array_slice($liste['invalid'], 0, 5))]));
            Response::redirect($back);
        }
        if (count($liste['ips']) > BotBlocker::MAX_IPS) {
            Flash::set('error', t('blocking.too_many', ['max' => BotBlocker::MAX_IPS]));
            Response::redirect($back);
        }

        (new BlockingRepository())->save($id, Input::bool('block_tools'), Input::bool('block_seo'), Input::bool('block_ai'), $liste['ips']);
        AuditLog::record('blocking_saved', (string) $website['domain'],
            implode(',', array_keys(array_filter(['tools' => Input::bool('block_tools'), 'seo' => Input::bool('block_seo'),
                'ai' => Input::bool('block_ai')]))) . ' ips=' . count($liste['ips']));

        // Sich selbst aussperren geht, ist aber selten gewollt: Hinweis statt Verbot,
        // denn die Oberfläche läuft unter einer anderen Adresse weiter.
        $eigene = LoginGuard::clientIp();
        $netze = array_map(static fn (string $n): string => (string) AdminNetworks::normalize($n), $liste['ips']);
        Flash::set('success', t('blocking.saved'));
        if ($eigene !== '' && AdminNetworks::contains($eigene, $netze)) {
            Flash::set('error', t('blocking.own_ip', ['ip' => $eigene]));
        }

        VhostManager::refreshWithFlash($website, 'blocking.not_managed');

        Response::redirect($back);
    }
}
