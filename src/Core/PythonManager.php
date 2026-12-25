<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Python-Pakete für eine Webseite.
 *
 * **Die Mechanik steht in PackageJobs**, dieselbe wie bei Composer. Hier
 * steht, was Python eigen ist: die Vorgänge, die Form eines Paketnamens, das
 * Lesen von `requirements.txt` und das Einsammeln dessen, was tatsächlich
 * installiert ist.
 *
 * **Warum der Umweg über einen root-Helfer.** `pip install` führt Code aus,
 * den der Kunde gewählt hat: eine Quelldistribution bringt ihre eigene
 * `setup.py` mit, und pip führt sie aus. Also läuft pip über einen Helfer,
 * der Rechte **abgibt** — an das Konto der Webseite, sonst an den Benutzer
 * des Webservers; siehe deploy/sernuvio-python.
 *
 * **Die Umgebung liegt nicht im Dokumentenverzeichnis.** Anders als
 * `vendor/` muss eine venv nicht ausgeliefert werden, und sie enthält einen
 * Interpreter, jedes installierte Paket und unter Umständen Zugangsdaten in
 * einer `pip.conf`. Sie liegt deshalb unter
 * `/var/lib/sernuvio/python-envs/<kennung>`, dem Konto der Webseite gehörend
 * und 0700. Im Verzeichnis der Webseite bleibt `requirements.txt` — die
 * Datei des Kunden, die in seine Versionsverwaltung gehört.
 *
 * **Was installiert ist, steht in keiner Sperrdatei.** Python kennt nichts,
 * was `composer.lock` entspräche. Der Helfer hängt deshalb an jeden Lauf
 * einen `pip freeze`-Block an; `afterRun()` liest ihn aus dem Protokoll,
 * legt ihn daneben ab und kürzt das Protokoll wieder — so braucht die
 * Oberfläche weder einen zweiten Lauf noch Lesezugriff auf die Umgebung, die
 * ihr auch gar nicht offensteht.
 */
final class PythonManager extends PackageJobs
{
    protected const HELPER = '/usr/local/sbin/sernuvio-python';
    protected const SETTINGS = '/etc/sernuvio/python.ini';
    protected const REQUEST_VAR = 'SERNUVIO_PYTHON';
    protected const NAME = 'python';
    protected const BINARY_KEY = 'python';
    protected const JOBS = 'python-jobs';

    /** Die Datei, die ein Projekt beschreibt. Derselbe feste Name wie im Helfer. */
    public const REQUIREMENTS = 'requirements.txt';

    /** Der Block, den der Helfer ans Ende jedes Laufs hängt. */
    private const FREEZE_START = '--- sernuvio:freeze';
    private const FREEZE_END = '--- sernuvio:end';

    /**
     * Was eine Webseite anstoßen darf.
     *
     * Dieselbe Liste wie im Helfer — dort ist sie verbindlich, hier dient sie
     * der Oberfläche.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return ['install', 'update', 'add', 'remove', 'freeze', 'check', 'recreate'];
    }

    /**
     * Vorgänge, die etwas verändern. Nur sie sperren die Webseite.
     *
     * @return list<string>
     */
    public static function writing(): array
    {
        return ['install', 'update', 'add', 'remove', 'freeze', 'recreate'];
    }

    /**
     * pip kennt keine Entwicklungsabhängigkeiten wie Composer; der Auftrag
     * kommt mit den gemeinsamen Feldern aus.
     *
     * @param array<string, mixed> $website
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    protected static function payload(array $website, array $job): array
    {
        return [];
    }

    /**
     * Der Zustand des Projekts: was verlangt wird und was installiert ist.
     *
     * Gelesen, nicht ausgeführt — wie bei Composer. `requirements.txt` kommt
     * aus dem Verzeichnis der Webseite, die Liste des Installierten aus dem
     * letzten Lauf.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function info(array $website): array
    {
        $leer = ['has_requirements' => false, 'readable' => true, 'required' => [],
            'packages' => [], 'measured' => 0];
        $wurzel = self::root($website);

        if ($wurzel === null) {
            return $leer + ['packages' => self::packages((int) $website['id'])];
        }

        $datei = $wurzel . '/' . self::REQUIREMENTS;

        if (!is_file($datei) || (int) filesize($datei) > 1024 * 1024) {
            return $leer + ['packages' => self::packages((int) $website['id'])];
        }

        // Da und trotzdem nicht lesbar: bei einer isolierten Webseite kommt
        // der Panel-Benutzer über die Vorgabe-ACLs an die Dateien — es sei
        // denn, jemand hat eine Datei daran vorbei angelegt. Dann steht hier
        // besser „kann ich nicht lesen" als „gibt es nicht".
        if (!is_readable($datei)) {
            return ['has_requirements' => true, 'readable' => false, 'required' => [],
                'packages' => self::packages((int) $website['id']), 'measured' => (int) @filemtime($datei)];
        }

        $zeilen = [];

        foreach (preg_split('/\R/', (string) @file_get_contents($datei)) ?: [] as $zeile) {
            $zeile = trim($zeile);

            // Kommentare und Optionen stehen auch in einer requirements.txt.
            // Angezeigt wird, was ein Paket ist; der Rest bleibt der Datei.
            if ($zeile === '' || str_starts_with($zeile, '#') || str_starts_with($zeile, '-')) {
                continue;
            }

            $zeilen[] = mb_substr($zeile, 0, 160);

            if (count($zeilen) >= 500) {
                break;
            }
        }

        return [
            'has_requirements' => true,
            'readable' => true,
            'required' => $zeilen,
            'packages' => self::packages((int) $website['id']),
            'measured' => (int) @filemtime($datei),
        ];
    }

    /**
     * Die zuletzt gesehene Paketliste.
     *
     * @return list<array{name: string, version: string}>
     */
    public static function packages(int $id): array
    {
        $datei = self::directory() . '/' . $id . '.packages.json';
        $daten = is_file($datei) ? json_decode((string) @file_get_contents($datei), true) : null;

        return is_array($daten) ? array_values(array_filter($daten, 'is_array')) : [];
    }

    /**
     * Die Paketliste aus dem Protokoll holen.
     *
     * Der Helfer schreibt sie zwischen zwei festen Zeilen ans Ende. Hier
     * gelesen statt dort geschrieben, weil die Umgebung dem Konto der
     * Webseite gehört und dem Panel-Benutzer verschlossen ist — und das soll
     * sie auch bleiben.
     */
    protected static function afterRun(int $id): void
    {
        $text = (string) @file_get_contents(self::directory() . '/' . $id . '.log');
        $start = strrpos($text, self::FREEZE_START);

        if ($start === false) {
            return;
        }

        $block = substr($text, $start + strlen(self::FREEZE_START));
        $ende = strpos($block, self::FREEZE_END);
        $block = $ende === false ? $block : substr($block, 0, $ende);

        $pakete = [];

        foreach (preg_split('/\R/', $block) ?: [] as $zeile) {
            $zeile = trim($zeile);

            if ($zeile === '' || str_starts_with($zeile, '#') || str_starts_with($zeile, '-')) {
                continue;
            }

            // `name==version`, und bei allem anderen (etwa einem Paket aus
            // einer Datei oder einem Repository) steht die ganze Zeile als
            // Name da. Erfunden wird nichts.
            $teile = explode('==', $zeile, 2);

            $pakete[] = [
                'name' => mb_substr(trim($teile[0]), 0, 120),
                'version' => count($teile) === 2 ? mb_substr(trim($teile[1]), 0, 60) : '',
            ];

            if (count($pakete) >= 500) {
                break;
            }
        }

        @file_put_contents(self::directory() . '/' . $id . '.packages.json',
            json_encode($pakete, JSON_THROW_ON_ERROR), LOCK_EX);

        // Den Block aus dem Protokoll nehmen, nachdem er gelesen ist. Er ist
        // Maschinenverkehr zwischen Helfer und Panel; im Protokoll stünde er
        // doppelt zu dem, was die Oberfläche gleich daneben als Tabelle
        // zeigt. Die Seite lädt nach dem Lauf ohnehin neu und sieht dann die
        // gekürzte Fassung.
        $datei = self::directory() . '/' . $id . '.log';
        $handle = @fopen($datei, 'r+');

        if ($handle !== false) {
            if (flock($handle, LOCK_EX)) {
                ftruncate($handle, $start);
                flock($handle, LOCK_UN);
            }

            fclose($handle);
        }
    }

    /**
     * Ein Paketname, wie Python sie schreibt — mit Extras und Version.
     *
     * Dasselbe Muster wie im Helfer. Dort ist es verbindlich, hier fängt es
     * den Tippfehler ab, bevor ein Auftrag entsteht.
     */
    public static function validPackage(string $name): bool
    {
        if ($name === '' || strlen($name) > 160 || str_starts_with($name, '-')) {
            return false;
        }

        return (bool) preg_match(
            '#^[A-Za-z0-9][A-Za-z0-9._-]{0,98}(\[[A-Za-z0-9,._-]{1,60}\])?'
            . '((==|>=|<=|~=|!=|<|>)[A-Za-z0-9._*+!-]{1,40})?$#D',
            $name
        );
    }
}
