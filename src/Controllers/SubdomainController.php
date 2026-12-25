<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\Flash;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Subdomains;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Eine Unterdomain anlegen — als eigene Webseite mit eigenem Verzeichnis.
 *
 * **Kein zweiter Anlegeweg.** Hier wird nur aus Label und Hauptdomain der
 * Name gebaut und der Besitzer übernommen; angelegt wird von
 * WebsiteController::store(), mit allem, was dort geprüft wird: Paketgrenzen,
 * belegte Domains, Platzierung auf einem Knoten, Einstiegspaket.
 */
final class SubdomainController
{
    public function store(array $params = []): void
    {
        $eltern = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($eltern === null || !Subdomains::canAdd($eltern)) {
            Flash::set('error', t('subdomain.not_allowed'));
            Response::redirect('/websites');
        }

        $label = strtolower(Input::text('label'));
        $domain = $label . '.' . $eltern['domain'];
        $zurueck = '/websites/' . (int) $eltern['id'] . '#sv-subdomains';

        if (!Subdomains::validLabel($label) || !Hosting::isValidHostname($domain)) {
            Flash::set('error', t('subdomain.invalid'));
            Response::redirect($zurueck);
        }

        // Die Felder, die das Anlegeformular sonst schickt. Ein Kunde bekommt
        // seine Webseite ohnehin auf sein Konto; für Administratoren gilt der
        // Besitzer der Hauptdomain, damit beide zusammengehören.
        $_POST['name'] = $domain;
        $_POST['domain'] = $domain;
        $_POST['document_root'] = '';
        // Nur ein Kundenkonto ist ein Besitzer im Sinne des Formulars; eine
        // Webseite, die einem Administrator „gehört", bleibt ohne Besitzer.
        $besitzer = (new UserRepository())->find((int) ($eltern['owner_id'] ?? 0));
        $_POST['owner_id'] = $besitzer !== null && $besitzer['role'] === 'user' ? (string) (int) $besitzer['id'] : '0';
        // Leer angelegt; WordPress lässt sich danach über den Starter der neuen
        // Webseite oder per Kopie (Staging) hineinbringen.
        $_POST['starter'] = 'empty';

        Subdomains::forget();
        (new WebsiteController())->store();
    }
}
