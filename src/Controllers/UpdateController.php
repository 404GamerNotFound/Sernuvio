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
use Sernuvio\Core\Version;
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
        $knoten = ClusterUpdates::available() ? ClusterUpdates::status() : [];

        View::render('settings/update', [
            'title' => t('update.title'),
            'breadcrumb' => [
                ['label' => t('nav.settings'), 'url' => '/settings'],
                ['label' => t('update.title')],
            ],
            'panel' => PanelUpdate::status(),
            'auto' => PanelUpdate::autoInfo(time()),
            'readiness' => $manager->readiness(),
            'clusterAvailable' => ClusterUpdates::available(),
            'clusterNodes' => $knoten,
            'nodesBehind' => ClusterUpdates::behind($knoten),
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

    /** Den laufenden Durchgang abbrechen, hier oder auf einem Hosting-Server (Feld „node“). */
    public function cancel(array $params = []): void
    {
        $manager = $this->open();
        $knoten = Input::int('node');
        try {
            if ($knoten > 0) {
                $antwort = ClusterUpdates::dispatch(UpdateManager::CANCEL, [$knoten])[$knoten] ?? throw new RuntimeException(t('hosting.invalid_request'));
                if (!$antwort['ok']) {
                    throw new RuntimeException($antwort['name'] . ': ' . $antwort['message']);
                }
            }
            $etwas = $knoten > 0 || $manager->cancel();
            if ($etwas) {
                AuditLog::record('update_cancelled', $antwort['name'] ?? '');
            }
            Flash::set('success', t($etwas ? 'update.cancel_started' : 'update.cancel_nothing'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect('/settings/update');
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

    /** Das Panel aktualisieren, samt Hosting-Servern (PanelUpdate::start()). */
    public function panelUpgrade(array $params = []): void
    {
        $this->open();
        try {
            if (!PanelUpdate::status()['available']) {
                throw new RuntimeException(t('panel_update.up_to_date'));
            }
            [, $fehler] = PanelUpdate::start();
        } catch (RuntimeException $problem) {
            $fehler = [$problem->getMessage()];
        }
        Flash::set($fehler === [] ? 'success' : 'error', $fehler === [] ? t('panel_update.started') : implode(' · ', $fehler));
        Response::redirect('/settings/update');
    }

    /** Nur die Hosting-Server nachholen, die mit einer älteren Fassung laufen als dieser. */
    public function nodesUpgrade(array $params = []): void
    {
        $this->open();
        $alt = ClusterUpdates::available() ? ClusterUpdates::behind(ClusterUpdates::status()) : [];
        $fehler = [];
        foreach ($alt === [] ? [] : ClusterUpdates::dispatch(UpdateManager::ACTION_PANEL, $alt) as $knoten) {
            if (!$knoten['ok']) {
                $fehler[] = $knoten['name'] . ': ' . $knoten['message'];
            }
        }
        if ($alt !== []) {
            AuditLog::record('panel_update', Version::NUMBER, t('update.nodes'));
        }
        Flash::set($fehler === [] ? 'success' : 'error', $fehler === []
            ? t($alt === [] ? 'panel_update.up_to_date' : 'panel_update.started') : implode(' · ', $fehler));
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
