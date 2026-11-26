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
     * @param list<string> $args Programm und Argumente, nie eine Zeichenkette
     * @param array<string, string> $env
     * @return array{code: int, output: string}
     */
    public static function run(array $args, ?string $cwd, array $env, int $timeout,
        int $limit = 65536, string $startFailed = 'Das Programm ließ sich nicht starten.'): array
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($args, $descriptors, $pipes, $cwd, $env);

        if (!is_resource($process)) {
            return ['code' => -1, 'output' => $startFailed];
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

            if (!proc_get_status($process)['running']) {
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

        $code = proc_close($process);

        if ($killed) {
            return ['code' => 124,
                'output' => rtrim($output) . "\nAbgebrochen: länger als " . $timeout . " Sekunden."];
        }

        return ['code' => $code, 'output' => $output];
    }
}
