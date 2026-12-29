<?php
declare(strict_types=1);

/**
 * Sagt, ob der Server für Sernuvio eingerichtet ist.
 *
 *   php bin/doctor.php          alle Punkte mit Zustand
 *   php bin/doctor.php --quiet  nur das, was nicht passt
 *   php bin/doctor.php --json [--lang=de]   für Programme (Web-Einrichtung)
 *
 * Rückgabewert: 0 wenn nichts fehlt, 1 wenn ein Punkt zwingend fehlt.
 * Dieselben Punkte zeigt die Oberfläche unter Einstellungen → System.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\SystemCheck;
use Sernuvio\Core\Translator;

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
            fwrite(STDERR, Translator::cli('The system check could not be started as the panel user.', 'Systemprüfung konnte nicht als Panel-Benutzer gestartet werden.') . "\n");
            exit(1);
        }
        exit(proc_close($process));
    }
}

App::init(dirname(__DIR__));

$leise = in_array('--quiet', $argv, true);
$pruefung = new SystemCheck();
Translator::use(Translator::cliLocale());
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--lang=')) {
        Translator::use(substr($arg, 7));
    }
}
$punkte = $pruefung->all();

if (in_array('--json', $argv, true)) {
    echo json_encode(array_map(static fn (array $p): array => array_intersect_key($p,
        ['id' => 1, 'label' => 1, 'state' => 1, 'detail' => 1, 'hint' => 1]), $punkte), JSON_INVALID_UTF8_SUBSTITUTE), "\n";
    exit(0);
}

$zeichen = [
    SystemCheck::OK => '  ok  ',
    SystemCheck::WARN => Translator::cli(' warn ', ' fehlt'),
    SystemCheck::FAIL => Translator::cli(' FAIL ', ' FEHLT'),
];

echo "Sernuvio " . App::config('version', '') . Translator::cli(': system check', ' — Systemprüfung') . "\n";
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
printf(Translator::cli('%d fine, %d limited, %d required but missing.', '%d in Ordnung, %d eingeschränkt, %d fehlt zwingend.') . "\n",
    $zahl[SystemCheck::OK], $zahl[SystemCheck::WARN], $zahl[SystemCheck::FAIL]);

if (!SystemCheck::installed()) {
    echo "\n" . Translator::cli('The installer has not run here yet: ', 'Das Installationsskript ist hier noch nicht gelaufen: ') . "sudo ./install.sh\n";
}

exit($zahl[SystemCheck::FAIL] > 0 ? 1 : 0);
