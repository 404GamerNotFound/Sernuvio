<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\DiscoveryManager;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;

/**
 * Bestehende Webseiten des Servers finden und übernehmen.
 *
 * Nur für Administratoren: hier entstehen Webseiten, und wer das darf,
 * entscheidet auch, ob Sernuvio deren Webserver-Konfiguration anfasst.
 */
final class DiscoveryController
{
    /** Die Liste der gefundenen, noch unbekannten Webseiten. */
    public function index(array $params = []): void
    {
        $manager = $this->open();
        $ergebnis = $manager->scan();

        View::render('websites/discover', [
            'title' => t('discovery.title'),
            'breadcrumb' => [
                ['label' => t('nav.websites'), 'url' => '/websites'],
                ['label' => t('discovery.title')],
            ],
            'ok' => $ergebnis['ok'],
            'error' => $ergebnis['error'],
            'found' => $ergebnis['found'],
            'sites' => $ergebnis['sites'],
            'skipped' => $ergebnis['skipped'],
            'helper' => $manager->helperInstalled(),
        ]);
    }

    /**
     * Die angekreuzten Webseiten übernehmen.
     *
     * Was im Formular steht, wird nicht geglaubt: der Server wird noch einmal
     * gefragt, und übernommen wird nur, was dort auch wirklich steht. Sonst
     * ließe sich über ein nachgebautes Formular eine Webseite mit beliebigem
     * Dokumentenverzeichnis anlegen.
     */
    public function import(array $params = []): void
    {
        $manager = $this->open();
        $ergebnis = $manager->scan();

        if (!$ergebnis['ok']) {
            Flash::set('error', $ergebnis['error']);
            Response::redirect('/websites/discover');
        }

        $gewaehlt = (array) ($_POST['import'] ?? []);
        $verwalten = (array) ($_POST['manage'] ?? []);

        if ($gewaehlt === []) {
            Flash::set('error', t('discovery.nothing_selected'));
            Response::redirect('/websites/discover');
        }

        $uebernommen = [];
        $fehler = [];

        foreach ($ergebnis['sites'] as $site) {
            $domain = (string) $site['domain'];

            if (!isset($gewaehlt[$domain])) {
                continue;
            }

            $antwort = $manager->import($site, isset($verwalten[$domain]));

            if ($antwort['ok']) {
                $uebernommen[] = $domain;

                continue;
            }

            $fehler[] = $antwort['message'];
        }

        if ($uebernommen !== []) {
            Flash::set('success', t('discovery.imported', [
                'count' => count($uebernommen),
                'names' => implode(', ', array_slice($uebernommen, 0, 5)),
            ]));
        }

        if ($fehler !== []) {
            Flash::set('error', implode(' ', array_slice($fehler, 0, 3)));
        }

        Response::redirect($uebernommen === [] ? '/websites/discover' : '/websites');
    }

    private function open(): DiscoveryManager
    {
        if (!DiscoveryManager::isEnabled()) {
            Flash::set('error', t('discovery.off'));
            Response::redirect('/websites');
        }

        return new DiscoveryManager();
    }
}
