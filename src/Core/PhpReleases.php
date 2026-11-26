<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Was php.net über die PHP-Zweige sagt.
 *
 * Gebraucht wird das für eine einzige Frage: bekommt diese Version noch
 * Fehlerbehebungen? Die Antwort steht neben jeder Version in der Oberfläche.
 *
 * Sie ist ausdrücklich **keine Schranke**. Wer eine Altanwendung betreibt,
 * braucht auch einen Zweig, den niemand mehr pflegt; ein Hosting-Panel hat
 * dazu keine Meinung zu haben. Es soll sagen, worauf man sich einlässt.
 *
 * Hergeleitet wird die Phase aus dem Erscheinungsdatum des Zweigs und dem
 * veröffentlichten Ablauf von PHP: zwei Jahre aktive Pflege, danach zwei
 * Jahre nur noch Sicherheitsfixes, jeweils bis zum Jahresende. Nachgerechnet
 * an 8.2 (erschienen 12/2022, aktiv bis Ende 2024, Sicherheit bis Ende 2026),
 * 8.4 (11/2024, 2026, 2028) und 8.6 (11/2026, 2028, 2030).
 *
 * Das Feld "tags" aus der Liste taugt dafür nicht: es beschreibt die letzte
 * Veröffentlichung, nicht den Zweig. 8.4 trägt dort "security", obwohl der
 * Zweig in aktiver Pflege ist — das ist nur eine Sicherheitsveröffentlichung
 * innerhalb eines gepflegten Zweigs.
 */
final class PhpReleases
{
    public const ACTIVE = 'active';
    public const SECURITY = 'security';
    public const EOL = 'eol';
    public const UNKNOWN = 'unknown';

    private const ACTIVE_YEARS = 2;
    private const SECURITY_YEARS = 4;

    public static function isEnabled(): bool
    {
        return self::url('8') !== '';
    }

    /**
     * Die Zweige eines Hauptzweigs, wie sie zuletzt abgerufen wurden.
     *
     * Hier wird nichts nachgeladen. Ein Seitenaufruf soll nicht auf eine
     * fremde Webseite warten; aufgefrischt wird vom Planer und vom Knopf
     * "Aktualisieren".
     *
     * @return array<string, array{first: string, latest: string, phase: string, until: string}>
     */
    public static function branches(string $major = '8'): array
    {
        $daten = self::readCache($major);

        return is_array($daten['branches'] ?? null) ? self::withPhase($daten['branches']) : [];
    }

    /** Die Phase eines einzelnen Zweigs, etwa "8.3". */
    public static function phase(string $branch): string
    {
        $major = explode('.', $branch)[0];

        return (string) (self::branches($major)[$branch]['phase'] ?? self::UNKNOWN);
    }

    /** Ist der Stand alt genug, dass er aufgefrischt gehört? */
    public static function isStale(string $major = '8'): bool
    {
        $minuten = max(60, (int) App::config('php.releases_minutes', 1440));
        $daten = self::readCache($major);

        return (int) ($daten['fetched_at'] ?? 0) + $minuten * 60 < time();
    }

    /**
     * Die Liste bei php.net holen und ablegen.
     *
     * Liefert true, wenn etwas Brauchbares ankam. Scheitert der Abruf, bleibt
     * der alte Stand liegen: eine veraltete Angabe ist besser als keine, und
     * ohne Internetzugang soll die Seite trotzdem etwas zeigen.
     */
    public static function refresh(string $major = '8'): bool
    {
        $url = self::url($major);
        if ($url === '') {
            return false;
        }

        $roh = self::request($url);
        $liste = is_string($roh) ? json_decode($roh, true) : null;
        if (!is_array($liste) || $liste === []) {
            return false;
        }

        // Je Zweig das früheste Datum: das ist sein Erscheinen, und daran
        // hängt die ganze Rechnung. Die Liste kommt nicht sortiert.
        $zweige = [];
        foreach ($liste as $version => $eintrag) {
            if (!is_string($version) || !is_array($eintrag)
                || preg_match('/^(\d+\.\d+)\.\d+$/D', $version, $teile) !== 1) {
                continue;
            }

            // Ausdrücklich in UTC lesen: php.net schreibt "19 Nov 2026" ohne
            // Zeitzone, und gelesen in der Zeitzone des Servers landet das
            // Datum nach der Ausgabe in UTC einen Tag früher.
            $zeit = strtotime((string) ($eintrag['date'] ?? '') . ' UTC');
            if ($zeit === false) {
                continue;
            }

            $zweig = $teile[1];
            $bisher = $zweige[$zweig] ?? null;

            if ($bisher === null || $zeit < $bisher['first_ts']) {
                $zweige[$zweig]['first_ts'] = $zeit;
            }
            if ($bisher === null || $zeit >= ($bisher['latest_ts'] ?? 0)) {
                $zweige[$zweig]['latest_ts'] = $zeit;
                $zweige[$zweig]['latest'] = $version;
            }
        }

        if ($zweige === []) {
            return false;
        }

        $fertig = [];
        foreach ($zweige as $zweig => $werte) {
            $fertig[$zweig] = [
                'first' => gmdate('Y-m-d', (int) $werte['first_ts']),
                'latest' => (string) $werte['latest'],
            ];
        }
        uksort($fertig, 'version_compare');

        self::writeCache($major, $fertig);

        return true;
    }

    // --- Innereien ---------------------------------------------------------

    /**
     * @param array<string, mixed> $branches
     * @return array<string, array{first: string, latest: string, phase: string, until: string}>
     */
    private static function withPhase(array $branches): array
    {
        $heute = time();
        $fertig = [];

        foreach ($branches as $zweig => $werte) {
            if (!is_string($zweig) || !is_array($werte)) {
                continue;
            }

            $jahr = (int) substr((string) ($werte['first'] ?? ''), 0, 4);
            if ($jahr < 1995) {
                continue;
            }

            $aktivBis = (int) strtotime(($jahr + self::ACTIVE_YEARS) . '-12-31 23:59:59 UTC');
            $endeBis = (int) strtotime(($jahr + self::SECURITY_YEARS) . '-12-31 23:59:59 UTC');

            if ($heute <= $aktivBis) {
                $phase = self::ACTIVE;
                $bis = $aktivBis;
            } elseif ($heute <= $endeBis) {
                $phase = self::SECURITY;
                $bis = $endeBis;
            } else {
                $phase = self::EOL;
                $bis = $endeBis;
            }

            $fertig[$zweig] = [
                'first' => (string) ($werte['first'] ?? ''),
                'latest' => (string) ($werte['latest'] ?? ''),
                'phase' => $phase,
                'until' => gmdate('Y-m-d', $bis),
            ];
        }

        return $fertig;
    }

    private static function url(string $major): string
    {
        $vorlage = trim((string) App::config('php.releases_url', ''));
        if ($vorlage === '' || preg_match('/^\d+$/D', $major) !== 1) {
            return '';
        }

        return str_replace('{major}', $major, $vorlage);
    }

    private static function path(string $major): string
    {
        return App::root() . '/storage/php-releases-' . $major . '.json';
    }

    /** @return array<string, mixed> */
    private static function readCache(string $major): array
    {
        if (preg_match('/^\d+$/D', $major) !== 1) {
            return [];
        }

        $roh = @file_get_contents(self::path($major));
        $daten = is_string($roh) ? json_decode($roh, true) : null;

        return is_array($daten) ? $daten : [];
    }

    /** @param array<string, array{first: string, latest: string}> $branches */
    private static function writeCache(string $major, array $branches): void
    {
        $inhalt = json_encode(
            ['fetched_at' => time(), 'branches' => $branches],
            JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );

        @file_put_contents(self::path($major), (string) $inhalt, LOCK_EX);
    }

    /**
     * Abruf mit Deckel: eine fremde Webseite darf weder lange aufhalten noch
     * beliebig viel schicken.
     */
    private static function request(string $url): ?string
    {
        if (!function_exists('curl_init')) {
            return null;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return null;
        }

        $grenze = 4 * 1024 * 1024;
        $inhalt = '';

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => max(5, (int) App::config('php.releases_timeout', 15)),
            CURLOPT_USERAGENT => 'Sernuvio',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$inhalt, $grenze): int {
                $inhalt .= $data;

                return strlen($inhalt) > $grenze ? 0 : strlen($data);
            },
        ]);

        $ok = curl_exec($curl) === true && curl_getinfo($curl, CURLINFO_RESPONSE_CODE) === 200;
        curl_close($curl);

        return $ok && $inhalt !== '' ? $inhalt : null;
    }
}
