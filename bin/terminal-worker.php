<?php
declare(strict_types=1);

/**
 * Hält das Pseudoterminal einer Sitzung.
 *
 * Läuft abgekoppelt weiter, nachdem die Anfrage, die ihn gestartet hat, längst
 * beantwortet ist — dasselbe Muster wie bei den übrigen Hintergrundarbeiten
 * des Projekts. Der Grund ist hier aber ein anderer und zwingender: PHP-FPM
 * beantwortet Anfragen, es hält keine Verbindungen. Eine Shell lebt zwischen
 * den Anfragen weiter, also braucht sie einen Prozess, der zwischen den
 * Anfragen weiterlebt.
 *
 * Verständigung über Dateien im Sitzungsverzeichnis, nicht über einen Socket:
 *
 *   in       Was der Browser getippt hat. Die Oberfläche hängt an, dieser
 *            Prozess merkt sich, wie weit er gelesen hat.
 *   out      Was die Shell ausgegeben hat. Umgekehrt dasselbe.
 *   meta     Wem die Sitzung gehört, seit wann, und wie weit out beschnitten
 *            wurde.
 *   schluss  Liegt da, wenn die Shell beendet ist.
 *
 * Das wirkt altmodisch gegenüber einem Socket, hat aber drei Eigenschaften,
 * die hier zählen: es überlebt den Neustart des Webservers, es braucht keine
 * zweite Zustellungsart im Cluster, und ein Sitzungsstand lässt sich im
 * Fehlerfall einfach ansehen.
 *
 * Aufruf: php bin/terminal-worker.php <kennung>
 */

require __DIR__ . '/../vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\Terminal;

App::init(dirname(__DIR__));

$kennung = (string) ($argv[1] ?? '');
if (!Terminal::isToken($kennung)) {
    fwrite(STDERR, "Ungueltige Sitzungskennung.\n");
    exit(1);
}

$ordner = Terminal::directory($kennung);
$meta = Terminal::readMeta($kennung);

if ($meta === null || is_file($ordner . '/schluss')) {
    fwrite(STDERR, "Sitzung nicht vorhanden.\n");
    exit(1);
}

// Nur ein Arbeiter je Sitzung. Zwei würden sich dieselbe Tastatur teilen.
$sperre = fopen($ordner . '/sperre', 'c');
if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Fuer diese Sitzung laeuft schon ein Arbeiter.\n");
    exit(1);
}

$spalten = (int) $meta['columns'];
$zeilen = (int) $meta['rows'];
$befehl = Terminal::shellCommand($meta);
$umgebung = Terminal::shellEnvironment($meta);

$prozess = proc_open($befehl, [0 => ['pty'], 1 => ['pty'], 2 => ['pty']], $leitungen,
    Terminal::shellDirectory($meta), $umgebung);

if (!is_resource($prozess)) {
    Terminal::finish($kennung, 'Die Shell liess sich nicht starten.');
    exit(1);
}

$status = proc_get_status($prozess);
$meta['pid'] = (int) ($status['pid'] ?? 0);
Terminal::writeMeta($kennung, $meta);

stream_set_blocking($leitungen[0], false);
stream_set_blocking($leitungen[1], false);

$gelesen = 0;          // wie weit "in" gelesen wurde
$beginn = time();
$zuletzt = time();     // letzte Regung: Eingabe oder Abruf der Oberfläche
$grund = '';

while (true) {
    // --- Ausgabe der Shell einsammeln ---
    $lesbar = [$leitungen[1]];
    $schreibbar = null;
    $fehlerhaft = null;

    // 40 ms: kurz genug, dass Tippen flüssig wirkt, lang genug, dass ein
    // untätiges Terminal den Prozessor nicht beschäftigt.
    if (stream_select($lesbar, $schreibbar, $fehlerhaft, 0, 40000) > 0) {
        $teil = fread($leitungen[1], 65536);

        if ($teil === false || $teil === '') {
            // Leseende: die Shell ist fort.
            $grund = '';
            break;
        }

        Terminal::appendOutput($kennung, $teil);
    }

    // --- Eingabe der Oberfläche weiterreichen ---
    clearstatcache(true, $ordner . '/in');
    $groesse = is_file($ordner . '/in') ? (int) filesize($ordner . '/in') : 0;

    if ($groesse > $gelesen) {
        $datei = fopen($ordner . '/in', 'r');
        if ($datei !== false) {
            fseek($datei, $gelesen);
            $neu = (string) stream_get_contents($datei);
            fclose($datei);
            $gelesen += strlen($neu);

            if ($neu !== '') {
                fwrite($leitungen[0], $neu);
                $zuletzt = time();
            }
        }
    } elseif ($groesse < $gelesen) {
        // Die Datei wurde gekürzt — dann beginnt die Zählung neu, sonst
        // würde der Rest der Sitzung stumm bleiben.
        $gelesen = $groesse;
    }

    // --- Lebt die Shell noch? ---
    $status = proc_get_status($prozess);
    if (!$status['running']) {
        // Letzte Ausgabe noch abholen, sonst fehlt die Abschiedszeile.
        $rest = (string) stream_get_contents($leitungen[1]);
        if ($rest !== '') {
            Terminal::appendOutput($kennung, $rest);
        }
        break;
    }

    // --- Abbruch von außen ---
    if (is_file($ordner . '/stop')) {
        $grund = 'closed';
        break;
    }

    // --- Zeitabläufe ---
    $meta = Terminal::readMeta($kennung) ?? $meta;
    $geseheneRegung = max($zuletzt, (int) ($meta['seen'] ?? 0));

    if (time() - $geseheneRegung > Terminal::IDLE_SECONDS) {
        $grund = 'idle';
        break;
    }

    if (time() - $beginn > Terminal::MAX_SECONDS) {
        $grund = 'expired';
        break;
    }
}

// Abräumen. Eine interaktive Shell beachtet SIGTERM nicht — sie fängt es ab,
// weil ein Benutzer am Terminal nicht durch ein versehentliches kill
// verschwinden soll. Hier gibt es keinen Benutzer mehr, der etwas retten
// könnte, also erst den Master schließen (die Shell sieht das Ende ihrer
// Leitung) und dann KILL.
@fclose($leitungen[0]);
@fclose($leitungen[1]);

$status = proc_get_status($prozess);
if ($status['running']) {
    proc_terminate($prozess, SIGHUP);
    usleep(200000);

    if (proc_get_status($prozess)['running']) {
        proc_terminate($prozess, SIGKILL);
    }
}
proc_close($prozess);

Terminal::finish($kennung, $grund);
