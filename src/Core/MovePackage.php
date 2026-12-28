<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\MoveRepository;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;
use RuntimeException;

/**
 * Eine Webseite als Paket: Dateien, Datenbanken samt Benutzern und Kennwörtern, SQLite und Einstellungen. Ein Server packt,
 * der andere packt aus (Core\WebsiteMove). Datenbanken behalten Namen und Kennwort, damit die Anwendung weiterläuft.
 * Das Paket enthält Kennwörter im Klartext: Es liegt nur in einem 0700-Ordner und wird nach dem Umzug gelöscht.
 */
final class MovePackage
{
    private const FILE = '/^(archive\.tar\.gz|settings\.json|sqlite-[a-z0-9][a-z0-9_-]{0,62}\.sqlite)$/D';

    public static function dir(string $key): string
    {
        $dir = App::root() . '/storage/moves/' . substr(hash('sha256', $key), 0, 24);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(t('move.storage'));
        }

        return $dir;
    }

    public static function remove(string $key): void
    {
        (new BackupManager())->removeTree(self::dir($key));
    }

    /** Was einen Umzug dieser Webseite verhindert. Läuft dort, wo sie liegt. */
    public static function problem(array $site): string
    {
        $id = (int) $site['id'];

        return match (true) {
            CmsInstaller::busy($id) => t('cms.working'),
            (new BackupManager())->isRunning($id) => t('websites.delete_backup_running'),
            (new BackupManager())->tarBinary() === null => t('msg.tar_ist_nicht_installiert'),
            (int) $site['vhost_managed'] !== 1 => t('rename.external'),
            (new WebsiteSyncRepository())->forWebsite($id) !== [] || (new WebsiteMirrorRepository())->byWebsite($id) !== null
                || WebsiteSqlite::info((string) $site['domain']) !== null => t('rename.synced'),
            NodeApps::proxyPort($site) > 0 || DockerApps::proxyPort($site) > 0 || PhpApp::settings($site)['worker'] || PhpApp::settings($site)['scheduler'] => t('move.stop_apps'),
            default => '',
        };
    }

    /** Während des Umzugs ist die Webseite gesperrt, sonst fehlte, was in der Zwischenzeit dazukommt. */
    public static function setStatus(array $site, string $status): void
    {
        $vhosts = new VhostManager();
        $vhosts->write(['status' => $status] + $site);
        $lauf = $vhosts->apply();
        if (!$lauf['ok']) {
            $vhosts->write($site);
            throw new RuntimeException(t('hosting.webserver_failed') . ' ' . mb_substr($lauf['output'], 0, 500));
        }
        (new WebsiteRepository())->setStatus((int) $site['id'], $status);
    }

    public static function export(array $site, string $dir): void
    {
        $id = (int) $site['id'];
        if ((new \Sernuvio\Repositories\PostgresRepository())->count($id) > 0) {
            throw new RuntimeException(t('pg.no_move'));
        }
        $backups = new BackupManager();
        $sperre = $backups->lock($id);
        if ($sperre === false) {
            throw new RuntimeException(t('websites.delete_backup_running'));
        }
        $repo = new DatabaseRepository();
        $datenbanken = [];
        foreach ($repo->forWebsite($id) as $db) {
            $datenbanken[] = ['name' => (string) $db['name'], 'users' => array_map(static fn (array $u): array => ['username' => (string) $u['username'],
                'password' => Crypto::decrypt($repo->findUserSecret((int) $u['id']) ?? '')], $repo->users((int) $db['id']))];
        }
        // „current“ zeigt auf eine Veröffentlichung; auf dem neuen Server ist sie das Verzeichnis selbst
        $root = realpath((string) $site['document_root']);
        if ($root === false) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_gibt_es_nicht', ['v1' => (string) $site['document_root']]));
        }
        $ergebnis = $backups->create(['document_root' => $root] + $site, array_column($datenbanken, 'name'), ['files', 'databases'], $dir, websiteCopy: true);
        if (!$ergebnis['ok'] || !rename($dir . '/' . $ergebnis['filename'], $dir . '/archive.tar.gz')) {
            throw new RuntimeException((string) $ergebnis['message']);
        }
        foreach (WebsiteSqlite::managed($site) as $datei) {
            WebsiteSqlite::snapshot($datei['path'], $dir . '/sqlite-' . $datei['name'] . '.sqlite');
        }
        $moves = new MoveRepository();
        $tabellen = [];
        foreach (MoveRepository::TABLES as $tabelle) {
            $tabellen[$tabelle] = $moves->rows($tabelle, $id);
        }
        // PHP-Skripte nach Zeitplan gibt es auf isolierten Webseiten nicht
        $skripte = count(array_filter($tabellen['cron_tasks'], static fn (array $t): bool => $t['type'] !== 'url'));
        $tabellen['cron_tasks'] = array_values(array_map(static fn (array $t): array => array_diff_key($t, ['running_since' => 1, 'last_status' => 1]),
            array_filter($tabellen['cron_tasks'], static fn (array $t): bool => $t['type'] === 'url')));
        $schutz = [];
        foreach ((new ProtectionRepository())->withUsers($id) as $ordner) {
            $schutz[(string) $ordner['path']] = array_map(static fn (array $u): array => ['username' => (string) $u['username'], 'hash' => (string) $u['password_hash']], $ordner['users']);
        }
        $datei = $dir . '/settings.json';
        $text = json_encode(['id' => $id, 'domain' => (string) $site['domain'], 'site' => array_intersect_key($site, array_flip(['aliases', 'waf_mode', 'backup_schedule', 'backup_keep', 'php_version', 'web_dir'])),
            'databases' => $datenbanken, 'tables' => $tabellen, 'protected' => $schutz, 'scripts' => $skripte,
            'htaccess' => !SiteIsolation::enabled($site) && is_file($root . '/.htaccess')], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents($datei, $text) !== strlen($text)) {
            throw new RuntimeException(t('move.storage'));
        }
        array_map(static fn (string $f): bool => chmod($f, 0600), glob($dir . '/*') ?: []);
    }

    /** @return list<array{name: string, size: int, hash: string}> */
    public static function files(string $dir): array
    {
        $aus = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (preg_match(self::FILE, $name) === 1 && is_file($dir . '/' . $name) && !is_link($dir . '/' . $name)) {
                $aus[] = ['name' => $name, 'size' => (int) filesize($dir . '/' . $name), 'hash' => (string) hash_file('sha256', $dir . '/' . $name)];
            }
        }

        return $aus;
    }

    public static function read(string $dir, string $name, int $offset): string
    {
        if (preg_match(self::FILE, $name) !== 1 || $offset < 0 || ($h = @fopen($dir . '/' . $name, 'rb')) === false) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }
        fseek($h, $offset);
        $daten = (string) fread($h, HostedBackups::CHUNK);
        fclose($h);

        return $daten;
    }

    /** Ein Stück anhängen. Es muss genau dort beginnen, wo die Datei endet. */
    public static function append(string $dir, string $name, int $offset, string $data): void
    {
        clearstatcache();
        $datei = $dir . '/' . $name;
        if (preg_match(self::FILE, $name) !== 1 || $offset !== (is_file($datei) ? filesize($datei) : 0)
            || file_put_contents($datei, $data, FILE_APPEND | LOCK_EX) !== strlen($data)) {
            throw new RuntimeException(t('move.storage'));
        }
        chmod($datei, 0600);
    }

    /** Fehlt für das Paket etwas auf diesem Server? @param list<string> $names Domain und weitere Namen @param list<string> $databases */
    public static function assertRoom(array $names, array $databases, int $bytes): void
    {
        if (!SiteIsolation::available() || (new BackupManager())->tarBinary() === null) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        foreach ($names as $name) {
            HostedSite::assertDomainAvailable($name);
        }
        if ($databases !== []) {
            $mysql = new MysqlManager();
            if (!MysqlManager::isEnabled() || $mysql->check() !== null) {
                throw new RuntimeException(t('hosting.database_failed'));
            }
            foreach ($databases as $db) {
                if (!MysqlManager::isValidIdentifier($db) || $mysql->databaseExists($db)) {
                    throw new RuntimeException(t('move.database_exists', ['name' => $db]));
                }
            }
        }
        // Paket, ausgepackte Kopie und die Webseite selbst liegen kurz nebeneinander
        $frei = (new BackupManager())->freeBytes();
        if ($frei !== null && $frei < $bytes * 3 + 200 * 1024 * 1024) {
            throw new RuntimeException(t('move.no_space', ['needed' => bytes_text($bytes * 3 + 200 * 1024 * 1024)]));
        }
    }

    /**
     * Auspacken in eine leere, eben eingerichtete isolierte Webseite dieses Servers.
     *
     * @return list<string> Hinweise
     */
    public static function import(array $site, string $dir): array
    {
        $angaben = json_decode((string) file_get_contents($dir . '/settings.json'), true, 32, JSON_THROW_ON_ERROR);
        $id = (int) $site['id'];
        $root = (string) $site['document_root'];
        if (!SiteIsolation::enabled($site) || ($angaben['domain'] ?? null) !== $site['domain'] || !is_int($angaben['id'] ?? null)) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }
        $backups = new BackupManager();
        $arbeit = $dir . '/extracted';
        $backups->removeTree($arbeit);
        mkdir($arbeit, 0700);
        $backups->extractMirror($dir . '/archive.tar.gz', $arbeit);
        $paket = new MirrorSnapshot($arbeit, $angaben['id'], (string) $angaben['domain'], websiteCopy: true);
        $paket->normalizeLinks();

        $mysql = new MysqlManager();
        $host = MysqlManager::userHost();
        $repo = new DatabaseRepository();
        foreach ($angaben['databases'] as $db) {
            $name = (string) $db['name'];
            if (!isset($paket->databases[$name]) || $mysql->databaseExists($name)) {
                throw new RuntimeException(t('move.database_exists', ['name' => $name]));
            }
            $mysql->createDatabase($name);
            // Sofort eintragen, damit ein Abbruch sie beim Aufräumen findet
            $dbId = $repo->create($id, $name);
            foreach ($db['users'] as $u) {
                if ($mysql->userExists((string) $u['username'], $host)) {
                    throw new RuntimeException(t('move.database_exists', ['name' => (string) $u['username']]));
                }
                $mysql->createUser((string) $u['username'], $host, (string) $u['password'], $name);
                $repo->createUser($dbId, (string) $u['username'], $host, Crypto::encrypt((string) $u['password']));
            }
            $u = $db['users'][0] ?? throw new RuntimeException(t('hosting.database_failed'));
            $backups->importMirrorDatabase($name, $paket->databases[$name], (string) $u['username'], (string) $u['password']);
        }

        // Die Startseite, die das Einrichten hinterlegt hat
        foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $rest) {
            $backups->removeTree($root . '/' . $rest);
        }
        $backups->restoreMirrorFiles($paket, $root, false, websiteCopy: true);
        if (!Hosting::shareTree($root)) {
            throw new RuntimeException(t('move.storage'));
        }
        foreach (glob($dir . '/sqlite-*.sqlite') ?: [] as $datei) {
            WebsiteSqlite::create($site, substr(basename($datei, '.sqlite'), 7), snapshot: $datei);
        }

        $moves = new MoveRepository();
        $schutz = new ProtectionRepository();
        foreach (MoveRepository::TABLES as $tabelle) {
            foreach ((array) ($angaben['tables'][$tabelle] ?? []) as $zeile) {
                $neu = $moves->put($tabelle, $id, $zeile);
                if ($tabelle === 'protected_dirs') {
                    foreach ((array) ($angaben['protected'][$zeile['path']] ?? []) as $u) {
                        $schutz->addUser($neu, (string) $u['username'], (string) $u['hash']);
                    }
                }
                if ($tabelle === 'website_error_pages') {
                    ErrorPageManager::write((string) $site['domain'], (int) $zeile['status_code'], (string) $zeile['html']);
                }
            }
        }
        $sites = new WebsiteRepository();
        $alt = (array) $angaben['site'];
        $sites->updateSettings($id, ['aliases' => implode(' ', Hosting::parseAliases((string) ($alt['aliases'] ?? ''), (string) $site['domain'])),
            'waf_mode' => $alt['waf_mode'] ?? null, 'ssl_enabled' => false] + $site);
        $sites->updateBackupSettings($id, BackupManager::isValidSchedule((string) ($alt['backup_schedule'] ?? '')) ? (string) $alt['backup_schedule'] : '',
            BackupManager::clampKeep((int) ($alt['backup_keep'] ?? 7)));
        in_array($alt['web_dir'] ?? '', ['', 'public'], true) && $sites->setWebDir($id, (string) ($alt['web_dir'] ?? ''));
        $jetzt = (array) $sites->find($id);
        // Die robots.txt schreibt sonst nur das Formular
        $robots = $angaben['tables']['website_robots'][0] ?? null;
        if (is_array($robots) && ($robots['mode'] ?? '') === 'managed') {
            ErrorPageManager::put((string) $site['domain'], 'robots.txt', (string) ($robots['content'] ?? ''));
        }
        $fehler = HostedProtection::applyVhost($jetzt);
        if ($fehler !== '') {
            throw new RuntimeException($fehler);
        }
        $backups->removeTree($arbeit);

        return array_values(array_filter([
            ($angaben['scripts'] ?? 0) > 0 ? t('move.note_scripts', ['count' => (int) $angaben['scripts']]) : '',
            ($angaben['htaccess'] ?? false) === true ? t('move.note_htaccess') : '',
        ]));
    }
}
