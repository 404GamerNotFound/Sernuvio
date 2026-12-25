<?php
declare(strict_types=1);

/**
 * Holt den Schwachstellen-Feed (VulnDb) und legt den Auszug für die
 * installierten Plugins und Themes ab. Startet aus dem Planer (einmal am Tag)
 * oder von den Einstellungen aus, immer im Hintergrund.
 *
 *   php bin/vulndb.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\VulnDb;

App::init(dirname(__DIR__));

$sperre = fopen(VulnDb::dir() . '/worker.lock', 'c');
if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB)) {
    exit(0);
}

try {
    $ergebnis = VulnDb::refresh();
    echo $ergebnis['records'] . ' Einträge gelesen, ' . $ergebnis['entries'] . " passen zu installierten Teilen.\n";
} catch (RuntimeException $fehler) {
    fwrite(STDERR, 'Schwachstellen-Feed: ' . $fehler->getMessage() . "\n");
    exit(1);
}
