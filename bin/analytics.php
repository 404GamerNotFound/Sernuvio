<?php
declare(strict_types=1);

/**
 * Statistik (Matomo): Abgleich der Seiten und Import der Zugriffsprotokolle.
 *
 *   php bin/analytics.php                  Arbeiter für den Planer: gleicht stündlich ab (nur Hauptserver)
 *                                          und importiert alle 15 Minuten. Läuft nie doppelt.
 *   php bin/analytics.php status           zeigt Rolle, Ziel und letzten Lauf
 *   php bin/analytics.php sync             legt fehlende Matomo-Seiten an, gibt Knoten den Schlüssel
 *   php bin/analytics.php import           importiert sofort
 *   php bin/analytics.php connect URL TOKEN
 *                                          verbindet einen Server ohne Hosting-Kanal (z. B. mit Spiegeln)
 *                                          mit dem Matomo des Hauptservers. Werte zeigt der Hauptserver
 *                                          unter Einstellungen → System → Statistik.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\Analytics;
use Sernuvio\Core\AnalyticsImport;
use Sernuvio\Core\App;

App::init(dirname(__DIR__));

$befehl = $argv[1] ?? 'worker';
$stateFile = App::root() . '/storage/analytics-state.json';
$state = is_readable($stateFile) ? (json_decode((string) file_get_contents($stateFile), true) ?: []) : [];
$speichern = static function (array $state) use ($stateFile): void {
    @file_put_contents($stateFile, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
};

if ($befehl === 'connect') {
    try {
        Analytics::connectNode((string) ($argv[2] ?? ''), (string) ($argv[3] ?? ''));
        echo "Verbunden. Der Planer importiert ab jetzt alle 15 Minuten.\n";
        exit(0);
    } catch (Throwable $fehler) {
        fwrite(STDERR, $fehler->getMessage() . "\n");
        exit(1);
    }
}

$config = Analytics::config();
if ($befehl === 'status') {
    if ($config === null) {
        echo "Statistik ist auf diesem Server nicht eingerichtet.\n";
        exit(0);
    }
    echo 'Rolle: ' . ($config['role'] === 'primary' ? 'Hauptserver (Matomo läuft hier)' : 'Knoten (schickt an den Hauptserver)') . "\n";
    echo 'Ziel: ' . $config['import_url'] . "\n";
    foreach (['last_sync' => 'Letzter Abgleich', 'last_import' => 'Letzter Import'] as $schluessel => $text) {
        echo $text . ': ' . (isset($state[$schluessel]) ? date('Y-m-d H:i:s', (int) $state[$schluessel]) : '–') . "\n";
    }
    if (isset($state['import'])) {
        echo 'Import: ' . json_encode($state['import'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    }
    exit(0);
}
if ($config === null) {
    // Ohne Einrichtung ist nichts zu tun; der Planer startet den Arbeiter trotzdem nicht
    exit(0);
}

$lock = fopen(App::root() . '/storage/analytics.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    if ($befehl !== 'worker') {
        fwrite(STDERR, "Es läuft bereits ein Durchgang.\n");
    }
    exit(0);
}

$jetzt = time();
$abgleichen = $befehl === 'sync' || ($befehl === 'worker' && $jetzt - (int) ($state['last_sync'] ?? 0) >= 3600);
$importieren = $befehl === 'import' || ($befehl === 'worker' && $jetzt - (int) ($state['last_import'] ?? 0) >= 900);
$code = 0;

if ($abgleichen && $config['role'] === 'primary') {
    try {
        $analytics = new Analytics();
        $state['sync'] = $analytics->syncSites();
        $state['nodes'] = $analytics->pushToNodes();
        $state['last_sync'] = $jetzt;
        if ($befehl !== 'worker') {
            echo 'Abgleich: ' . json_encode($state['sync'] + ['nodes' => $state['nodes']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
    } catch (Throwable $fehler) {
        $state['sync_error'] = $fehler->getMessage();
        fwrite(STDERR, 'Abgleich: ' . $fehler->getMessage() . "\n");
        $code = 1;
    }
}

if ($importieren) {
    try {
        $state['import'] = (new AnalyticsImport($config))->run();
        $state['last_import'] = $jetzt;
        unset($state['import_error']);
        if ($befehl !== 'worker') {
            echo 'Import: ' . json_encode($state['import'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        }
        if ($state['import']['errors'] !== []) {
            $code = 1;
        }
    } catch (Throwable $fehler) {
        $state['import_error'] = $fehler->getMessage();
        fwrite(STDERR, 'Import: ' . $fehler->getMessage() . "\n");
        $code = 1;
    }
}

$speichern($state);
flock($lock, LOCK_UN);
fclose($lock);
exit($code);
