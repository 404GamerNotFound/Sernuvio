<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\RobotsTxt;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * robots.txt einer Webseite speichern (Karte `#sv-robots` im Reiter Sicherheit).
 *
 * Bedienen dürfen Administratoren und Besitzer mit der Funktion »robots«. Eine
 * Vorlage wird auf den Inhalt des Formulars angewendet und gleich gespeichert,
 * damit eigene Änderungen im Textfeld nicht verloren gehen.
 */
final class RobotsController
{
    public function save(array $params = []): void
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($website === null || !FeatureAccess::canOperate($website, 'robots')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        $back = '/websites/' . (int) $website['id'] . '?tab=security#sv-robots';

        $inhalt = Input::raw('content');
        $modus = Input::text('mode');
        $vorlage = Input::text('preset');
        if (strlen($inhalt) > RobotsTxt::MAX_BYTES * 2) {
            Flash::set('error', t('robots.too_large', ['kb' => intdiv(RobotsTxt::MAX_BYTES, 1024)]));
            Response::redirect($back);
        }

        try {
            if ($vorlage !== '') {
                if (!in_array($vorlage, RobotsTxt::PRESETS, true)) {
                    throw new RuntimeException(t('robots.unknown_preset'));
                }
                $inhalt = RobotsTxt::applyPreset($inhalt, $vorlage, (string) $website['domain'], (bool) $website['ssl_enabled']);
                // Eine Vorlage ist nur sinnvoll, wenn Sernuvio die Datei auch ausliefert
                $modus = 'managed';
            }
            RobotsTxt::save($website, $modus, $inhalt, Input::bool('noindex'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect($back);
        }
        AuditLog::record('robots_saved', (string) $website['domain'], $modus . (Input::bool('noindex') ? ' noindex' : '')
            . ($vorlage !== '' ? ' preset=' . $vorlage : ''));

        $fehler = count(array_filter(RobotsTxt::lint($inhalt), static fn (array $h): bool => $h['level'] === 'error'));
        Flash::set($fehler > 0 ? 'error' : 'success', $fehler > 0 ? t('robots.saved_with_errors', ['count' => $fehler])
            : ($vorlage !== '' ? t('robots.preset_applied') : t('robots.saved')));

        VhostManager::refreshWithFlash($website, 'blocking.not_managed');

        Response::redirect($back);
    }
}
