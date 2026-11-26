<?php
declare(strict_types=1);

/**
 * Gibt die Dateien der Webseiten der Gruppe des Webservers und erlaubt ihr
 * das Schreiben.
 *
 * Nötig, seit die Oberfläche unter einem eigenen Benutzer läuft: Webserver
 * und Oberfläche sind dann zwei Benutzer, die dieselben Dateien brauchen.
 * Ohne diesen Durchgang käme der Dateimanager an eine Datei, die der
 * Webserver geschrieben hat, nicht mehr heran — und der Webserver nicht an
 * eine, die über die Oberfläche hochgeladen wurde.
 *
 *   php bin/share-files.php              alle Webseiten
 *   php bin/share-files.php --dry-run    nur zeigen, was anstünde
 *
 * Läuft als root (aus install.sh heraus) oder als Eigentümer der Dateien.
 * Fremde Verzeichnisse — Bestandswebseiten, die einem anderen Benutzer
 * gehören — bleiben unangetastet und werden benannt.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Repositories\WebsiteRepository;

App::init(dirname(__DIR__));

$trocken = in_array('--dry-run', $argv, true);
$gruppe = Hosting::webGroup();

echo 'Sernuvio ' . App::config('version', '') . " — Dateien der Webseiten freigeben\n";
echo "Gruppe: " . ($gruppe === '' ? '(keine)' : $gruppe)
    . sprintf(", Verzeichnisse %04o, Dateien %04o\n", Hosting::dirMode(), Hosting::fileMode());

if ($gruppe === '') {
    echo "hosting.web_group ist leer — nichts zu tun.\n";
    exit(0);
}

/** Wem gehört das Verzeichnis? */
$eigner = static function (string $pfad): ?string {
    $stat = @stat($pfad);

    if ($stat === false) {
        return null;
    }

    if (!function_exists('posix_getpwuid')) {
        return (string) $stat['uid'];
    }

    $info = @posix_getpwuid($stat['uid']);

    return is_array($info) ? (string) $info['name'] : (string) $stat['uid'];
};

$erlaubt = array_filter([
    (string) App::config('hosting.web_user', 'www-data'),
    function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? (string) (@posix_getpwuid(posix_geteuid())['name'] ?? '')
        : '',
    'root',
]);

$webseiten = (new WebsiteRepository())->all();
$gemacht = 0;
$uebersprungen = 0;

foreach ($webseiten as $webseite) {
    $domain = (string) $webseite['domain'];

    // Der Ordner der Webseite (Protokolle, Passwortdateien, Repository) und
    // das Dokumentenverzeichnis. Bei Bestandswebseiten liegt es woanders.
    $pfade = array_unique(array_filter([
        GitManager::websiteDir($domain),
        (string) $webseite['document_root'],
    ]));

    foreach ($pfade as $pfad) {
        if (!is_dir($pfad) || SiteIsolation::isReserved($pfad)) {
            continue;
        }

        $wem = $eigner($pfad);

        if ($wem !== null && !in_array($wem, $erlaubt, true)) {
            printf("  übersprungen  %-40s gehört %s\n", $pfad, $wem);
            $uebersprungen++;
            continue;
        }

        if ($trocken) {
            printf("  anstehend     %s\n", $pfad);
            continue;
        }

        if (Hosting::shareTree($pfad)) {
            printf("  freigegeben   %s\n", $pfad);
            $gemacht++;
        } else {
            printf("  unvollständig %s (einzelne Dateien gehören einem anderen Benutzer)\n", $pfad);
            $gemacht++;
        }
    }
}

printf(
    "\n%d Webseite(n), %d Verzeichnis(se) %s, %d übersprungen.\n",
    count($webseiten),
    $gemacht,
    $trocken ? 'anstehend' : 'bearbeitet',
    $uebersprungen
);

exit(0);
