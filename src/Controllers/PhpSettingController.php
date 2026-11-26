<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PhpSettings;
use Sernuvio\Core\Response;
use Sernuvio\Repositories\PhpSettingRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * PHP-Einstellungen einer Webseite.
 *
 * Nur für Administratoren, wie der ganze Einstellungen-Reiter. Gespeichert
 * wird in die Datenbank und in die .user.ini im Dokumentenverzeichnis; die
 * Datenbank ist die Wahrheit, die Datei ihre Umsetzung.
 */
final class PhpSettingController
{
    /**
     * Der Rücksprung zum Reiter, aus dem die Änderung kam.
     *
     * @param array<string, mixed> $website
     */
    private static function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . (Auth::isAdmin() ? '#sv-settings' : '#sv-php');
    }

    public function save(array $params = []): void
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        // Besitz und Freischaltung — die Prüfung, die früher die Route
        // getragen hat (`admin: true`). Sie steht jetzt hier, weil nur an
        // dieser Stelle beides bekannt ist: wer fragt und worüber.
        if (!FeatureAccess::canOperate($website, 'php')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        // Der Reiter heißt beim Administrator anders als beim Kunden: dort
        // stehen die PHP-Werte in den Einstellungen, hier in einem eigenen
        // Reiter. Ein Rücksprung auf einen Reiter, den es nicht gibt, lässt
        // den Besucher auf der ersten Seite landen und rätseln, ob
        // gespeichert wurde.
        $back = self::back($website);

        if (!PhpSettings::isEnabled()) {
            Flash::set('error', t('flash.php_settings_off'));
            Response::redirect($back);
        }

        $repository = new PhpSettingRepository();
        $websiteId = (int) $website['id'];
        $fehler = [];
        $werte = [];

        foreach (array_keys(PhpSettings::allowed()) as $name) {
            // Punkte werden in Formularnamen zu Unterstrichen; date.timezone
            // kommt deshalb als date_timezone an.
            $eingabe = Input::text(str_replace('.', '_', $name));
            $geprueft = PhpSettings::clean($name, $eingabe);

            if (!$geprueft['ok']) {
                $fehler[] = $geprueft['error'];

                // Den bisherigen Wert behalten, statt ihn stillschweigend zu
                // verlieren, nur weil ein anderes Feld daneben lag.
                $werte[$name] = $repository->forWebsite($websiteId)[$name] ?? '';

                continue;
            }

            $werte[$name] = $geprueft['value'];
        }

        foreach ($werte as $name => $wert) {
            if ($wert === '') {
                $repository->unset($websiteId, $name);

                continue;
            }

            $repository->set($websiteId, $name, $wert);
        }

        try {
            PhpSettings::write($website, $repository->forWebsite($websiteId));
        } catch (RuntimeException $fehlerDatei) {
            Flash::set('error', $fehlerDatei->getMessage());
            Response::redirect($back);
        }

        if ($fehler !== []) {
            Flash::set('error', implode(' ', array_slice($fehler, 0, 3)));
            Response::redirect($back);
        }

        Flash::set('success', t('flash.php_settings_saved'));
        Response::redirect($back);
    }

    /** Alles zurück auf die Vorgaben des Servers. */
    public function reset(array $params = []): void
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        // Besitz und Freischaltung — die Prüfung, die früher die Route
        // getragen hat (`admin: true`). Sie steht jetzt hier, weil nur an
        // dieser Stelle beides bekannt ist: wer fragt und worüber.
        if (!FeatureAccess::canOperate($website, 'php')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        $repository = new PhpSettingRepository();
        $repository->clear((int) $website['id']);

        try {
            PhpSettings::write($website, []);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
            Response::redirect(self::back($website));
        }

        Flash::set('success', t('flash.php_settings_reset'));
        Response::redirect(self::back($website));
    }
}
