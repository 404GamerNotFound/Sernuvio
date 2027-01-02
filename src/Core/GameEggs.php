<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use ZipArchive;

/**
 * Eggs (Spielvorlagen) von Pterodactyl: ansehen, importieren, löschen.
 *
 * Lesen geht über die Schnittstelle von Pterodactyl. Importieren und Löschen
 * bietet sie nicht an; das macht der Helfer sernuvio-update mit den Klassen
 * von Pterodactyl selbst (deploy/pterodactyl-eggs.php). Es geht deshalb nur,
 * wenn Pterodactyl von Sernuvio auf diesem Server eingerichtet wurde.
 */
final class GameEggs
{
    /** So groß darf ein Egg auch in Pterodactyl selbst höchstens sein */
    public const MAX_EGG = 1000 * 1024;
    /** PHP nimmt je Formular höchstens 1000 Felder an */
    public const MAX_EGGS = 900;
    private const MAX_TOTAL = 48 * 1048576;
    private const MAX_ENTRIES = 20000;
    private const CACHE_SECONDS = 600;
    private const FORMATS = ['PTDL_v1', 'PTDL_v2'];

    // --- Bestand ------------------------------------------------------------

    /**
     * Alle Nester mit ihren Eggs, ohne Skripte. Pterodactyl schickt die immer mit, bei ein paar hundert
     * Eggs mehrere Megabyte; deshalb wird die schlanke Liste zwischengespeichert.
     *
     * @return list<array{id: int, name: string, description: string, eggs: list<array{id: int, name: string, author: string, description: string, images: int, servers: int}>}>
     */
    public static function nests(bool $fresh = false): array
    {
        $manager = new GameServerManager();
        $datei = self::dir() . '/liste.json';
        $gemerkt = json_decode((string) @file_get_contents($datei), true);
        $von = hash('sha256', $manager->settings()['base_url']);
        $job = self::job();
        // Nach einem Import gilt der alte Stand nicht mehr
        $marke = $job === null ? '' : $job['id'] . $job['status'];
        if (!$fresh && is_array($gemerkt) && ($gemerkt['panel'] ?? '') === $von && ($gemerkt['job'] ?? '') === $marke
            && time() - (int) ($gemerkt['time'] ?? 0) < self::CACHE_SECONDS) {
            return $gemerkt['nests'];
        }
        $nests = self::slim($manager->client()->items('/api/application/nests', ['include' => 'eggs,servers'], self::MAX_TOTAL));
        try {
            self::write($datei, ['panel' => $von, 'job' => $marke, 'time' => time(), 'nests' => $nests]);
        } catch (RuntimeException) {
            // Dann wird beim nächsten Mal eben wieder gefragt
        }

        return $nests;
    }

    /** @param list<array<string, mixed>> $nests Antwort von Pterodactyl @return list<array<string, mixed>> */
    public static function slim(array $nests): array
    {
        $aus = [];
        foreach ($nests as $n) {
            $server = array_count_values(array_map(static fn (array $s): int => (int) ($s['attributes']['egg'] ?? 0), $n['relationships']['servers']['data'] ?? []));
            $eggs = array_map(static function (array $e) use ($server): array {
                $e = $e['attributes'] ?? [];

                return ['id' => (int) ($e['id'] ?? 0), 'name' => (string) ($e['name'] ?? ''), 'author' => (string) ($e['author'] ?? ''),
                    'description' => mb_substr(trim((string) ($e['description'] ?? '')), 0, 300), 'images' => count((array) ($e['docker_images'] ?? [])),
                    'servers' => $server[(int) ($e['id'] ?? 0)] ?? 0];
            }, $n['relationships']['eggs']['data'] ?? []);
            usort($eggs, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
            $aus[] = ['id' => (int) ($n['id'] ?? 0), 'name' => (string) ($n['name'] ?? ''), 'description' => (string) ($n['description'] ?? ''), 'eggs' => $eggs];
        }

        return $aus;
    }

    /** @return array<string, mixed> ein Egg mit allem, was darin steht */
    public static function egg(int $nest, int $egg): array
    {
        $a = (new GameServerManager())->client()->get('/api/application/nests/' . $nest . '/eggs/' . $egg, ['include' => 'variables'])['attributes'] ?? [];
        if ((int) ($a['id'] ?? 0) !== $egg) {
            throw new RuntimeException(t('games.error_unexpected'));
        }

        return ['id' => $egg, 'nest' => $nest, 'name' => (string) ($a['name'] ?? ''), 'author' => (string) ($a['author'] ?? ''),
            'description' => (string) ($a['description'] ?? ''), 'startup' => (string) ($a['startup'] ?? ''),
            'images' => array_map(strval(...), (array) ($a['docker_images'] ?? [])),
            'script' => (string) ($a['script']['install'] ?? ''), 'container' => (string) ($a['script']['container'] ?? ''),
            'variables' => array_map(static function (array $v): array {
                $v = $v['attributes'] ?? [];

                return ['name' => (string) ($v['name'] ?? ''), 'env' => (string) ($v['env_variable'] ?? ''), 'default' => (string) ($v['default_value'] ?? ''),
                    'description' => (string) ($v['description'] ?? ''), 'editable' => (bool) ($v['user_editable'] ?? false)];
            }, $a['relationships']['variables']['data'] ?? [])];
    }

    // --- Einlesen -----------------------------------------------------------

    /**
     * Ein Egg prüfen, nach denselben Regeln wie Pterodactyl.
     *
     * @return ?array{name: string, author: string, images: int, variables: int, time: int, reason: string, json: string} null: gar kein Egg
     */
    public static function read(string $json): ?array
    {
        $json = str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json;
        $d = json_decode($json, true);
        $format = is_array($d) ? ($d['meta']['version'] ?? null) : null;
        if (!is_string($format) || $format === '') {
            return null;
        }
        $name = is_string($d['name'] ?? null) ? trim($d['name']) : '';
        $bilder = $d['docker_images'] ?? $d['images'] ?? $d['image'] ?? null;
        $variablen = $d['variables'] ?? null;
        $grund = match (true) {
            !in_array($format, self::FORMATS, true) => str_starts_with($format, 'PLCN') ? 'pelican' : 'format',
            strlen($json) > self::MAX_EGG => 'size',
            $name === '' || mb_strlen($name) > 191 => 'name',
            !is_string($d['author'] ?? null) || filter_var($d['author'], FILTER_VALIDATE_EMAIL) === false => 'author',
            !is_string($d['startup'] ?? null) || $bilder === null || $bilder === [] || $bilder === ''
                || !is_array($variablen) || array_filter($variablen, static fn (mixed $v): bool => !is_string($v['env_variable'] ?? null)) !== [] => 'broken',
            default => '',
        };

        return ['name' => $name === '' ? '–' : mb_substr($name, 0, 191), 'author' => is_string($d['author'] ?? null) ? mb_substr($d['author'], 0, 190) : '',
            'images' => is_array($bilder) ? count($bilder) : (int) ($bilder !== null), 'variables' => is_array($variablen) ? count($variablen) : 0,
            'time' => (int) strtotime(is_string($d['exported_at'] ?? null) ? $d['exported_at'] : ''), 'reason' => $grund, 'json' => $json];
    }

    /**
     * Was wäre zu tun? `new`: noch nicht da. `exists`: gleicher Name vorhanden, würde überschrieben.
     * `double`: im Upload mehrfach, die neueste Fassung gilt. `invalid`: nimmt Pterodactyl nicht an.
     *
     * @param array<string, string> $files Pfad => Inhalt
     * @param list<array<string, mixed>> $nests siehe nests()
     * @return array{items: list<array<string, mixed>>, ignored: int}
     */
    public static function plan(array $files, array $nests): array
    {
        $da = [];
        foreach ($nests as $nest) {
            foreach ($nest['eggs'] as $egg) {
                $da[mb_strtolower($egg['name'])][] = $egg + ['nest' => $nest['name']];
            }
        }
        $items = [];
        $ignoriert = 0;
        $gesehen = [];
        foreach ($files as $pfad => $inhalt) {
            $egg = self::read($inhalt);
            $summe = hash('sha256', $inhalt);
            if ($egg === null || isset($gesehen[$summe])) {
                $ignoriert += (int) ($egg === null);
                continue;
            }
            $gesehen[$summe] = true;
            // Unter gleichen Namen zählt derselbe Autor mehr
            $treffer = $da[mb_strtolower($egg['name'])] ?? [];
            usort($treffer, static fn (array $a, array $b): int => ($b['author'] === $egg['author']) <=> ($a['author'] === $egg['author']));
            $items[] = $egg + ['path' => (string) $pfad, 'egg' => (int) ($treffer[0]['id'] ?? 0), 'nest' => (string) ($treffer[0]['nest'] ?? ''),
                'state' => $egg['reason'] !== '' ? 'invalid' : ($treffer === [] ? 'new' : 'exists')];
        }
        if (count($items) > self::MAX_EGGS) {
            throw new RuntimeException(t('eggs.error_many', ['max' => (string) self::MAX_EGGS]));
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: $b['time'] <=> $a['time']);
        $namen = [];
        foreach ($items as &$item) {
            if ($item['state'] === 'invalid') {
                continue;
            }
            $name = mb_strtolower($item['name']);
            $item['state'] = isset($namen[$name]) ? 'double' : $item['state'];
            $namen[$name] = true;
        }
        unset($item);
        // Was sich nicht auswählen lohnt, kommt ans Ende
        $rang = ['new' => 0, 'exists' => 0, 'double' => 1, 'invalid' => 2];
        usort($items, static fn (array $a, array $b): int => $rang[$a['state']] <=> $rang[$b['state']]);

        return ['items' => $items, 'ignored' => $ignoriert];
    }

    /** @return array<string, string> JSON-Dateien aus einem Archiv; bei GitHub nur aus $folder */
    public static function unzip(string $path, string $folder = '', bool $github = false): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException(t('eggs.error_zip'));
        }
        $aus = [];
        $menge = 0;
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $s = $zip->statIndex($i);
                $name = (string) ($s['name'] ?? '');
                // GitHub packt alles in einen Ordner „repository-zweig“
                $pfad = $github ? (string) (explode('/', $name, 2)[1] ?? '') : $name;
                if ($s === false || !str_ends_with(strtolower($pfad), '.json') || str_starts_with($pfad, '__MACOSX/')
                    || ($folder !== '' && !str_starts_with($pfad, $folder . '/'))) {
                    continue;
                }
                if ($i >= self::MAX_ENTRIES || ($menge += min((int) $s['size'], self::MAX_EGG + 1)) > self::MAX_TOTAL) {
                    throw new RuntimeException(t('eggs.error_large'));
                }
                // Nicht mehr entpacken, als ein Egg groß sein darf. PHP reserviert die ganze Länge, deshalb höchstens die wirkliche
                if ($s['size'] > 0) {
                    $aus[$pfad] = (string) $zip->getFromIndex($i, min((int) $s['size'], self::MAX_EGG + 1));
                }
            }
        } finally {
            $zip->close();
        }

        return $aus;
    }

    /**
     * Hochgeladene Dateien: Eggs, Archive oder das Bündel, das eggs.js aus vielen Dateien macht.
     *
     * @param array<string, mixed> $upload Eintrag aus $_FILES mit mehreren Dateien
     * @return array<string, string>
     */
    public static function uploaded(array $upload): array
    {
        $aus = [];
        foreach ((array) ($upload['tmp_name'] ?? []) as $i => $tmp) {
            $fehler = (int) ($upload['error'][$i] ?? UPLOAD_ERR_NO_FILE);
            if ($fehler === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $name = basename((string) ($upload['name'][$i] ?? ''));
            if ($fehler !== UPLOAD_ERR_OK || !is_uploaded_file((string) $tmp)) {
                throw new RuntimeException(t('eggs.error_upload', ['file' => $name]));
            }
            $aus = [...$aus, ...self::open((string) $tmp, $name)];
        }

        return $aus;
    }

    /** @return array<string, string> */
    public static function open(string $path, string $name): array
    {
        if (file_get_contents($path, false, null, 0, 2) === 'PK') {
            return self::unzip($path);
        }
        if (filesize($path) > self::MAX_TOTAL) {
            throw new RuntimeException(t('eggs.error_large'));
        }
        $inhalt = (string) file_get_contents($path);
        $buendel = str_starts_with($inhalt, '{"sernuvio-eggs"') ? json_decode($inhalt, true)['sernuvio-eggs'] ?? null : null;
        if (!is_array($buendel)) {
            return [$name => $inhalt];
        }

        return array_filter($buendel, static fn (mixed $v, mixed $k): bool => is_string($v) && is_string($k), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Zerlegt einen GitHub-Link auf ein Repository, einen Ordner oder eine einzelne Datei.
     *
     * @return array{url: string, folder: string, file: string}
     */
    public static function source(string $link): array
    {
        $teil = '[A-Za-z0-9_.-]+';
        $link = (string) preg_replace('/[?#].*$/', '', trim($link));
        if (preg_match("#^https://(?:www\\.)?github\\.com/($teil)/($teil?)(?:\\.git)?(?:/(tree|blob)/($teil)((?:/[^/]+)*))?/?$#D", $link, $t) === 1) {
            [$konto, $repo, $art, $zweig, $pfad] = [$t[1], $t[2], $t[3] ?? '', $t[4] ?? '', $t[5] ?? ''];
        } elseif (preg_match("#^https://raw\\.githubusercontent\\.com/($teil)/($teil)(?:/refs/heads)?/($teil)((?:/[^/]+)+)$#D", $link, $t) === 1) {
            [$konto, $repo, $art, $zweig, $pfad] = [$t[1], $t[2], 'blob', $t[3], $t[4]];
        } else {
            throw new RuntimeException(t('eggs.error_link'));
        }
        $repo = str_ends_with($repo, '.git') ? substr($repo, 0, -4) : $repo;
        $stuecke = array_map(rawurldecode(...), explode('/', trim($pfad, '/')));
        if (array_intersect([$konto, $repo, $zweig, ...$stuecke], ['.', '..']) !== [] || $repo === '' || ($art === 'blob' && $pfad === '')) {
            throw new RuntimeException(t('eggs.error_link'));
        }
        if ($art === 'blob') {
            return ['url' => "https://raw.githubusercontent.com/$konto/$repo/$zweig/" . implode('/', array_map(rawurlencode(...), $stuecke)),
                'folder' => '', 'file' => (string) end($stuecke)];
        }

        return ['url' => "https://codeload.github.com/$konto/$repo/zip/" . ($zweig === '' ? 'HEAD' : $zweig), 'folder' => implode('/', $stuecke), 'file' => ''];
    }

    /** @return array<string, string> */
    public static function fetch(string $link): array
    {
        $quelle = self::source($link);
        $tmp = self::dir() . '/laden-' . bin2hex(random_bytes(8));
        try {
            $datei = fopen($tmp, 'xb');
            $c = curl_init($quelle['url']);
            $menge = 0;
            curl_setopt_array($c, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 60,
                CURLOPT_USERAGENT => 'Sernuvio', CURLOPT_WRITEFUNCTION => static function ($c, string $teil) use ($datei, &$menge): int {
                    return ($menge += strlen($teil)) > self::MAX_TOTAL ? 0 : (int) fwrite($datei, $teil);
                }]);
            $ok = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            fclose($datei);
            if ($status === 404) {
                throw new RuntimeException(t('eggs.error_missing'));
            }
            if ($menge > self::MAX_TOTAL) {
                throw new RuntimeException(t('eggs.error_large'));
            }
            if ($ok !== true || $status !== 200) {
                throw new RuntimeException(t('eggs.error_fetch', ['error' => curl_error($c) ?: 'HTTP ' . $status]));
            }

            return $quelle['file'] !== '' ? self::open($tmp, $quelle['file']) : self::unzip($tmp, $quelle['folder'], true);
        } finally {
            @unlink($tmp);
        }
    }

    // --- Vorschau -----------------------------------------------------------

    /** @param array{items: list<array<string, mixed>>, ignored: int} $plan */
    public static function remember(int $user, array $plan): void
    {
        self::write(self::dir() . '/vorschau-' . $user . '.json', ['id' => bin2hex(random_bytes(8))] + $plan);
    }

    /** @return ?array{id: string, items: list<array<string, mixed>>, ignored: int} */
    public static function preview(int $user): ?array
    {
        $datei = self::dir() . '/vorschau-' . $user . '.json';
        if (!is_file($datei) || time() - (int) filemtime($datei) > 86400) {
            @unlink($datei);

            return null;
        }
        $d = json_decode((string) file_get_contents($datei), true);

        return is_array($d) ? $d : null;
    }

    public static function forget(int $user): void
    {
        @unlink(self::dir() . '/vorschau-' . $user . '.json');
    }

    // --- Aufträge -----------------------------------------------------------

    /** Warum sich hier nichts importieren lässt, sonst leer. `remote`: Pterodactyl läuft woanders. */
    public static function problem(): string
    {
        if (!GameSetup::installed() || !UpdateManager::isEnabled()) {
            return 'remote';
        }
        $bereit = (new UpdateManager())->readiness();

        return $bereit['ok'] ? '' : trim($bereit['reason'] . ' ' . $bereit['hint']);
    }

    /**
     * @param array{items: list<array<string, mixed>>} $preview
     * @param list<int> $picks Nummern der angehakten Zeilen
     * @return int wie viele importiert werden
     */
    public static function import(array $preview, array $picks, int $nest, string $newNest): int
    {
        $buendel = [];
        foreach (array_unique($picks) as $nr) {
            $item = $preview['items'][$nr] ?? null;
            if ($item !== null && $item['state'] !== 'invalid') {
                $buendel[] = ['name' => $item['name'], 'json' => $item['json'], 'egg' => $item['egg']];
            }
        }
        $newNest = trim((string) preg_replace('/\s+/u', ' ', $newNest));
        $neue = array_filter($buendel, static fn (array $b): bool => $b['egg'] === 0) !== [];
        if ($buendel === []) {
            throw new RuntimeException(t('eggs.error_none'));
        }
        if ($neue && $nest < 1 && ($newNest === '' || mb_strlen($newNest) > 100)) {
            throw new RuntimeException(t('eggs.error_nest'));
        }
        $kennung = bin2hex(random_bytes(16));
        $updates = new UpdateManager();
        $datei = $updates->jobsDir() . '/eggs-' . $kennung . '.bundle';
        // Reste gescheiterter Läufe; der Helfer räumt sein Bündel selbst weg
        foreach (glob($updates->jobsDir() . '/eggs-*.bundle') ?: [] as $alt) {
            time() - (int) @filemtime($alt) < 86400 || @unlink($alt);
        }
        if (!is_dir(dirname($datei))) {
            @mkdir(dirname($datei), 0750, true);
        }
        self::write($datei, $buendel);
        try {
            self::start($updates, ['op' => 'import', 'bundle' => $kennung, 'nest' => $nest > 0 ? (string) $nest : '', 'nest_name' => $nest > 0 ? '' : $newNest]);
        } catch (RuntimeException $fehler) {
            @unlink($datei);
            throw $fehler;
        }

        return count($buendel);
    }

    /** @param list<int> $ids */
    public static function delete(array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            throw new RuntimeException(t('eggs.error_none'));
        }
        self::start(new UpdateManager(), ['op' => 'delete', 'eggs' => implode(',', $ids)]);
    }

    /** @param array<string, string> $data */
    private static function start(UpdateManager $updates, array $data): void
    {
        $problem = self::problem();
        if ($problem !== '') {
            throw new RuntimeException($problem === 'remote' ? t('eggs.remote') : $problem);
        }
        // Der Helfer vergleicht: Importiert wird nur in das Pterodactyl, mit dem Sernuvio verbunden ist
        $data['host'] = strtolower((string) parse_url((new GameServerManager())->settings()['base_url'], PHP_URL_HOST));
        $updates->startWorker($updates->createJob(UpdateManager::ACTION_EGGS, $data));
    }

    /** @return ?array<string, mixed> der letzte Import oder das letzte Löschen */
    public static function job(): ?array
    {
        foreach ((new UpdateManager())->jobs(20) as $job) {
            if ($job['action'] === UpdateManager::ACTION_EGGS) {
                return $job;
            }
        }

        return null;
    }

    /**
     * Das Ergebnis steht im Protokoll, je Egg eine Zeile (siehe deploy/pterodactyl-eggs.php).
     *
     * @return array{added: int, updated: int, deleted: int, failed: list<string>}
     */
    public static function result(string $log): array
    {
        preg_match_all('/^\[(neu|ersetzt|entfernt|fehler)\] (.*)$/m', $log, $treffer, PREG_SET_ORDER);
        $aus = ['neu' => [], 'ersetzt' => [], 'entfernt' => [], 'fehler' => []];
        foreach ($treffer as $t) {
            $aus[$t[1]][] = $t[2];
        }

        return ['added' => count($aus['neu']), 'updated' => count($aus['ersetzt']), 'deleted' => count($aus['entfernt']), 'failed' => $aus['fehler']];
    }

    private static function dir(): string
    {
        $dir = App::root() . '/storage/game-eggs';
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new RuntimeException(t('msg.auftragsordner_konnte_nicht_angelegt_werde', ['v1' => $dir]));
        }

        return $dir;
    }

    /** @param array<array-key, mixed> $daten */
    private static function write(string $datei, array $daten): void
    {
        // Eigener Name je Aufruf: Zwei Seiten zugleich nähmen sich die Datei sonst gegenseitig weg
        $neu = $datei . '.' . bin2hex(random_bytes(4)) . '.neu';
        if (file_put_contents($neu, json_encode($daten, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false
            || !chmod($neu, 0600) || !rename($neu, $datei)) {
            throw new RuntimeException(t('msg.auftrag_konnte_nicht_geschrieben_werden', ['v1' => $datei]));
        }
    }
}
