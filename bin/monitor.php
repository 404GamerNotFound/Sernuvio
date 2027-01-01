<?php
declare(strict_types=1);

/**
 * Messwerte für die Leistungsanzeige.
 *
 * Im Normalfall ruft der Planer das selbst auf; dieses Programm ist für die
 * Kommandozeile und zum Nachsehen, ob die Messung tut, was sie soll.
 *
 * Aufrufe:
 *   php bin/monitor.php                eine Messung schreiben und Traffic zählen
 *   php bin/monitor.php --now          nur die aktuellen Werte zeigen, nichts speichern
 *   php bin/monitor.php --traffic      nur den Traffic zählen
 *   php bin/monitor.php --website=<domain>  Zugriffsprotokoll prüfen und Traffic dieser Domain zählen
 *   php bin/monitor.php --flow         Platz je Bereich messen (Mail, Datenbanken, Spiele …), für das Flussbild
 *   php bin/monitor.php --prune        alte Messwerte wegräumen
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\NotificationManager;
use Sernuvio\Core\SystemMetrics;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

if (!MonitorManager::isEnabled()) {
    fwrite(STDERR, "Die Leistungsanzeige ist abgeschaltet (monitor.enabled).\n");
    exit(1);
}

CronManager::applyTimezone();

$monitor = new MonitorManager();

if (in_array('--now', $argv, true)) {
    $werte = $monitor->current();

    if (!$werte['available']) {
        fwrite(STDERR, "Auf diesem System gibt es kein /proc — es lässt sich nichts messen.\n");
        exit(1);
    }

    printf("Stand %s\n", (string) $werte['taken_at']);
    printf("  Last        %s (%d Kerne)\n",
        $werte['load'] === null ? '?' : implode('  ', [
            number_format((float) $werte['load']['load1'], 2),
            number_format((float) $werte['load']['load5'], 2),
            number_format((float) $werte['load']['load15'], 2),
        ]),
        (int) ($werte['load']['cores'] ?? 0));
    printf("  CPU         %s\n", $werte['cpu_percent'] === null ? '?' : $werte['cpu_percent'] . ' %');
    printf("  Speicher    %s von %s\n",
        groesse((int) ($werte['memory']['used'] ?? 0)),
        groesse((int) ($werte['memory']['total'] ?? 0)));
    printf("  Auslagerung %s von %s\n",
        groesse((int) ($werte['memory']['swap_used'] ?? 0)),
        groesse((int) ($werte['memory']['swap_total'] ?? 0)));
    printf("  Platte      %s von %s (%s)\n",
        groesse((int) ($werte['disk']['used'] ?? 0)),
        groesse((int) ($werte['disk']['total'] ?? 0)),
        $monitor->diskPath());
    printf("  Netz        ↓ %s/s  ↑ %s/s\n",
        groesse((int) ($werte['net_rx'] ?? 0)), groesse((int) ($werte['net_tx'] ?? 0)));
    printf("  Prozesse    %d\n", (int) ($werte['processes'] ?? 0));
    printf("  Laufzeit    %s\n", dauer((int) ($werte['uptime'] ?? 0)));

    foreach ($monitor->services() as $dienst) {
        printf("  %-11s %s\n", $dienst['name'], $dienst['running'] ? 'läuft' : 'läuft nicht');
    }

    exit(0);
}

if (in_array('--flow', $argv, true)) {
    $sperre = fopen($monitor->runDir() . '/flow.lock', 'c');
    if ($sperre !== false && flock($sperre, LOCK_EX | LOCK_NB)) {
        \Sernuvio\Core\ResourceFlow::measureDisk();
    }
    exit(0);
}

if (in_array('--prune', $argv, true)) {
    printf("%d alte Zeilen entfernt.\n", $monitor->prune());
    exit(0);
}

foreach ($argv as $argument) {
    if (!str_starts_with($argument, '--website=')) {
        continue;
    }

    $domain = strtolower(substr($argument, strlen('--website=')));
    $website = (new WebsiteRepository())->findByDomain($domain);
    if ($website === null) {
        fwrite(STDERR, "Unter der Domain $domain ist keine Webseite eingetragen.\n");
        exit(1);
    }

    $logs = new LogManager();
    $path = $logs->path($website, 'access');
    $status = $logs->accessStatus($path);
    printf("%s — Zugriffsprotokoll: %s\n", $domain, $path ?? 'kein gültiger Pfad');

    if ($status !== 'ready') {
        $message = match ($status) {
            'disabled' => 'Die Protokollfunktion ist deaktiviert (logs.enabled).',
            'missing' => 'An diesem Pfad wurde keine Datei gefunden. Der vHost braucht ein eigenes Zugriffsprotokoll.',
            'unreadable' => 'Die Datei ist für den aktuellen Benutzer nicht lesbar.',
            default => 'Die konfigurierte Zugriffsprotokolldatei ist ungültig.',
        };
        fwrite(STDERR, $message . "\n");
        exit(1);
    }

    $traffic = $monitor->collectTraffic($website);
    printf("Neu gezählt: %d Anfragen, %s, %d Fehler.\n", $traffic['requests'], groesse($traffic['bytes']), $traffic['errors']);
    if ($traffic['read'] > 0 && $traffic['requests'] === 0) {
        fwrite(STDERR, "Die neuen Zeilen entsprechen keinem unterstützten Zugriffsprotokollformat.\n");
        exit(1);
    }
    exit(0);
}

$nurTraffic = in_array('--traffic', $argv, true);

if (!$nurTraffic) {
    if (!SystemMetrics::available()) {
        fwrite(STDERR, "Auf diesem System gibt es kein /proc — es wird nur der Traffic gezählt.\n");
    } else {
        $zeile = $monitor->sample();
        (new NotificationManager())->checkServer($zeile);
        printf("Messung geschrieben: %s, CPU %s, Last %s\n",
            (string) $zeile['taken_at'],
            $zeile['cpu_percent'] === null ? '?' : $zeile['cpu_percent'] . ' %',
            $zeile['load1'] === null ? '?' : number_format((float) $zeile['load1'], 2));
    }
}

$traffic = $monitor->collectAll();
printf("Traffic gezählt: %d Webseite(n), %s, %d Anfragen.\n",
    $traffic['websites'], groesse($traffic['bytes']), $traffic['requests']);

function groesse(int $bytes): string
{
    $einheiten = ['B', 'KB', 'MB', 'GB', 'TB'];
    $wert = (float) $bytes;
    $i = 0;

    while ($wert >= 1024 && $i < count($einheiten) - 1) {
        $wert /= 1024;
        $i++;
    }

    return ($i === 0 ? (string) (int) $wert : number_format($wert, 1, ',', '.')) . ' ' . $einheiten[$i];
}

function dauer(int $sekunden): string
{
    $tage = intdiv($sekunden, 86400);
    $stunden = intdiv($sekunden % 86400, 3600);
    $minuten = intdiv($sekunden % 3600, 60);

    return $tage > 0
        ? sprintf('%d Tage, %d Std.', $tage, $stunden)
        : sprintf('%d Std. %d Min.', $stunden, $minuten);
}
