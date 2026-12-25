<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\ClusterUpdates;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PanelUpdate;
use Sernuvio\Core\Response;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

/**
 * Pakete des Servers aktualisieren.
 *
 * Nur für Administratoren, und auch dann nur zwei Knöpfe: nachsehen und
 * aktualisieren. Was genau installiert wird, entscheidet die Paketverwaltung
 * des Servers, nicht diese Seite.
 */
final class UpdateController
{
    public function show(array $params = []): void
    {
        $manager = $this->open();

        View::render('settings/update', [
            'title' => t('update.title'),
            'breadcrumb' => [
                ['label' => t('nav.settings'), 'url' => '/settings'],
                ['label' => t('update.title')],
            ],
            'panel' => PanelUpdate::status(),
            'readiness' => $manager->readiness(),
            'clusterAvailable' => ClusterUpdates::available(),
            'clusterNodes' => ClusterUpdates::available() ? ClusterUpdates::status() : [],
            'status' => $manager->status(),
            'busy' => $manager->busy(),
            'jobs' => $manager->jobs(5),
            'schedule' => (string) App::config('update.schedule', ''),
            'scheduleHour' => (int) App::config('update.schedule_hour', 4),
            'scheduleWeekday' => (int) App::config('update.schedule_weekday', 7),
        ]);
    }

    /** Nachsehen, was anstünde. Fasst nichts an. */
    public function check(array $params = []): void
    {
        $this->queue(UpdateManager::ACTION_CHECK, 'flash.update_check_started');
    }

    /** Wirklich aktualisieren. */
    public function upgrade(array $params = []): void
    {
        $this->queue(UpdateManager::ACTION_UPGRADE, 'flash.update_started');
    }

    /** Bei sernuvio.de nach einer neuen Version des Panels fragen. */
    public function panelCheck(array $params = []): void
    {
        $this->open();
        $fehler = PanelUpdate::check();
        Flash::set($fehler === '' ? 'success' : 'error', $fehler !== '' ? $fehler
            : t(PanelUpdate::status()['available'] ? 'panel_update.found' : 'panel_update.up_to_date'));
        Response::redirect('/settings/update');
    }

    /**
     * Das Panel aktualisieren, samt Hosting-Servern: Haupt- und Hosting-Server sprechen
     * miteinander und sollen denselben Stand haben. Die Hosting-Server zuerst, weil der
     * eigene Lauf PHP neu lädt.
     */
    public function panelUpgrade(array $params = []): void
    {
        $manager = $this->open();
        $fehler = [];
        try {
            if (!PanelUpdate::status()['available']) {
                throw new RuntimeException(t('panel_update.up_to_date'));
            }
            $auftrag = $manager->createJob(UpdateManager::ACTION_PANEL);
            foreach (ClusterUpdates::available() ? ClusterUpdates::dispatch(UpdateManager::ACTION_PANEL) : [] as $knoten) {
                if (!$knoten['ok']) {
                    $fehler[] = $knoten['name'] . ': ' . $knoten['message'];
                }
            }
            AuditLog::record('panel_update', PanelUpdate::status()['latest']);
            $manager->startWorker($auftrag);
        } catch (RuntimeException $problem) {
            $fehler[] = $problem->getMessage();
        }
        Flash::set($fehler === [] ? 'success' : 'error', $fehler === [] ? t('panel_update.started') : implode(' · ', $fehler));
        Response::redirect('/settings/update');
    }

    /**
     * Den Auftrag auflegen — hier und, auf Wunsch, auf jedem Knoten.
     *
     * Der eigene Server zuerst: scheitert er, erfährt der Bediener das an
     * derselben Stelle wie bisher. Die Knoten danach, und ein Knoten, der
     * nicht antwortet, hält die übrigen nicht auf.
     */
    private function queue(string $action, string $meldung): void
    {
        $manager = $this->open();
        $imVerbund = Input::text('scope') === 'cluster' && ClusterUpdates::available();
        $meldungen = [];
        $fehler = [];

        try {
            $manager->startWorker($manager->createJob($action));
            $meldungen[] = t($meldung);
        } catch (RuntimeException $problem) {
            $fehler[] = t('update.this_server') . ': ' . $problem->getMessage();
        }

        if ($imVerbund) {
            foreach (ClusterUpdates::dispatch($action) as $knoten) {
                if ($knoten['ok']) {
                    $meldungen[] = t('update.node_started', ['name' => $knoten['name']]);
                } else {
                    $fehler[] = $knoten['name'] . ': ' . $knoten['message'];
                }
            }
        }

        if ($fehler !== []) {
            Flash::set('error', implode(' · ', $fehler));
        } elseif ($meldungen !== []) {
            Flash::set('success', implode(' · ', $meldungen));
        }

        Response::redirect('/settings/update');
    }

    private function open(): UpdateManager
    {
        if (!UpdateManager::isEnabled()) {
            Flash::set('error', t('flash.update_off'));
            Response::redirect('/settings/system');
        }

        return new UpdateManager();
    }
}
