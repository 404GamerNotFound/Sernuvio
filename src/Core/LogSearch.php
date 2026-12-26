<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Suche in den Protokollen mehrerer Webseiten zugleich, neueste Zeilen zuerst.
 *
 * Gelesen wird nur das Ende jeder Datei und nur bis zu einer Zeitgrenze: Bei vielen
 * Webseiten soll eine Suche den Server nicht minutenlang beschäftigen. Was dabei
 * ausfällt, steht in der Antwort. Webseiten auf Hosting-Knoten fehlen, ihre
 * Protokolle liegen dort.
 */
final class LogSearch
{
    private const TAIL = 1048576;
    private const PER_FILE = 20;
    private const TOTAL = 200;
    private const SECONDS = 6;

    /**
     * @param list<array<string, mixed>> $websites
     * @param list<string> $keys
     * @return array{hits: list<array<string, mixed>>, searched: int, skipped: list<string>, truncated: bool}
     */
    public static function run(array $websites, array $keys, string $term): array
    {
        $manager = new LogManager();
        $ende = microtime(true) + self::SECONDS;
        $treffer = [];
        $ausgelassen = [];
        $gekuerzt = false;
        $gelesen = 0;
        foreach ($websites as $website) {
            if ((int) ($website['hosting_server_id'] ?? 0) > 0 || microtime(true) > $ende || count($treffer) >= self::TOTAL) {
                $ausgelassen[] = (string) $website['domain'];
                continue;
            }
            $gelesen++;
            foreach ($keys as $key) {
                $pfad = $manager->path($website, $key);
                if ($pfad === null || !is_file($pfad) || !is_readable($pfad)) {
                    continue;
                }
                [$zeilen, $mehr] = self::grep($pfad, $term, self::PER_FILE);
                $gekuerzt = $gekuerzt || $mehr;
                foreach ($zeilen as $zeile) {
                    $treffer[] = ['website_id' => (int) $website['id'], 'domain' => (string) $website['domain'], 'log' => $key, 'line' => $zeile];
                }
            }
        }

        return ['hits' => array_slice($treffer, 0, self::TOTAL), 'searched' => $gelesen, 'skipped' => $ausgelassen,
            'truncated' => $gekuerzt || count($treffer) > self::TOTAL];
    }

    /** @return array{0: list<string>, 1: bool} neueste zuerst, und ob es mehr gab */
    public static function grep(string $path, string $term, int $limit): array
    {
        $groesse = (int) filesize($path);
        $start = max(0, $groesse - self::TAIL);
        $handle = LogManager::open($path);
        if ($handle === null) {
            return [[], false];
        }
        fseek($handle, $start);
        $text = (string) stream_get_contents($handle, self::TAIL);
        fclose($handle);
        $zeilen = explode("\n", $text);
        if ($start > 0) {
            array_shift($zeilen); // angeschnitten
        }
        $aus = [];
        foreach (array_reverse($zeilen) as $zeile) {
            if ($zeile === '' || mb_stripos(mb_scrub($zeile, 'UTF-8'), $term) === false) {
                continue;
            }
            if (count($aus) === $limit) {
                return [$aus, true];
            }
            // Protokollzeilen enthalten, was Fremde angefragt haben
            $aus[] = mb_strimwidth((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', mb_scrub($zeile, 'UTF-8')), 0, 1000, '…');
        }

        return [$aus, false];
    }
}
