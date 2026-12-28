<?php
declare(strict_types=1);

/**
 * Letzter Schritt einer Wiederherstellung des Servers: aus der zurückgespielten Datenbank des Panels alles neu erzeugen,
 * was der Server braucht. Läuft als Benutzer der Oberfläche, aufgerufen von sernuvio-serverbackup --restore, und lässt sich wiederholen.
 *
 *   php bin/server-restore.php [Ordner mit mysql/<name>.sql]
 *
 * Zeilen mit „OFFEN “ am Anfang sind für den Betreiber: das ist noch von Hand zu tun.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\FpmPool;
use Sernuvio\Core\FtpAccounts;
use Sernuvio\Core\MailManager;
use Sernuvio\Core\MysqlManager;
use Sernuvio\Core\ProcessRunner;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\VhostManager;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\WebsiteRepository;

if (PHP_SAPI !== 'cli' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
    fwrite(STDERR, "Bitte als Benutzer der Oberfläche starten.\n");
    exit(1);
}
App::init(dirname(__DIR__));
set_time_limit(0);

$ordner = rtrim((string) ($argv[1] ?? ''), '/');
$fehler = 0;
$versuch = static function (string $was, callable $tun) use (&$fehler): void {
    try {
        $tun();
        echo $was, "\n";
    } catch (Throwable $e) {
        $fehler++;
        echo 'OFFEN ', $was, ': ', str_replace("\n", ' ', $e->getMessage()), "\n";
    }
};

$webseiten = array_values(array_filter((new WebsiteRepository())->all(), static fn (array $w): bool => $w['hosting_server_id'] === null));

// Datenbanken: Konten mit den alten Kennwörtern, damit die Webseiten ohne Änderung weiterlaufen
$repo = new DatabaseRepository();
$mysql = null;
foreach ($webseiten as $w) {
    foreach ($repo->forWebsite((int) $w['id']) as $db) {
        $versuch('Datenbank ' . $db['name'], static function () use ($db, $repo, $ordner, &$mysql): void {
            $mysql ??= new MysqlManager();
            $name = (string) $db['name'];
            if (!$mysql->databaseExists($name)) {
                $mysql->createDatabase($name);
                $datei = $ordner . '/mysql/' . $name . '.sql';
                if ($ordner === '' || !is_file($datei)) {
                    throw new RuntimeException('Der Abzug fehlt, die Datenbank ist leer.');
                }
                (new BackupManager())->importDatabase($name, $datei);
            }
            foreach ($repo->users((int) $db['id']) as $user) {
                if (!$mysql->userExists((string) $user['username'], (string) $user['host'])) {
                    $mysql->createUser((string) $user['username'], (string) $user['host'],
                        Crypto::decrypt((string) $repo->findUserSecret((int) $user['id'])), $name);
                }
                $mysql->grant((string) $user['username'], (string) $user['host'], $name);
            }
        });
    }
}

foreach ($webseiten as $w) {
    foreach ((new Sernuvio\Repositories\PostgresRepository())->forWebsite((int) $w['id']) as $db) {
        $versuch('PostgreSQL ' . $db['name'], static fn () => is_file($ordner . '/postgres/' . $db['name'] . '.sql')
            ? Sernuvio\Core\Postgres::recreate($db, $ordner . '/postgres/' . $db['name'] . '.sql') : throw new RuntimeException('Der Abzug fehlt.'));
    }
}

foreach ($webseiten as $w) {
    $isoliert = SiteIsolation::enabled($w);
    if (is_dir('/var/lib/sernuvio/managed-sqlite/' . SiteIsolation::account($w))) {
        $versuch('SQLite ' . $w['domain'], static fn () => (new SiteIsolation())->run($w, 'sqlite-prepare', ['isolated' => $isoliert, 'prepare_only' => true]));
    }
    if ($isoliert) {
        $versuch('Isolation ' . $w['domain'], static fn () => (new SiteIsolation())->run($w, 'prepare', ['version' => (string) $w['php_version']]));
    } elseif (FpmPool::enabled($w)) {
        $versuch('PHP-Pool ' . $w['domain'], static function () use ($w): void {
            $grund = FpmPool::apply($w);
            $grund === null || throw new RuntimeException($grund);
        });
    }
}

// Welche Zertifikate es gibt, steht in Statusdateien, die der Helfer bei jedem Lauf neu schreibt
$versuch('Zertifikate', static function (): void {
    $r = ProcessRunner::run(['sudo', '-n', '/usr/local/sbin/sernuvio-cert'], null, ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 120);
    $r['code'] === 0 || throw new RuntimeException(trim($r['output']));
});
$versuch('Webserver', static function (): void {
    $ergebnis = VhostManager::rewriteAll();
    $ergebnis['ok'] || throw new RuntimeException($ergebnis['output']);
});
if ((new MailRepository())->domains() !== []) {
    $versuch('Mail', static fn () => MailManager::sync());
}
if (FtpAccounts::ready()) {
    $versuch('FTP-Zugänge', static fn () => FtpAccounts::sync());
} elseif (FtpAccounts::count() > 0) {
    echo "OFFEN FTP: Es gibt Zugänge, aber FTP ist hier nicht eingerichtet. Das geht im Panel unter „Zugänge“.\n";
}
exit($fehler === 0 ? 0 : 1);
