<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;

/**
 * Auswertung eines Zugriffsprotokolls im Format "combined" (nginx und Apache
 * mit Standardeinstellung). Gezählt werden Anfragen je Tag, Statuscodes,
 * Pfade, Adressen, die übertragene Menge und welche Pfade Fehler (ab 400) auslösen.
 *
 * Gelesen wird nur das Ende der Datei, höchstens MAX_BYTES. Ein großes Protokoll
 * wird so nie komplett in den Speicher geladen, und die Auswertung bleibt schnell.
 */
final class AccessStats
{
    public const MAX_BYTES = 5242880;

    private const PATTERN = '/^(\S+) \S+ \S+ \[([^\]]+)\] "(\S+) (\S+)[^"]*" (\d{3}) (\S+)/';
    private const TOP = 10;
    private const TOP_ERRORS = 25;
    private const DAYS = 14;

    /**
     * @return array{requests: int, skipped: int, bytes: int, truncated: bool,
     *     days: array<string, int>, classes: array<string, int>, codes: array<string, int>,
     *     paths: array<string, int>, ips: array<string, int>,
     *     errors: list<array{code: int, path: string, count: int}>}
     */
    public static function fromFile(string $path, int $maxBytes = self::MAX_BYTES): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return self::fromLines([]);
        }

        $groesse = (int) filesize($path);
        $handle = LogManager::open($path);
        if ($handle === null) {
            return self::fromLines([]);
        }

        $abgeschnitten = $groesse > $maxBytes;
        if ($abgeschnitten) {
            fseek($handle, $groesse - $maxBytes);
            fgets($handle); // angefangene Zeile am Anfang verwerfen
        }

        $zeilen = (static function () use ($handle): \Generator {
            while (($zeile = fgets($handle)) !== false) {
                yield $zeile;
            }
        })();

        $ergebnis = self::fromLines($zeilen);
        fclose($handle);
        $ergebnis['truncated'] = $abgeschnitten;

        return $ergebnis;
    }

    /**
     * Die reine Auswertung, ohne Dateizugriff. Liefert dieselbe Form wie fromFile().
     * @param iterable<string> $zeilen
     */
    public static function fromLines(iterable $zeilen): array
    {
        $r = [
            'requests' => 0, 'skipped' => 0, 'bytes' => 0, 'truncated' => false,
            'days' => [], 'classes' => ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0],
            'codes' => [], 'paths' => [], 'ips' => [], 'errors' => [],
        ];
        $fehler = [];

        foreach ($zeilen as $zeile) {
            if (preg_match(self::PATTERN, trim($zeile), $m) !== 1) {
                if (trim($zeile) !== '') {
                    $r['skipped']++;
                }
                continue;
            }

            $zeit = DateTimeImmutable::createFromFormat('d/M/Y:H:i:s O', $m[2]);
            if ($zeit === false) {
                $r['skipped']++;
                continue;
            }

            $r['requests']++;
            $tag = $zeit->format('Y-m-d');
            $r['days'][$tag] = ($r['days'][$tag] ?? 0) + 1;

            $code = (int) $m[5];
            $klasse = intdiv($code, 100) . 'xx';
            if (isset($r['classes'][$klasse])) {
                $r['classes'][$klasse]++;
            }
            $r['codes'][(string) $code] = ($r['codes'][(string) $code] ?? 0) + 1;

            $pfad = substr((string) strtok($m[4], '?'), 0, 200);
            $r['paths'][$pfad] = ($r['paths'][$pfad] ?? 0) + 1;

            // Welcher Pfad löst welchen Fehler aus: Schlüssel "Code Pfad"
            if ($code >= 400) {
                $schluessel = $code . ' ' . $pfad;
                $fehler[$schluessel] = ($fehler[$schluessel] ?? 0) + 1;
            }

            $ip = $m[1];
            $r['ips'][$ip] = ($r['ips'][$ip] ?? 0) + 1;

            if (ctype_digit($m[6])) {
                $r['bytes'] += (int) $m[6];
            }
        }

        ksort($r['days']);
        $r['days'] = array_slice($r['days'], -self::DAYS, null, true);
        ksort($r['codes']);
        foreach (['codes', 'paths', 'ips'] as $feld) {
            arsort($r[$feld]);
            $r[$feld] = array_slice($r[$feld], 0, self::TOP, true);
        }
        arsort($fehler);
        foreach (array_slice($fehler, 0, self::TOP_ERRORS, true) as $schluessel => $anzahl) {
            [$code, $pfad] = explode(' ', (string) $schluessel, 2);
            $r['errors'][] = ['code' => (int) $code, 'path' => $pfad, 'count' => $anzahl];
        }

        return $r;
    }
}
