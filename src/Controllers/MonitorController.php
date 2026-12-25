<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use DateTimeImmutable;
use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\ClusterOverview;
use Sernuvio\Core\SyncStatus;
use Sernuvio\Core\SystemMetrics;
use Sernuvio\Core\View;
use Sernuvio\Repositories\MetricRepository;

/**
 * Leistungsanzeige des Servers.
 *
 * Nur für Administratoren: hier steht der Zustand der Maschine, nicht der
 * einer einzelnen Webseite.
 */
final class MonitorController
{
    /** Zeiträume, die die Seite anbietet: Schlüssel => Stunden. */
    private const RANGES = ['1h' => 1, '24h' => 24, '7d' => 168, '30d' => 720];

    public function index(array $params = []): void
    {
        if (!MonitorManager::isEnabled()) {
            Flash::set('error', t('flash.monitor_off'));
            Response::redirect('/');
        }

        $bereich = Input::query('range');
        $bereich = array_key_exists($bereich, self::RANGES) ? $bereich : '24h';
        $stunden = self::RANGES[$bereich];

        $monitor = new MonitorManager();
        $werte = new MetricRepository();

        $verlauf = $monitor->history($stunden);

        // Zu viele Punkte für die Breite einer Kurve: zusammenfassen, statt
        // tausend Linien zu zeichnen, die niemand auseinanderhalten kann.
        $verlauf = $this->verdichten($verlauf, 180);

        $jetzt = new DateTimeImmutable('now');
        $monat = $jetzt->format('Y-m');
        $tage = max(7, min(90, (int) ($stunden / 24) ?: 1));
        $von = $jetzt->modify('-' . ($tage - 1) . ' days')->format('Y-m-d');
        $bis = $jetzt->format('Y-m-d');

        View::render('monitor/index', [
            'title' => t('monitor.title'),
            'breadcrumb' => [['label' => t('monitor.title')]],
            'available' => SystemMetrics::available(),
            'topology' => ['peers' => ClusterOverview::peers()] + SyncStatus::overview(),
            'current' => $monitor->current(),
            'services' => $monitor->services(),
            'history' => $verlauf,
            'range' => $bereich,
            'ranges' => array_keys(self::RANGES),
            'diskPath' => $monitor->diskPath(),
            'trafficDays' => MonitorManager::fillDays(
                $werte->trafficPerDay($von, $bis),
                new DateTimeImmutable($von),
                new DateTimeImmutable($bis)
            ),
            'trafficSites' => $werte->trafficByWebsite($monat . '-01', $monat . '-31', 8),
            'month' => $monat,
            'sampleMinutes' => max(1, (int) App::config('monitor.sample_minutes', 5)),
            'samples' => $werte->countSamples(),
        ]);
    }

    /** Eine Messung von Hand anstoßen, damit die Seite nicht leer bleibt. */
    public function sample(array $params = []): void
    {
        if (!MonitorManager::isEnabled()) {
            Flash::set('error', t('flash.monitor_off'));
            Response::redirect('/');
        }

        try {
            $monitor = new MonitorManager();

            if (SystemMetrics::available()) {
                $monitor->sample();
            }

            $monitor->collectAll();
            Flash::set('success', t('flash.monitor_sampled'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }

        Response::redirect('/monitor');
    }

    /**
     * Messwerte auf höchstens so viele Punkte eindampfen. Gemittelt wird je
     * Gruppe; ein Fenster ohne Messung bleibt eine Lücke in der Kurve.
     *
     * @param list<array<string, mixed>> $zeilen
     * @return list<array<string, mixed>>
     */
    private function verdichten(array $zeilen, int $hoechstens): array
    {
        $anzahl = count($zeilen);

        if ($anzahl <= $hoechstens) {
            return $zeilen;
        }

        $gruppe = (int) ceil($anzahl / $hoechstens);
        $felder = ['load1', 'load5', 'load15', 'cpu_percent', 'mem_total', 'mem_used',
            'mem_cached', 'swap_total', 'swap_used', 'disk_total', 'disk_used',
            'net_rx', 'net_tx', 'processes'];
        $aus = [];

        foreach (array_chunk($zeilen, $gruppe) as $teil) {
            $zeile = $teil[count($teil) - 1];

            foreach ($felder as $feld) {
                $werte = [];

                foreach ($teil as $eintrag) {
                    if ($eintrag[$feld] !== null) {
                        $werte[] = (float) $eintrag[$feld];
                    }
                }

                $zeile[$feld] = $werte === [] ? null : array_sum($werte) / count($werte);
            }

            $aus[] = $zeile;
        }

        return $aus;
    }
}
