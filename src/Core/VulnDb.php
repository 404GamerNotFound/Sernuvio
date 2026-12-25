<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Bekannte Schwachstellen in WordPress, Plugins und Themes, aus dem
 * Wordfence-Intelligence-Feed (v3, kostenloser API-Schlüssel, auch für
 * gewerbliche Nutzung).
 *
 * Der Feed ist groß (zig Megabyte) und kommt einmal am Tag, im Hintergrund
 * (bin/vulndb.php). Aufbewahrt wird nur, was zu installierten Plugins,
 * Themes und WordPress selbst passt — die Seiten lesen eine kleine Datei,
 * nicht den Feed. Der Abgleich der Versionen läuft bei jedem Aufruf, damit
 * eine Aktualisierung den Fund sofort beendet.
 */
final class VulnDb
{
    public const SETTING_KEY = 'vulndb_api_key';
    public const FEED_URL = 'https://www.wordfence.com/api/intelligence/v3/vulnerabilities/scanner';
    private const MAX_BYTES = 600 * 1024 * 1024;
    private const STALE_AFTER = 20 * 3600;

    /** @var array<string, mixed>|null */
    private static ?array $index = null;

    public static function apiKey(): string
    {
        return trim(SecuritySettings::get(self::SETTING_KEY));
    }

    public static function configured(): bool
    {
        return self::apiKey() !== '';
    }

    /** Wordfence vergibt Schlüssel als lange Zeichenkette ohne Leerzeichen. */
    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9._~+\/=-]{20,200}$/D', $key) === 1;
    }

    public static function dir(): string
    {
        $pfad = App::root() . '/storage/vulndb';
        if (!is_dir($pfad)) {
            @mkdir($pfad, 0700, true);
        }

        return $pfad;
    }

    /** @return array{fetched: int, records: int, entries: int, error: string, running: bool} */
    public static function status(): array
    {
        $meta = json_decode((string) @file_get_contents(self::dir() . '/meta.json'), true);
        $meta = is_array($meta) ? $meta : [];
        $lauf = @filemtime(self::dir() . '/running');

        return ['fetched' => (int) ($meta['fetched'] ?? 0), 'records' => (int) ($meta['records'] ?? 0),
            'entries' => (int) ($meta['entries'] ?? 0), 'error' => (string) ($meta['error'] ?? ''),
            'running' => $lauf !== false && $lauf > time() - 1800];
    }

    /** Neu holen? Nach einem Fehlschlag erst nach drei Stunden wieder versuchen. */
    public static function stale(): bool
    {
        $meta = json_decode((string) @file_get_contents(self::dir() . '/meta.json'), true);
        $versucht = is_array($meta) ? (int) ($meta['tried'] ?? 0) : 0;

        return self::status()['fetched'] < time() - self::STALE_AFTER && $versucht < time() - 3 * 3600;
    }

    /** Den Abruf im Hintergrund starten; er dauert je nach Leitung eine Weile. */
    public static function startRefresh(): void
    {
        if (!function_exists('popen') || self::status()['running']) {
            return;
        }
        $handle = @popen(escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/vulndb.php')
            . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /**
     * Feed holen, auf die installierten Namen eindampfen, ablegen.
     *
     * @return array{records: int, entries: int}
     */
    public static function refresh(): array
    {
        $key = self::apiKey();
        if ($key === '') {
            throw new RuntimeException(t('vulndb.not_configured'));
        }
        touch(self::dir() . '/running');
        $datei = self::dir() . '/feed-' . bin2hex(random_bytes(4)) . '.json';
        try {
            self::download($key, $datei);
            $ergebnis = self::buildIndex($datei, self::wanted());
            self::writeJson('index.json', $ergebnis['index']);
            self::writeJson('meta.json', ['fetched' => time(), 'records' => $ergebnis['records'],
                'entries' => $ergebnis['entries'], 'error' => '']);
            self::$index = null;

            return ['records' => $ergebnis['records'], 'entries' => $ergebnis['entries']];
        } catch (RuntimeException $fehler) {
            $alt = self::status();
            self::writeJson('meta.json', ['fetched' => $alt['fetched'], 'records' => $alt['records'],
                'entries' => $alt['entries'], 'error' => mb_substr($fehler->getMessage(), 0, 300), 'tried' => time()]);
            throw $fehler;
        } finally {
            @unlink($datei);
            @unlink(self::dir() . '/running');
        }
    }

    private static function download(string $key, string $datei): void
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP-Erweiterung curl fehlt.');
        }
        $ziel = fopen($datei, 'wb');
        $curl = curl_init(self::FEED_URL);
        if ($ziel === false || $curl === false) {
            throw new RuntimeException('Download nicht möglich.');
        }
        @chmod($datei, 0600);
        $geschrieben = 0;
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json'],
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 900,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Sernuvio',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $teil) use ($ziel, &$geschrieben): int {
                $geschrieben += strlen($teil);

                return $geschrieben > self::MAX_BYTES ? 0 : (int) fwrite($ziel, $teil);
            },
        ]);
        $ok = curl_exec($curl) === true;
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $fehler = curl_error($curl);
        curl_close($curl);
        fclose($ziel);
        if ($code === 401 || $code === 403) {
            throw new RuntimeException(t('vulndb.key_rejected'));
        }
        if (!$ok || $code !== 200) {
            throw new RuntimeException(t('vulndb.download_failed', ['detail' => $code > 0 ? 'HTTP ' . $code : $fehler]));
        }
    }

    /**
     * Welche Plugins und Themes es auf den Webseiten gibt, als "typ:slug".
     * Webseiten auf Knoten zählen über ihren Spiegel mit.
     *
     * @return array<string, true>
     */
    public static function wanted(): array
    {
        $namen = ['core:wordpress' => true];
        foreach ((new WebsiteRepository())->all() as $website) {
            $scan = (array) (WordPress::info($website)['scan'] ?? []);
            foreach (['plugin' => 'plugins', 'theme' => 'themes'] as $typ => $feld) {
                foreach ((array) ($scan[$feld] ?? []) as $eintrag) {
                    if (is_array($eintrag) && is_string($eintrag['name'] ?? null)) {
                        $namen[$typ . ':' . strtolower($eintrag['name'])] = true;
                    }
                }
            }
        }

        return $namen;
    }

    /**
     * Den Feed Satz für Satz lesen, ohne ihn ganz in den Speicher zu laden,
     * und nur behalten, was in $wanted steht.
     *
     * @param array<string, true> $wanted
     * @return array{index: array<string, list<array<string, mixed>>>, records: int, entries: int}
     */
    public static function buildIndex(string $datei, array $wanted): array
    {
        $index = [];
        $saetze = 0;
        $eintraege = 0;
        self::records($datei, static function (array $satz) use ($wanted, &$index, &$saetze, &$eintraege): void {
            $saetze++;
            $titel = mb_substr(strip_tags((string) ($satz['title'] ?? '')), 0, 200);
            $cvss = is_array($satz['cvss'] ?? null) ? $satz['cvss'] : [];
            $punkte = is_numeric($cvss['score'] ?? null) ? round((float) $cvss['score'], 1) : null;
            foreach ((array) ($satz['software'] ?? []) as $software) {
                if (!is_array($software)) {
                    continue;
                }
                $typ = (string) ($software['type'] ?? '');
                $slug = $typ === 'core' ? 'wordpress' : strtolower((string) ($software['slug'] ?? ''));
                if (!isset($wanted[$typ . ':' . $slug])) {
                    continue;
                }
                $bereiche = [];
                foreach ((array) ($software['affected_versions'] ?? []) as $bereich) {
                    if (is_array($bereich)) {
                        $bereiche[] = [(string) ($bereich['from_version'] ?? '*'), ($bereich['from_inclusive'] ?? true) === true,
                            (string) ($bereich['to_version'] ?? '*'), ($bereich['to_inclusive'] ?? true) === true];
                    }
                }
                if ($bereiche === []) {
                    continue;
                }
                $behoben = array_values(array_filter((array) ($software['patched_versions'] ?? []), 'is_string'));
                $index[$typ . ':' . $slug][] = ['id' => mb_substr((string) ($satz['id'] ?? ''), 0, 60), 'title' => $titel,
                    'score' => $punkte, 'ranges' => $bereiche, 'patched' => $behoben[0] ?? ''];
                $eintraege++;
            }
        });
        if ($saetze === 0) {
            throw new RuntimeException(t('vulndb.download_failed', ['detail' => 'leer']));
        }

        return ['index' => $index, 'records' => $saetze, 'entries' => $eintraege];
    }

    /**
     * Ruft $each für jeden Datensatz des Feeds auf. Der Feed ist ein Objekt
     * (ID → Satz) oder eine Liste; gelesen wird in Stücken, mit Blick auf
     * Zeichenketten, damit eine Klammer im Text nichts durcheinanderbringt.
     *
     * @param callable(array<string, mixed>): void $each
     */
    public static function records(string $datei, callable $each): void
    {
        $griff = fopen($datei, 'rb');
        if ($griff === false) {
            throw new RuntimeException('Feed nicht lesbar.');
        }
        $tiefe = 0;
        $satzTiefe = null;
        $inText = false;
        $ueberspringen = 0;
        $puffer = '';
        $sammeln = false;

        while (!feof($griff)) {
            $stueck = (string) fread($griff, 1048576);
            $laenge = strlen($stueck);
            $i = $ueberspringen;
            $ueberspringen = 0;
            $anfang = $sammeln ? 0 : null;
            if ($satzTiefe === null) {
                $erstes = ltrim($stueck);
                if ($erstes === '') {
                    continue;
                }
                $satzTiefe = $erstes[0] === '[' ? 1 : 2;
            }
            while ($i < $laenge) {
                if ($inText) {
                    $j = $i + strcspn($stueck, "\"\\", $i);
                    if ($j >= $laenge) {
                        break;
                    }
                    if ($stueck[$j] === '\\') {
                        $i = $j + 2;
                        if ($i > $laenge) {
                            $ueberspringen = $i - $laenge;
                        }
                        continue;
                    }
                    $inText = false;
                    $i = $j + 1;
                    continue;
                }
                $j = $i + strcspn($stueck, "{}\"", $i);
                if ($j >= $laenge) {
                    break;
                }
                $zeichen = $stueck[$j];
                if ($zeichen === '"') {
                    $inText = true;
                } elseif ($zeichen === '{') {
                    $tiefe++;
                    if ($tiefe === $satzTiefe) {
                        $sammeln = true;
                        $anfang = $j;
                        $puffer = '';
                    }
                } else {
                    if ($tiefe === $satzTiefe && $sammeln) {
                        $satz = json_decode($puffer . substr($stueck, (int) $anfang, $j - (int) $anfang + 1), true);
                        if (is_array($satz)) {
                            $each($satz);
                        }
                        $sammeln = false;
                        $anfang = null;
                        $puffer = '';
                    }
                    $tiefe--;
                }
                $i = $j + 1;
            }
            if ($sammeln) {
                $puffer .= substr($stueck, (int) $anfang);
            }
        }
        fclose($griff);
    }

    /**
     * Liegt die Version in einem der Bereiche? "*" heißt: keine Grenze.
     *
     * @param list<array{0: string, 1: bool, 2: string, 3: bool}> $bereiche
     */
    public static function affected(string $version, array $bereiche): bool
    {
        if (preg_match('/^[0-9]/', $version) !== 1) {
            return false;
        }
        foreach ($bereiche as [$von, $vonMit, $bis, $bisMit]) {
            $unten = $von === '*' || $von === '' || version_compare($version, $von, $vonMit ? '>=' : '>');
            $oben = $bis === '*' || $bis === '' || version_compare($version, $bis, $bisMit ? '<=' : '<');
            if ($unten && $oben) {
                return true;
            }
        }

        return false;
    }

    /**
     * Die Funde einer Installation (WordPress::info), schwerste zuerst.
     *
     * @param array<string, mixed> $info
     * @param array<string, list<array<string, mixed>>>|null $index nur für Tests
     * @return list<array{type: string, slug: string, name: string, version: string, title: string, score: ?float, patched: string, id: string}>
     */
    public static function findings(array $info, ?array $index = null): array
    {
        if (!($info['installed'] ?? false)) {
            return [];
        }
        $index ??= self::index();
        if ($index === []) {
            return [];
        }
        $scan = (array) ($info['scan'] ?? []);
        $teile = [['core', 'wordpress', 'WordPress', (string) ($info['version'] ?? '')]];
        foreach (['plugin' => 'plugins', 'theme' => 'themes'] as $typ => $feld) {
            foreach ((array) ($scan[$feld] ?? []) as $eintrag) {
                if (is_array($eintrag) && is_string($eintrag['name'] ?? null)) {
                    $teile[] = [$typ, strtolower($eintrag['name']), (string) ($eintrag['title'] ?? $eintrag['name']),
                        (string) ($eintrag['version'] ?? '')];
                }
            }
        }

        $funde = [];
        foreach ($teile as [$typ, $slug, $name, $version]) {
            foreach ((array) ($index[$typ . ':' . $slug] ?? []) as $eintrag) {
                if (is_array($eintrag) && self::affected($version, (array) ($eintrag['ranges'] ?? []))) {
                    $funde[] = ['type' => $typ, 'slug' => $slug, 'name' => $name, 'version' => $version,
                        'title' => (string) ($eintrag['title'] ?? ''), 'score' => isset($eintrag['score']) ? (float) $eintrag['score'] : null,
                        'patched' => (string) ($eintrag['patched'] ?? ''), 'id' => (string) ($eintrag['id'] ?? '')];
                }
            }
        }
        usort($funde, static fn (array $a, array $b): int => ($b['score'] ?? 0) <=> ($a['score'] ?? 0));

        return $funde;
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function index(): array
    {
        if (self::$index === null) {
            $daten = json_decode((string) @file_get_contents(self::dir() . '/index.json'), true);
            self::$index = is_array($daten) ? $daten : [];
        }

        return self::$index;
    }

    private static function writeJson(string $name, array $daten): void
    {
        $ziel = self::dir() . '/' . $name;
        file_put_contents($ziel . '.tmp', json_encode($daten, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        @chmod($ziel . '.tmp', 0600);
        rename($ziel . '.tmp', $ziel);
    }
}
