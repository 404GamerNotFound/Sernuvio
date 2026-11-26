<?php
declare(strict_types=1);

/**
 * Nimmt Vorschaubilder der Webseiten auf.
 *
 * Läuft mit den Rechten des Webserver-Benutzers, ohne sudo. Die Oberfläche
 * startet dieses Programm abgekoppelt, der Planer ebenfalls; von Hand geht es
 * auch:
 *
 *   php bin/screenshot.php --website=3     eine Webseite aufnehmen
 *   php bin/screenshot.php --stale         alle, deren Bild zu alt ist
 *   php bin/screenshot.php --all           alle, unabhängig vom Alter
 *   php bin/screenshot.php --check         nur sagen, ob ein Browser da ist
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

if (!ScreenshotManager::isEnabled()) {
    fwrite(STDERR, "Vorschaubilder sind abgeschaltet (screenshots.enabled).\n");
    exit(1);
}

$shots = new ScreenshotManager();
$websites = new WebsiteRepository();

if (in_array('--check', $argv, true)) {
    $browser = $shots->binary();
    echo $browser === null
        ? "Kein Browser gefunden. " . ScreenshotManager::installHint() . "\n"
        : "Browser: $browser\n";

    exit($browser === null ? 1 : 0);
}

if ($shots->binary() === null) {
    fwrite(STDERR, "Kein Browser gefunden. " . ScreenshotManager::installHint() . "\n");
    exit(1);
}

$einzeln = null;
foreach ($argv as $argument) {
    if (preg_match('/^--website=(\d+)$/', $argument, $match) === 1) {
        $einzeln = (int) $match[1];
    }
}

/** @var list<array<string, mixed>> $liste */
$liste = [];

if ($einzeln !== null) {
    $website = $websites->find($einzeln);

    if ($website === null) {
        fwrite(STDERR, "Webseite $einzeln gibt es nicht.\n");
        exit(1);
    }

    $liste[] = $website;
} elseif (in_array('--stale', $argv, true) || in_array('--all', $argv, true)) {
    $alle = in_array('--all', $argv, true);

    foreach ($websites->all() as $website) {
        if ($alle || $shots->isStale((int) $website['id'])) {
            $liste[] = $website;
        }
    }
} else {
    fwrite(STDERR, "Bitte --website=<id>, --stale, --all oder --check angeben.\n");
    exit(1);
}

$fehler = 0;

foreach ($liste as $website) {
    $ergebnis = $shots->capture($website);

    printf(
        "%-30s %s  %s\n",
        (string) $website['domain'],
        $ergebnis['ok'] ? 'ok    ' : 'Fehler',
        str_replace("\n", ' ', $ergebnis['message'])
    );

    if (!$ergebnis['ok']) {
        $fehler++;
    }
}

exit($fehler === 0 ? 0 : 1);
