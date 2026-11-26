<?php
declare(strict_types=1);

/**
 * Sagt, ob der Server für Sernuvio eingerichtet ist.
 *
 *   php bin/doctor.php          alle Punkte mit Zustand
 *   php bin/doctor.php --quiet  nur das, was nicht passt
 *
 * Rückgabewert: 0 wenn nichts fehlt, 1 wenn ein Punkt zwingend fehlt.
 * Dieselben Punkte zeigt die Oberfläche unter Einstellungen → System.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\SystemCheck;

// Root diagnostics would otherwise report root's permissions, not the panel's.
$marker = SystemCheck::MARKER;
if (function_exists('posix_geteuid') && posix_geteuid() === 0
    && is_file($marker) && !is_link($marker) && fileowner($marker) === 0
    && (fileperms($marker) & 0022) === 0) {
    $installation = (string) file_get_contents($marker);
    if ((preg_match('/^Oberflaeche: ([a-z_][a-z0-9_-]*):/m', $installation, $panel)
        || preg_match('/^Webserver: .*Benutzer: ([a-z_][a-z0-9_-]*)$/m', $installation, $panel))
        && $panel[1] !== 'root') {
        $switch = is_executable('/usr/sbin/runuser') ? ['/usr/sbin/runuser', '-u'] : ['/usr/bin/sudo', '-u'];
        $process = proc_open([...$switch, $panel[1], '--', App::phpCli(), __FILE__, ...array_slice($argv, 1)],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        if (!is_resource($process)) {
            fwrite(STDERR, "Systemprüfung konnte nicht als Panel-Benutzer gestartet werden.\n");
            exit(1);
        }
        exit(proc_close($process));
    }
}

App::init(dirname(__DIR__));

$leise = in_array('--quiet', $argv, true);
$pruefung = new SystemCheck();
$punkte = $pruefung->all();

$zeichen = [
    SystemCheck::OK => '  ok  ',
    SystemCheck::WARN => ' fehlt',
    SystemCheck::FAIL => ' FEHLT',
];

echo "Sernuvio " . App::config('version', '') . " — Systemprüfung\n";
echo str_repeat('-', 72), "\n";

foreach ($punkte as $punkt) {
    if ($leise && $punkt['state'] === SystemCheck::OK) {
        continue;
    }

    $label = $punkt['label'] . str_repeat(' ', max(1, 28 - mb_strlen($punkt['label'])));
    printf("[%s]  %s%s\n", $zeichen[$punkt['state']], $label, $punkt['detail']);

    if ($punkt['hint'] !== '' && $punkt['state'] !== SystemCheck::OK) {
        printf("          %s\n", $punkt['hint']);
    }
}

$zahl = $pruefung->summary($punkte);
echo str_repeat('-', 72), "\n";
printf("%d in Ordnung, %d eingeschränkt, %d fehlt zwingend.\n",
    $zahl[SystemCheck::OK], $zahl[SystemCheck::WARN], $zahl[SystemCheck::FAIL]);

if (!SystemCheck::installed()) {
    echo "\nDas Installationsskript ist hier noch nicht gelaufen: sudo ./install.sh\n";
}

exit($zahl[SystemCheck::FAIL] > 0 ? 1 : 0);
