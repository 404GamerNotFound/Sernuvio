<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Ein fremdes Programm starten, mitlesen, nach einer Frist abbrechen.
 *
 * Dieselbe Schleife stand zweimal im Projekt — beim Cron und beim
 * Bildschirmfoto —, und beide Male mit denselben vier Feinheiten, die man
 * erst nach dem ersten Fehlschlag hineinschreibt:
 *
 *   - **Nicht blockierend lesen und `stream_select()`.** Wer stumpf
 *     `stream_get_contents()` aufruft, wartet auf das Programmende und kann
 *     keine Frist durchsetzen.
 *   - **Beide Leitungen zusammen.** Füllt sich die eine Leitung, während nur
 *     die andere gelesen wird, blockiert das Programm im Schreiben und
 *     scheint zu hängen.
 *   - **Erst nach dem Lesen auf das Ende prüfen**, sonst gehen die letzten
 *     Zeilen verloren.
 *   - **Nach dem Abbruch weiterlesen**: was schon geschrieben wurde, ist oft
 *     genau die Zeile, die erklärt, warum es zu lange dauerte.
 *
 * Abgebrochen wird mit Rückgabewert 124 — wie `timeout(1)`, damit die
 * Oberfläche nicht zwei Arten von Zeitüberschreitung kennen muss.
 */
final class ProcessRunner
{
    /**
     * Hält kein Helfer mehr diese Sperre? Dann ist ein Auftrag, der als laufend dasteht, abgebrochen. Lässt sich die
     * Datei nicht lesen, bleibt die Frage offen (false).
     */
    public static function lockFree(string $path): bool
    {
        $datei = @fopen($path, 'r');
        if ($datei === false) {
            return false;
        }
        $frei = flock($datei, LOCK_SH | LOCK_NB);
        fclose($datei);

        return $frei;
    }

    /**
     * @param list<string> $args Programm und Argumente, nie eine Zeichenkette
     * @param array<string, string> $env
     * @return array{code: int, output: string}
     */
    public static function run(array $args, ?string $cwd, array $env, int $timeout,
        int $limit = 65536, string $startFailed = 'Das Programm ließ sich nicht starten.', ?string $stdin = null): array
    {
        $descriptors = [0 => $stdin === null ? ['file', '/dev/null', 'r'] : ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($args, $descriptors, $pipes, $cwd, $env);

        if (!is_resource($process)) {
            return ['code' => -1, 'output' => $startFailed];
        }

        // Der Auftrag geht vollständig hinein und die Leitung zu, bevor gelesen
        // wird: die Helfer lesen ihn am Anfang ganz, und erst das Schließen
        // sagt ihnen, dass er zu Ende ist.
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
            fclose($pipes[0]);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $deadline = microtime(true) + $timeout;
        $killed = false;

        while (true) {
            $read = array_filter([$pipes[1], $pipes[2]], static fn ($p) => is_resource($p) && !feof($p));

            if ($read !== []) {
                $write = $except = null;

                if (stream_select($read, $write, $except, 1) > 0) {
                    foreach ($read as $pipe) {
                        $chunk = fread($pipe, 65536);

                        if (is_string($chunk) && strlen($output) < $limit * 2) {
                            $output .= $chunk;
                        }
                    }
                }
            }

            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            if (microtime(true) > $deadline) {
                $killed = true;
                proc_terminate($process, 9);
                break;
            }
        }

        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            if (is_resource($pipe)) {
                $rest = stream_get_contents($pipe);

                if (is_string($rest)) {
                    $output .= $rest;
                }

                fclose($pipe);
            }
        }

        // Bis PHP 8.2 kennt proc_close() den Rückgabewert nicht mehr, wenn proc_get_status() ihn schon geholt hat
        $code = proc_close($process);
        $code = $code === -1 ? $status['exitcode'] : $code;

        if ($killed) {
            return ['code' => 124,
                'output' => rtrim($output) . "\nAbgebrochen: länger als " . $timeout . " Sekunden."];
        }

        return ['code' => $code, 'output' => $output];
    }

    /**
     * Einen root-Helfer über sudo aufrufen, den Auftrag als JSON auf stdin.
     *
     * Für die Helfer, die ihren Auftrag so bekommen (Mail, PHP-Pool,
     * Isolation). Vorher stand dieselbe Strecke viermal im Code — ohne
     * Frist, und einmal mit einer stderr-Leitung, die niemand las.
     *
     * @param array<string, mixed> $auftrag
     * @return array{code: int, output: string}
     */
    public static function helper(string $helfer, array $auftrag, int $timeout, string $startFailed): array
    {
        $ergebnis = self::run(['sudo', '-n', $helfer], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], $timeout,
            262144, $startFailed, json_encode($auftrag, JSON_THROW_ON_ERROR));

        return ['code' => $ergebnis['code'], 'output' => trim($ergebnis['output'])];
    }
}
