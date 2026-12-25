<?php
declare(strict_types=1);

/**
 * Führt eingereihte Paketvorgänge aus — für Composer und für Python.
 *
 * Abgekoppelt, weil ein `composer update` oder ein `pip install` Minuten
 * dauert und eine Anfrage das nicht aussitzen soll. Welche Art Vorgang
 * gemeint ist, steht im ersten Argument; alles andere ist für beide gleich,
 * und darum gibt es diesen Arbeiter nur einmal.
 *
 * Die Sperre verhindert, dass zwei Arbeiter derselben Art nebeneinander
 * laufen. Composer und Python dürfen sich dagegen überschneiden: sie teilen
 * weder Verzeichnis noch Werkzeug.
 *
 * Aufruf: php bin/package-worker.php composer|python|nodejs|wordpress|malware
 */

require __DIR__ . '/../vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\ComposerManager;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\NodeApps;
use Sernuvio\Core\PhpApp;
use Sernuvio\Core\PythonManager;
use Sernuvio\Core\WordPress;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

/** @var array<string, class-string<Sernuvio\Core\PackageJobs>> $arten */
$arten = ['composer' => ComposerManager::class, 'python' => PythonManager::class, 'nodejs' => NodeApps::class,
    'wordpress' => WordPress::class, 'malware' => MalwareScan::class, 'phpapp' => PhpApp::class];
$art = (string) ($argv[1] ?? '');

if (!isset($arten[$art])) {
    fwrite(STDERR, "Aufruf: php bin/package-worker.php " . implode('|', array_keys($arten)) . "\n");
    exit(2);
}

$verwalter = $arten[$art];
$verzeichnis = App::root() . '/storage/' . $art . '-jobs';

if (!is_dir($verzeichnis)) {
    @mkdir($verzeichnis, 0700, true);
}

$sperre = fopen($verzeichnis . '/.worker', 'c');

if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB)) {
    // Es läuft schon einer. Er nimmt auch das mit, was gerade dazugekommen ist.
    exit(0);
}

$webseiten = new WebsiteRepository();

foreach ($verwalter::pending() as $id) {
    $website = $webseiten->find($id);

    if ($website === null) {
        $verwalter::forget($id);
        continue;
    }

    try {
        $verwalter::run($website);
    } catch (Throwable $fehler) {
        error_log('Sernuvio ' . $art . ' (' . $id . '): ' . $fehler->getMessage());
    }
}
