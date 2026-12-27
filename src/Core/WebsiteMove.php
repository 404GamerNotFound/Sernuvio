<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Closure;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\HostedDatabaseRepository;
use Sernuvio\Repositories\MoveRepository;
use Sernuvio\Repositories\WebsiteRepository;
use RuntimeException;
use Throwable;

/**
 * Eine Webseite auf einen anderen eigenen Server umziehen: Hauptserver → Hosting-Server, zurück, oder zwischen zweien.
 *
 * Gesteuert wird vom Hauptserver, im Hintergrund (bin/website-move.php). Das Paket (Core\MovePackage) läuft über ihn. Bis zum
 * Umschalten ändert sich am alten Ort nichts, außer dass die Webseite gesperrt ist; scheitert etwas, geht sie dort wieder an
 * und das Ziel wird aufgeräumt. Danach bleibt die alte Fassung gesperrt liegen, bis ein Administrator sie löscht (clean).
 *
 * Eine Seite ist ein Server: null = dieser hier, sonst die Nummer des Hosting-Servers.
 */
final class WebsiteMove
{
    /** Für Tests: ersetzt ClusterHosting::request() */
    public static ?Closure $channel = null;

    private const STALE = 6 * 3600;

    // --- Stand ---------------------------------------------------------------------

    private static function file(int $id): string
    {
        $dir = App::root() . '/storage/moves';
        is_dir($dir) || @mkdir($dir, 0700, true);

        return $dir . '/' . $id . '.json';
    }

    /** @return array<string, mixed>|null */
    public static function state(int $id): ?array
    {
        $stand = is_file(self::file($id)) ? json_decode((string) file_get_contents(self::file($id)), true) : null;
        if (is_array($stand) && $stand['status'] === 'running' && ($stand['started'] ?? 0) < time() - self::STALE) {
            $stand = ['status' => 'failed', 'message' => t('move.aborted')] + $stand;
        }

        return is_array($stand) ? $stand : null;
    }

    public static function running(int $id): bool
    {
        return (self::state($id)['status'] ?? '') === 'running';
    }

    /** @param array<string, mixed> $werte */
    private static function save(int $id, array $werte): void
    {
        $neu = $werte + (is_file(self::file($id)) ? (array) json_decode((string) file_get_contents(self::file($id)), true) : []);
        $datei = self::file($id);
        file_put_contents($datei . '.neu', json_encode($neu, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        chmod($datei . '.neu', 0600);
        rename($datei . '.neu', $datei);
    }

    public static function forget(int $id): void
    {
        @unlink(self::file($id));
    }

    /** Mögliche Ziele. @return array<int, string> 0 = dieser Server */
    public static function targets(array $site): array
    {
        $aus = [];
        if ($site['hosting_server_id'] !== null && SiteIsolation::available()) {
            $aus[0] = t('hosting.primary');
        }
        foreach (ClusterHosting::nodes() as $nummer => $knoten) {
            if ((int) ($site['hosting_server_id'] ?? 0) !== $nummer) {
                $aus[$nummer] = (string) $knoten['name'];
            }
        }

        return $aus;
    }

    // --- Oberfläche ----------------------------------------------------------------

    public static function start(array $site, int $to): void
    {
        $id = (int) $site['id'];
        if (!isset(self::targets($site)[$to])) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        if (in_array(self::state($id)['status'] ?? '', ['running', 'done'], true)) {
            throw new RuntimeException(t(self::running($id) ? 'move.running' : 'move.clean_first'));
        }
        if (!in_array($site['status'], ['active', 'suspended'], true)) {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $problem = $site['hosting_server_id'] === null ? MovePackage::problem($site) : '';
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
        self::forget($id);
        self::save($id, ['status' => 'running', 'step' => 'check', 'from' => $site['hosting_server_id'] === null ? null : (int) $site['hosting_server_id'],
            'to' => $to === 0 ? null : $to, 'started' => time(), 'message' => '', 'notes' => []]);
        self::spawn('--site=' . $id);
    }

    public static function spawn(string $argument): void
    {
        $befehl = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/website-move.php') . ' ' . escapeshellarg($argument);
        $prozess = @popen($befehl . ' > /dev/null 2>&1 &', 'r');
        $prozess === false || pclose($prozess);
    }

    /** Die gesperrte alte Fassung löschen. @return list<string> */
    public static function clean(array $site): array
    {
        $id = (int) $site['id'];
        $stand = self::state($id);
        if (($stand['status'] ?? '') !== 'done' || !is_array($stand['source'] ?? null)) {
            throw new RuntimeException(t('flash.website_not_found'));
        }
        $quelle = $stand['source'];
        if ($quelle['hosting_server_id'] !== null) {
            $rest = array_values(array_filter((array) (self::request($quelle, 'site-retire', ['purge' => true], 240)['left'] ?? []), is_string(...)));
        } else {
            $rest = WebsiteRemoval::local($quelle);
            foreach ((new DatabaseRepository())->forWebsite($id) as $db) {
                (new DatabaseRepository())->delete((int) $db['id']);
            }
        }
        self::forget($id);

        return $rest;
    }

    // --- Ablauf im Hintergrund --------------------------------------------------------

    public static function run(int $id): bool
    {
        $sperre = fopen(self::file($id) . '.lock', 'ce');
        if ($sperre === false || !flock($sperre, LOCK_EX | LOCK_NB) || !self::running($id)) {
            return false;
        }
        $stand = (array) self::state($id);
        $sites = new WebsiteRepository();
        $quelle = $sites->find($id);
        if ($quelle === null) {
            return false;
        }
        $von = $quelle['hosting_server_id'] === null ? null : (int) $quelle['hosting_server_id'];
        $nach = $stand['to'];
        $schluessel = HostedSite::validKey($quelle['hosting_key'] ?? null) ? (string) $quelle['hosting_key'] : bin2hex(random_bytes(32));
        $ziel = ['hosting_server_id' => $nach, 'hosting_key' => $schluessel] + $quelle;
        $dir = MovePackage::dir('move-' . $id);
        $gesperrt = false;
        $angelegt = false;
        try {
            self::save($id, ['step' => 'pack']);
            if ($von === null) {
                $gesperrt = $quelle['status'] === 'active';
                $gesperrt && MovePackage::setStatus($quelle, 'suspended');
                MovePackage::export($quelle, $dir);
            } else {
                self::request($quelle, 'move-export', []);
                $gesperrt = $quelle['status'] === 'active';
                self::wait($quelle);
                self::fetch($quelle, $dir);
                self::request($quelle, 'move-clean', []);
            }
            $dateien = MovePackage::files($dir);
            $angaben = json_decode((string) file_get_contents($dir . '/settings.json'), true, 32, JSON_THROW_ON_ERROR);
            $namen = [(string) $quelle['domain'], ...Hosting::parseAliases((string) ($angaben['site']['aliases'] ?? ''), (string) $quelle['domain'])];
            $datenbanken = array_column($angaben['databases'], 'name');
            $bytes = array_sum(array_column($dateien, 'size'));

            self::save($id, ['step' => 'transfer']);
            if ($nach === null) {
                // Die eigenen Namen stehen hier schon in der Liste, deshalb nur Datenbanken und Platz
                MovePackage::assertRoom([], $datenbanken, $bytes);
                $angelegt = true;
                $lokal = ['status' => 'suspended', 'hosting_server_id' => null, 'vhost_managed' => 1, 'aliases' => '', 'ssl_enabled' => 0,
                    'document_root' => '', 'php_version' => (string) ($angaben['site']['php_version'] ?? $quelle['php_version'])] + $ziel;
                $haus = HostedSite::provision($lokal, false);
                self::save($id, ['step' => 'unpack']);
                $lokal = ['status' => 'active', 'document_root' => $haus['root'], 'php_version' => $haus['php_version']] + $lokal;
                $hinweise = MovePackage::import($lokal, $dir);
            } else {
                self::request($ziel, 'move-check', ['names' => $namen, 'databases' => $datenbanken, 'bytes' => $bytes]);
                $angelegt = true;
                $haus = self::request($ziel, 'provision', ['name' => (string) $quelle['name'], 'domain' => (string) $quelle['domain'], 'starter' => 'wordpress',
                    'php' => (string) ($angaben['site']['php_version'] ?? '')], 120);
                if (!is_string($haus['root'] ?? null) || !SiteIsolation::isPath($haus['root']) || preg_match('/^[5-9]\.\d{1,2}$/D', (string) ($haus['php_version'] ?? '')) !== 1) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
                self::push($ziel, $dir, $dateien);
                self::save($id, ['step' => 'unpack']);
                self::request($ziel, 'move-import', []);
                $hinweise = self::wait($ziel);
                self::request($ziel, 'move-clean', []);
            }

            // Umschalten
            $moves = new MoveRepository();
            if ($nach !== null) {
                $moves->clear($id);
                $wunsch = new HostedDatabaseRepository();
                $da = array_map(static fn (array $w): string => $w['kind'] . ':' . $w['resource'], $wunsch->forWebsite($id));
                foreach ([...array_map(static fn (string $n): array => ['mysql', $n], $datenbanken),
                    ...array_map(static fn (array $f): array => ['sqlite', substr(basename($f['name'], '.sqlite'), 7)],
                        array_values(array_filter($dateien, static fn (array $f): bool => str_starts_with($f['name'], 'sqlite-'))))] as [$art, $name]) {
                    in_array($art . ':' . $name, $da, true) || $wunsch->reserve($id, $art, $name, $name);
                }
            }
            $moves->assign($id, $nach, $schluessel, $nach === null ? $haus['root'] : '', $haus['php_version'], 'active');
            self::save($id, ['status' => 'done', 'step' => '', 'notes' => $hinweise, 'source' => ['status' => 'suspended'] + $quelle, 'finished' => time(),
                'address' => $nach === null ? '' : (string) (ClusterHosting::nodes()[$nach]['public_ip'] ?? '')]);

            return true;
        } catch (Throwable $fehler) {
            error_log('Sernuvio: Umzug von Webseite ' . $id . ': ' . $fehler->getMessage());
            $grund = $fehler instanceof RuntimeException ? $fehler->getMessage() : t('hosting.unavailable');
            foreach ([
                static function () use ($angelegt, $nach, $ziel, $quelle, $id): void {
                    if (!$angelegt) {
                        return;
                    }
                    if ($nach !== null) {
                        self::request($ziel, 'move-clean', []);
                        self::request($ziel, 'site-retire', ['purge' => true], 240);

                        return;
                    }
                    $jetzt = (array) (new WebsiteRepository())->find($id);
                    WebsiteRemoval::local(['hosting_server_id' => null, 'vhost_managed' => 1, 'document_root' => SiteIsolation::root($ziel)] + $jetzt);
                    (new MoveRepository())->clear($id);
                    (new WebsiteRepository())->restoreRemote($id, $quelle);
                },
                static function () use ($gesperrt, $von, $quelle): void {
                    if ($von !== null) {
                        self::request($quelle, 'move-release', ['active' => $gesperrt]);
                    } elseif ($gesperrt) {
                        MovePackage::setStatus($quelle, 'active');
                    }
                },
            ] as $schritt) {
                try {
                    $schritt();
                } catch (Throwable $e) {
                    $grund .= "\n" . $e->getMessage();
                }
            }
            self::save($id, ['status' => 'failed', 'message' => mb_substr($grund, 0, 2000)]);

            return false;
        } finally {
            MovePackage::remove('move-' . $id);
            fclose($sperre);
        }
    }

    /** @param array<string, mixed> $site @param array<string, mixed> $angaben @return array<string, mixed> */
    private static function request(array $site, string $was, array $angaben, int $sekunden = 60): array
    {
        return self::$channel === null ? ClusterHosting::request($site, $was, $angaben, 5, $sekunden) : (self::$channel)($site, $was, $angaben);
    }

    /** Warten, bis der andere Server fertig ist. @return list<string> Hinweise */
    private static function wait(array $site): array
    {
        $ende = time() + self::STALE - 1800;
        $aussetzer = 0;
        while (time() < $ende) {
            try {
                $stand = self::request($site, 'move-state', []);
                $aussetzer = 0;
            } catch (NodeError $e) {
                // Eine kurz gestörte Leitung beendet keinen Umzug
                if (++$aussetzer > 20) {
                    throw $e;
                }
                sleep(6);
                continue;
            }
            if (($stand['status'] ?? '') === 'done') {
                return array_values(array_filter((array) ($stand['notes'] ?? []), is_string(...)));
            }
            if (($stand['status'] ?? '') !== 'running') {
                throw new RuntimeException((string) ($stand['message'] ?? t('hosting.unavailable')));
            }
            self::$channel === null && sleep(3);
        }
        throw new RuntimeException(t('move.aborted'));
    }

    private static function fetch(array $site, string $dir): void
    {
        foreach ((array) (self::request($site, 'move-files', [], 300)['files'] ?? []) as $datei) {
            $offset = 0;
            [$name, $groesse] = [(string) ($datei['name'] ?? ''), (int) ($datei['size'] ?? -1)];
            do {
                $stueck = base64_decode((string) (self::request($site, 'move-chunk', ['file' => $name, 'offset' => $offset], 300)['data'] ?? ''), true);
                if ($stueck === false || ($stueck === '' && $offset < $groesse)) {
                    throw new RuntimeException(t('move.damaged'));
                }
                MovePackage::append($dir, $name, $offset, $stueck);
                $offset += strlen($stueck);
            } while ($offset < $groesse);
            if (!hash_equals((string) ($datei['hash'] ?? ''), (string) hash_file('sha256', $dir . '/' . $name))) {
                throw new RuntimeException(t('move.damaged'));
            }
        }
    }

    /** @param list<array{name: string, size: int, hash: string}> $dateien */
    private static function push(array $site, string $dir, array $dateien): void
    {
        foreach ($dateien as $datei) {
            $offset = 0;
            do {
                $stueck = MovePackage::read($dir, $datei['name'], $offset);
                self::request($site, 'move-put', ['file' => $datei['name'], 'offset' => $offset, 'data' => base64_encode($stueck)], 300);
                $offset += strlen($stueck);
            } while ($offset < $datei['size']);
        }
        $dort = array_column((array) (self::request($site, 'move-files', [], 300)['files'] ?? []), 'hash', 'name');
        foreach ($dateien as $datei) {
            if (($dort[$datei['name']] ?? '') !== $datei['hash']) {
                throw new RuntimeException(t('move.damaged'));
            }
        }
    }

    // --- Auf dem Hosting-Server ----------------------------------------------------------

    /** @param array<string, mixed>|null $site @param array<string, mixed> $input @return array<string, mixed> */
    public static function perform(?array $site, string $key, string $operation, array $input): array
    {
        $dir = MovePackage::dir($key);
        $text = static fn (string $feld): string => is_string($input[$feld] ?? null) ? $input[$feld] : throw new RuntimeException(t('hosting.invalid_request'));
        $zahl = static fn (string $feld): int => is_int($input[$feld] ?? null) ? $input[$feld] : throw new RuntimeException(t('hosting.invalid_request'));
        if ($operation === 'move-check') {
            if ($site !== null) {
                throw new RuntimeException(t('move.leftover'));
            }
            MovePackage::assertRoom(array_values(array_filter((array) ($input['names'] ?? []), is_string(...))),
                array_values(array_filter((array) ($input['databases'] ?? []), is_string(...))), max(0, $zahl('bytes')));

            return [];
        }
        if ($operation === 'move-clean') {
            MovePackage::remove($key);

            return [];
        }
        if ($site === null || $site['hosting_server_id'] !== null) {
            throw new RuntimeException(t('flash.website_not_found'));
        }
        $id = (int) $site['id'];

        switch ($operation) {
            case 'move-export':
            case 'move-import':
                $problem = $operation === 'move-export' ? MovePackage::problem($site) : '';
                if ($problem !== '') {
                    throw new RuntimeException($problem);
                }
                if ($operation === 'move-export') {
                    MovePackage::remove($key);
                }
                self::forget($id);
                self::save($id, ['status' => 'running', 'started' => time(), 'message' => '', 'notes' => []]);
                self::$channel === null ? self::spawn('--' . substr($operation, 5) . '=' . $id) : self::node($id, substr($operation, 5));

                return [];
            case 'move-state':
                return array_intersect_key(self::state($id) ?? ['status' => 'failed', 'message' => t('move.aborted')], ['status' => 1, 'message' => 1, 'notes' => 1]);
            case 'move-files':
                return ['files' => MovePackage::files($dir)];
            case 'move-chunk':
                return ['data' => base64_encode(MovePackage::read($dir, $text('file'), $zahl('offset')))];
            case 'move-put':
                $daten = base64_decode($text('data'), true);
                $daten === false && throw new RuntimeException(t('hosting.invalid_request'));
                MovePackage::append($dir, $text('file'), $zahl('offset'), $daten);

                return [];
            case 'move-release':
                MovePackage::remove($key);
                self::forget($id);
                if (($input['active'] ?? false) === true && $site['status'] === 'suspended') {
                    MovePackage::setStatus($site, 'active');
                }

                return [];
        }
        throw new RuntimeException(t('hosting.invalid_request'));
    }

    /** Packen oder Auspacken im Hintergrund auf dem Hosting-Server. */
    public static function node(int $id, string $was): bool
    {
        $site = (new WebsiteRepository())->find($id);
        if ($site === null || !self::running($id) || !HostedSite::validKey($site['hosting_key'] ?? null)) {
            return false;
        }
        $dir = MovePackage::dir((string) $site['hosting_key']);
        try {
            $hinweise = [];
            if ($was === 'export') {
                $site['status'] === 'active' && MovePackage::setStatus($site, 'suspended');
                MovePackage::export($site, $dir);
            } else {
                $hinweise = MovePackage::import($site, $dir);
            }
            self::save($id, ['status' => 'done', 'notes' => $hinweise]);
            // Auf dem Hosting-Server steht der Stand nur für den Hauptserver da
            return true;
        } catch (Throwable $fehler) {
            error_log('Sernuvio: Umzug (' . $was . ') von Webseite ' . $id . ': ' . $fehler->getMessage());
            self::save($id, ['status' => 'failed', 'message' => mb_substr($fehler->getMessage(), 0, 1000)]);

            return false;
        }
    }
}
