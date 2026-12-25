<?php
declare(strict_types=1);

/**
 * Arbeitet die Umzugsaufträge aus Plesk ab (PleskImport, PleskMigration).
 *
 * Die Oberfläche startet das Skript im Hintergrund, unter dem Panel-Benutzer.
 * Ein Auftrag enthält nur Domain, Teile und Besitzer; was übernommen wird,
 * steht im zwischengespeicherten Bestand — eine untergeschobene Auftragsdatei
 * kann nichts bestimmen, was dort nicht steht.
 *
 *   php bin/plesk-import.php   offene Aufträge abarbeiten
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\PleskImport;
use Sernuvio\Core\PleskMigration;

App::init(dirname(__DIR__));

$import = new PleskImport();

// Nur ein Lauf gleichzeitig: zwei Umzüge parallel teilen sich Leitung und Platte
@mkdir(PleskImport::dir(), 0700, true);
$lock = fopen(PleskImport::dir() . '/worker.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0);
}

$sites = [];
foreach (PleskImport::cachedInventory()['sites'] as $site) {
    if (is_array($site) && is_string($site['domain'] ?? null)) {
        $sites[$site['domain']] = $site;
    }
}

foreach ($import->pendingJobs() as $job) {
    $id = (string) $job['id'];
    if (!$import->claim($id)) {
        continue;
    }
    $log = static function (string $text) use ($import, $id): void {
        $import->appendLog($id, $text);
    };
    $ok = false;
    try {
        $site = $sites[$job['domain']] ?? null;
        if ($site === null) {
            $log('[' . gmdate('H:i:s') . '] ' . $job['domain'] . " steht nicht im Bestand. Bitte den Bestand neu lesen.\n");
        } else {
            $log('[' . gmdate('H:i:s') . '] Umzug von ' . $job['domain'] . ' (' . implode(', ', $job['parts']) . ")\n");
            $ok = (new PleskMigration($log))->run($site, $job['parts'], (int) $job['owner_id']);
            $log('[' . gmdate('H:i:s') . '] ' . ($ok ? 'Fertig.' : 'Mit Fehlern beendet, siehe oben.') . "\n");
        }
    } catch (Throwable $error) {
        $log('[' . gmdate('H:i:s') . '] Abgebrochen: ' . $error->getMessage() . "\n");
    }
    $import->finish($id, $ok);
}

flock($lock, LOCK_UN);
fclose($lock);
