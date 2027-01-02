<?php
declare(strict_types=1);

/**
 * Sicherheitsprüfungen gegen eine Kopie des Panels mit eigener Datenbank: php tests/security.php
 *
 * Nachgestellt wird, was der Code einer Webseite tun könnte: Ordner und Dateien gegen Verknüpfungen
 * tauschen, die in das Panel zeigen. Ändert nichts am Projekt und braucht keine Sonderrechte.
 */

$projekt = dirname(__DIR__);
$tmp = (string) realpath(sys_get_temp_dir()) . '/sernuvio-security.' . bin2hex(random_bytes(4));
$panel = $tmp . '/panel';
$vhosts = $tmp . '/srv/www/vhosts';
mkdir($panel, 0755, true);
mkdir($vhosts . '/example.com/httpdocs', 0755, true);
foreach (['src', 'lang', 'config', 'database', 'resources', 'bin', 'templates', 'vendor'] as $teil) {
    exec('cp -R ' . escapeshellarg($projekt . '/' . $teil) . ' ' . escapeshellarg($panel . '/' . $teil), $aus, $code);
    $code === 0 || exit("Kopie von $teil gescheitert.\n");
}
mkdir($panel . '/storage');
register_shutdown_function(static fn () => exec('rm -rf ' . escapeshellarg($tmp)));

putenv('SERNUVIO_SECRET=' . str_repeat('t', 40));
putenv('SERNUVIO_VHOST_ROOT=' . $vhosts);
require $panel . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\Billing;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\Database;
use Sernuvio\Core\DomainProof;
use Sernuvio\Core\FileManager;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\Migrator;
use Sernuvio\Core\PasswordReset;
use Sernuvio\Core\SafeFiles;
use Sernuvio\Core\WebsiteRemoval;
use Sernuvio\Core\WebsiteRename;
use Sernuvio\Payments\PaymentEvent;
use Sernuvio\Repositories\ApiTokenRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\InvoiceRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;

App::init($panel);
(new Migrator($panel . '/database/migrations'))->run();
App::init($panel);

$gut = 0;
$fehler = [];
function pruefe(string $name, callable $test): void
{
    global $gut, $fehler;
    $wo = getcwd();
    try {
        $test();
        $gut++;
    } catch (Throwable $e) {
        $fehler[] = $name . ': ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')';
    }
    if (getcwd() !== $wo) {
        $fehler[] = $name . ': Arbeitsverzeichnis nicht zurückgesetzt';
        chdir((string) $wo);
    }
}
function wahr(bool $ist, string $was): void
{
    $ist || throw new RuntimeException($was);
}
function gleich(mixed $soll, mixed $ist, string $was = ''): void
{
    $soll === $ist || throw new RuntimeException($was . ' — erwartet ' . var_export($soll, true) . ', bekommen ' . var_export($ist, true));
}
function wirft(callable $tun, string $was): void
{
    try {
        $tun();
    } catch (RuntimeException) {
        return;
    }
    throw new RuntimeException($was);
}

$root = $vhosts . '/example.com/httpdocs';
$geheim = $panel . '/storage/geheim.txt';
file_put_contents($geheim, 'GEHEIM');
$id = (new WebsiteRepository())->create('Beispiel', 'example.com', $root);
$website = (new WebsiteRepository())->find($id);

pruefe('Dokumentenverzeichnis zeigt in das Panel', static function () use ($vhosts, $panel): void {
    symlink($panel . '/storage', $vhosts . '/boese');
    wirft(static fn () => SafeFiles::root($vhosts . '/boese'), 'Verknüpfung in den storage angenommen');
    wirft(static fn () => SafeFiles::root(dirname($panel)), 'Ordner über dem Panel angenommen');
});

pruefe('Dateimanager folgt keiner Verknüpfung nach außen', static function () use ($root, $panel, $geheim): void {
    symlink($panel . '/storage', $root . '/raus');
    symlink($geheim, $root . '/datei.txt');
    $files = new FileManager($root);
    wirft(static fn () => $files->read('raus/geheim.txt'), 'Lesen über Ordner');
    wirft(static fn () => $files->read('datei.txt'), 'Lesen über Datei');
    try {
        $files->write('datei.txt', 'X');
    } catch (RuntimeException) {
    }
    wirft(static fn () => $files->write('raus/geheim.txt', 'X'), 'Schreiben über Ordner');
    wirft(static fn () => $files->createFile('raus', 'neu.txt', 'X'), 'Anlegen über Ordner');
    gleich('GEHEIM', file_get_contents($geheim), 'Ziel unverändert');
    $files->delete('raus');
    wahr(is_file($geheim) && !is_link($root . '/raus'), 'Löschen trifft nur die Verknüpfung');
    @unlink($root . '/datei.txt');
});

pruefe('Dateimanager: fremde Datei in beschreibbarem Ordner', static function () use ($root): void {
    $files = new FileManager($root);
    file_put_contents($root . '/nurlesen.html', 'alt');
    chmod($root . '/nurlesen.html', 0444);
    wahr($files->canWrite('nurlesen.html'), 'ersetzbar');
    $files->write('nurlesen.html', 'neu');
    clearstatcache();
    gleich('neu', file_get_contents($root . '/nurlesen.html'));
    gleich(0664, fileperms($root . '/nurlesen.html') & 0777, 'Rechte bleiben, dazu die Gruppe');
    mkdir($root . '/zu');
    file_put_contents($root . '/zu/a.html', 'alt');
    chmod($root . '/zu/a.html', 0444);
    chmod($root . '/zu', 0555);
    gleich(false, $files->canWrite('zu/a.html'), 'Ordner zu');
    wirft(static fn () => $files->write('zu/a.html', 'neu'), 'Ordner zu');
    gleich('alt', file_get_contents($root . '/zu/a.html'));
    chmod($root . '/zu', 0755);
    $files->delete('zu');
    $files->delete('nurlesen.html');
});

pruefe('Schreibrechte setzen lässt Privates in Ruhe', static function () use ($projekt, $tmp, $geheim): void {
    $ort = $tmp . '/rechte';
    mkdir($ort . '/bilder', 0755, true);
    mkdir($ort . '/keys', 0700);
    foreach (['bilder/a.html' => 0644, 'privat.key' => 0600, 'keys/id' => 0644] as $name => $rechte) {
        file_put_contents($ort . '/' . $name, 'x');
        chmod($ort . '/' . $name, $rechte);
    }
    symlink($geheim, $ort . '/link');
    $vorher = fileperms($geheim);
    file_put_contents($tmp . '/rechte.php', '<?php umask(0); define("SERNUVIO_SITETOOL_TEST", true); require ' . var_export($projekt . '/deploy/sernuvio-sitetool', true)
        . '; chdir($argv[1]); echo json_encode(openForGroup("."));');
    $aus = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/rechte.php') . ' ' . escapeshellarg($ort));
    clearstatcache();
    $ist = static fn (string $n): string => decoct(fileperms($ort . '/' . $n) & 0777);
    gleich(['775', '664', '600', '700'], [$ist('bilder'), $ist('bilder/a.html'), $ist('privat.key'), $ist('keys')], $aus);
    gleich($vorher, fileperms($geheim), 'Verknüpfung nicht verfolgt');
    gleich(['changed' => 3, 'left' => 0, 'example' => ''], \Sernuvio\Core\FileAccess::parse(0, 'x' . "\n" . '@@SERNUVIO-RESULT@@ {"access":' . substr($aus, (int) strpos($aus, '{')) . "}\n"));
});

pruefe('Anmeldung mit Benutzername', static function (): void {
    $users = new UserRepository();
    $a = $users->create('name-a@example.com', 'A', 'x', 'user');
    $b = $users->create('name-b@example.com', 'B', 'x', 'user');
    wahr($users->updateUsername($a, 'tony.b'), 'setzen');
    gleich(false, $users->updateUsername($b, 'tony.b'), 'doppelt');
    gleich([$a, $a, $b], array_map(static fn (string $l): int => (int) ($users->findByLogin($l)['id'] ?? 0), ['Tony.B', 'name-a@example.com', 'NAME-B@example.com']));
    gleich([null, null], [$users->findByLogin(''), $users->findByLogin('niemand')]);
    gleich(['', 'account.username_invalid', 'account.username_invalid'], array_map(UserRepository::usernameProblem(...), ['ab1', 'a@b.de', 'ab']));
    $users->updateUsername($a, '');
    gleich(null, $users->findByLogin('tony.b'), 'weg');
    wahr($users->updateUsername($b, 'tony.b'), 'wieder frei');
    $users->delete($a);
    $users->delete($b);
});

pruefe('ZIP: packen und entpacken bleiben in der Webseite', static function () use ($root, $panel, $geheim, $tmp): void {
    $files = new FileManager($root);
    mkdir($root . '/shop/leer', 0755, true);
    file_put_contents($root . '/shop/größe.txt', str_repeat("Zeile\n", 60000));
    file_put_contents($root . '/shop/leer.bin', '');
    symlink($geheim, $root . '/shop/verweis');
    symlink($panel . '/storage', $root . '/shop/ordner');
    $paket = $files->archive()->pack('shop');
    gleich('shop.zip', $paket['name']);
    file_put_contents($tmp . '/shop.zip', $paket['handle']);
    gleich(filesize($tmp . '/shop.zip'), $paket['size']);
    $zip = new ZipArchive();
    gleich(true, $zip->open($tmp . '/shop.zip', ZipArchive::CHECKCONS), 'lesbar und in sich stimmig');
    $namen = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $namen[] = $zip->getNameIndex($i);
    }
    sort($namen);
    gleich(['shop/', 'shop/größe.txt', 'shop/leer.bin', 'shop/leer/'], $namen, 'ohne Verknüpfungen');
    gleich(str_repeat("Zeile\n", 60000), $zip->getFromName('shop/größe.txt'));
    $zip->close();

    // Wieder hinein: erst nicht über Vorhandenes, dann auf Wunsch
    copy($tmp . '/shop.zip', $root . '/shop.zip');
    file_put_contents($root . '/shop/größe.txt', 'neuer');
    wirft(static fn () => $files->archive()->extract('shop.zip', false), 'Vorhandenes überschrieben');
    gleich('neuer', file_get_contents($root . '/shop/größe.txt'));
    gleich(['files' => 2, 'skipped' => 0], $files->archive()->extract('shop.zip', true));
    gleich(360000, filesize($root . '/shop/größe.txt'));

    $bauen = static function (callable $tun) use ($root): void {
        @unlink($root . '/x.zip');
        $z = new ZipArchive();
        $z->open($root . '/x.zip', ZipArchive::CREATE);
        $tun($z);
        $z->close();
    };
    $bauen(static fn (ZipArchive $z) => $z->addFromString('../raus.txt', 'x'));
    wirft(static fn () => $files->archive()->extract('x.zip', true), 'Pfad nach oben');
    wahr(!is_file(dirname($root) . '/raus.txt'), 'nichts außerhalb');
    // In einen Ordner, der eine Verknüpfung in das Panel ist
    $bauen(static fn (ZipArchive $z) => $z->addFromString('shop/ordner/geheim.txt', 'x'));
    wirft(static fn () => $files->archive()->extract('x.zip', true), 'durch eine Verknüpfung');
    // Eine Verknüpfung als Ziel wird ersetzt, nicht verfolgt; Verknüpfungen im Archiv bleiben draußen
    $bauen(static function (ZipArchive $z): void {
        $z->addFromString('shop/verweis', 'eigen');
        $z->addFromString('link', '/etc/passwd');
        $z->setExternalAttributesName('link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $z->addFromString('.user.ini', 'memory_limit=9G');
        $z->addFromString('__MACOSX/._x', 'x');
    });
    gleich(['files' => 1, 'skipped' => 2], $files->archive()->extract('x.zip', true));
    gleich('GEHEIM', file_get_contents($geheim));
    wahr(!is_link($root . '/shop/verweis') && !file_exists($root . '/link') && !file_exists($root . '/.user.ini') && !file_exists($root . '/__MACOSX'), 'ausgelassen');
    $bauen(static fn (ZipArchive $z) => $z->addFromString('shop', 'Datei statt Ordner'));
    wirft(static fn () => $files->archive()->extract('x.zip', true), 'Ordner durch Datei ersetzt');
    $bauen(static function (ZipArchive $z): void {
        $z->addFromString('g.txt', 'x');
        $z->setPassword('a');
        $z->setEncryptionName('g.txt', ZipArchive::EM_AES_256);
    });
    wirft(static fn () => $files->archive()->extract('x.zip', true), 'mit Kennwort');
    // Eine Datei, die größer wird, als das Archiv behauptet
    $bauen(static fn (ZipArchive $z) => $z->addFromString('bombe.txt', str_repeat('A', 100000)));
    $roh = (string) file_get_contents($root . '/x.zip');
    file_put_contents($root . '/x.zip', str_replace(pack('V', 100000), pack('V', 10), $roh));
    wirft(static fn () => $files->archive()->extract('x.zip', true), 'falsche Größe');
    wahr(!file_exists($root . '/bombe.txt'), 'keine Reste');
    file_put_contents($root . '/x.zip', 'kein zip');
    wirft(static fn () => $files->archive()->inspect('x.zip'), 'kein ZIP');
    gleich([], glob($panel . '/storage/tmp/zip-*'), 'Arbeitsdateien aufgeräumt');
    foreach (['x.zip', 'shop.zip'] as $weg) {
        unlink($root . '/' . $weg);
    }
    $files->delete('shop');
});

pruefe('HTTPS von selbst', static function () use ($id): void {
    $repo = new WebsiteRepository();
    $auto = Sernuvio\Core\AutoCertificate::class;
    $jetzt = 1800000000;
    gleich([], $repo->autoSslDue($jetzt, 5), 'fremd verwaltete Webseite bleibt unberührt');
    $repo->setVhostManaged($id, true);
    gleich([$id], array_map(static fn (array $w): int => (int) $w['id'], $repo->autoSslDue($jetzt, 5)), 'neue Webseite steht an');
    $repo->autoSslResult($id, $jetzt + 300, 1, 'dns|example.com|');
    gleich([], $repo->autoSslDue($jetzt, 5), 'wartet');
    gleich(1, count($repo->autoSslDue($jetzt + 300, 5)));
    $repo->setAutoSsl($id, false);
    gleich([], $repo->autoSslDue($jetzt + 9999, 5), 'ausgeschaltet');
    $repo->setAutoSsl($id, true);
    gleich('', $repo->find($id)['auto_ssl_note']);
    gleich([300, 600, 21600], [$auto::delay(1, false), $auto::delay(2, false), $auto::delay(30, false)]);
    gleich([3600, 7200, 86400], [$auto::delay(1, true), $auto::delay(2, true), $auto::delay(30, true)]);
    gleich('elsewhere|www.example.com|192.0.2.1', $auto::reason([['status' => 'ok_redirect', 'host' => 'example.com', 'address' => '192.0.2.1'],
        ['status' => 'http', 'host' => 'www.example.com', 'address' => '192.0.2.1']]));
    wahr(str_contains($auto::describe('dns|example.com|'), 'example.com') && $auto::describe('') === '' && str_ends_with($auto::describe('setup|a|b'), 'a|b'), 'Texte');
    $repo->setVhostManaged($id, false);
});

pruefe('SSL-Reiter: Zertifikat bereit ist nicht HTTPS aktiv', static function (): void {
    $site = ['id' => 27, 'domain' => 'example.com', 'vhost_managed' => 1, 'ssl_enabled' => 0,
        'status' => 'active', 'auto_ssl' => 0, 'auto_ssl_note' => '', 'auto_ssl_next' => 0];
    $cert = ['state' => 'valid', 'domains' => ['example.com'], 'expires_at' => '2027-03-30',
        'days_left' => 88, 'issuer' => 'YE1', 'source' => 'letsencrypt'];
    $rendern = static fn (array $site, array $cert, array $extra = []): string => \Sernuvio\Core\View::partial('ssl/panel', $extra + [
        'website' => $site, 'cert' => $cert, 'covers' => true, 'needed' => ['example.com'],
        'jobs' => [], 'busy' => false, 'rootAllowed' => true, 'httpChecks' => [],
        'vhostReady' => true, 'documentRootExists' => true,
    ]);
    $aktion = 'action="/websites/27/ssl/activate"';
    $hinweis = e(t('cert.https_pending_title'));
    $html = $rendern($site, $cert);
    gleich(1, substr_count($html, $aktion), 'genau ein Aktivierungsknopf');
    wahr(str_contains($html, $hinweis) && str_contains($html, e(t('cert.https_off'))), 'Zertifikat und HTTPS sind getrennte Zustände');
    wahr(strpos($html, $aktion) < strpos($html, 'action="/websites/27/ssl/request"'), 'Aktivieren ist vor erneutem Anfordern sichtbar');
    wahr(str_contains($html, e(t('autossl.hint_off'))), 'Automatik aus wird korrekt erklärt');
    $html = $rendern(array_replace($site, ['auto_ssl' => 1]), $cert);
    wahr(str_contains($html, e(t('cert.https_pending_auto'))), 'Automatik an wird erklärt');
    $html = $rendern(array_replace($site, ['ssl_enabled' => 1]), $cert);
    wahr(!str_contains($html, $aktion) && !str_contains($html, $hinweis) && str_contains($html, e(t('cert.https_on'))), 'HTTPS aktiv');
    foreach (['expired', 'none'] as $state) {
        wahr(!str_contains($rendern($site, array_replace($cert, ['state' => $state])), $aktion), 'kein Aktivieren bei ' . $state);
    }
    wahr(!str_contains($rendern($site, $cert, ['covers' => false]), $aktion), 'Zertifikat deckt nicht alle Namen ab');
    wahr(!str_contains($rendern(array_replace($site, ['vhost_managed' => 0]), $cert), $aktion), 'externe Webserver-Konfiguration');
    $html = $rendern($site, $cert, ['actionBase' => '/websites/27/hosting/ssl']);
    wahr(str_contains($html, 'action="/websites/27/hosting/ssl/activate"') && !str_contains($html, $aktion), 'gleicher Ablauf auf dem Hosting-Knoten');
    $html = $rendern($site, $cert, ['busy' => true]);
    wahr(str_contains($html, 'data-sv-poll="5"'), 'laufender Auftrag aktualisiert sich');
    wahr((bool) preg_match('~action="/websites/27/ssl/activate">.*?<button[^>]+disabled~s', $html), 'kein paralleles Aktivieren während eines Auftrags');
});

pruefe('Warnungen an Kunden', static function () use ($tmp, $id): void {
    // Ein Mailserver, der annimmt und aufschreibt
    file_put_contents($tmp . '/smtp.php', <<<'S'
        <?php $s = stream_socket_server('tcp://127.0.0.1:0'); file_put_contents($argv[1] . '.port', stream_socket_get_name($s, false));
        while ($c = @stream_socket_accept($s, 20)) { fwrite($c, "220 x\r\n"); $d = false; $m = '';
            while (($z = fgets($c)) !== false) { if ($d) { if ($z === ".\r\n") { $d = false; file_put_contents($argv[1], $m . "\n=====\n", FILE_APPEND); $m = ''; fwrite($c, "250 ok\r\n"); } else { $m .= $z; } continue; }
                $m .= stripos($z, 'RCPT') === 0 ? $z : ''; if (stripos($z, 'DATA') === 0) { $d = true; fwrite($c, "354 x\r\n"); } elseif (stripos($z, 'QUIT') === 0) { fwrite($c, "221 x\r\n"); break; } else { fwrite($c, "250 ok\r\n"); } } fclose($c); }
        S);
    $post = $tmp . '/post';
    $server = proc_open([PHP_BINARY, $tmp . '/smtp.php', $post], [], $rohre);
    for ($i = 0; $i < 50 && !is_file($post . '.port'); $i++) {
        usleep(100000);
    }
    $lies = static function () use ($post): array {
        $aus = array_filter(explode("\n=====\n", (string) @file_get_contents($post)));
        @unlink($post);

        return array_values(array_map(static fn (string $m): string => $m . base64_decode(preg_replace('/\s+/', '', (string) strstr($m, "\r\n\r\n"))), $aus));
    };
    $n = Sernuvio\Core\CustomerNotices::class;
    $db = Database::connection();
    gleich([0, -1, 1, 1, 2], array_map(static fn (float $p): int => $n::stage($p, 80), [69.9, 70.0, 80.0, 99.9, 100.0]));
    wahr(!$n::isEnabled(), 'ohne Versandserver aus');
    (new Sernuvio\Core\NotificationManager())->save(['enabled' => false, 'smtp_host' => '127.0.0.1', 'smtp_port' => (int) substr((string) strrchr((string) file_get_contents($post . '.port'), ':'), 1),
        'smtp_encryption' => 'none', 'smtp_user' => '', 'smtp_password' => '', 'from_address' => 'panel@example.com', 'to_address' => 'chef@example.com',
        'cpu_percent' => 90, 'memory_percent' => 90, 'disk_percent' => 90, 'notify_failed_tasks' => false, 'webhook_url' => '']);
    $users = new UserRepository();
    $kunde = $users->create('kunde@example.com', 'Kim', password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), 'user');
    $users->rememberLocale($kunde, 'en');
    $db->exec("UPDATE websites SET owner_id = $kunde, quota_disk_mb = 10 WHERE id = $id");
    $belegt = static fn (int $mb) => (new Sernuvio\Repositories\UsageRepository())->store($id, ['disk_bytes' => $mb * 1048576, 'disk_files' => 1, 'db_bytes' => 0, 'backup_bytes' => 0, 'measured_at' => date('Y-m-d H:i:s')]);
    $belegt(5);
    $n::run();
    gleich([], $lies(), 'nichts zu melden');
    $belegt(9);
    $n::run();
    $mails = $lies();
    gleich(1, count($mails));
    wahr(str_contains($mails[0], 'kunde@example.com') && str_contains($mails[0], 'Hello Kim') && str_contains($mails[0], 'example.com uses') && str_contains($mails[0], '90%'), $mails[0]);
    $n::run();
    gleich([], $lies(), 'nicht zweimal');
    $eigene = array_values(array_filter((new WebsiteRepository())->all(), static fn (array $w): bool => (int) $w['id'] === $id));
    gleich(1, count($n::current($kunde, $eigene)), 'in der Übersicht');
    $belegt(10);
    $n::run();
    wahr(str_contains($lies()[0] ?? '', 'used up'), 'Grenze erreicht');
    $belegt(2);
    $n::run();
    $belegt(9);
    $users->setNotices($kunde, false);
    $n::run();
    gleich([], $lies(), 'abgeschaltet');
    $users->setNotices($kunde, true);
    $n::run();
    gleich(1, count($lies()), 'beginnt von vorn');
    gleich('de', Sernuvio\Core\Translator::locale(), 'Sprache wieder die alte');
    proc_terminate($server);
    $belegt(10);
    $db->exec("UPDATE notification_settings SET smtp_port = 1");
    $n::run();
    gleich(0, (int) $db->query("SELECT active FROM notification_state WHERE alert_key LIKE '%.disk.2'")->fetchColumn(), 'ohne Versand nichts gemerkt');
    $db->exec("UPDATE notification_settings SET smtp_host = ''");
    $db->exec("UPDATE websites SET owner_id = NULL, quota_disk_mb = 0 WHERE id = $id");
    $users->delete($kunde);
});

pruefe('Kunden über die API: Rechte, Sperren, Anmeldelink, Löschen', static function (): void {
    $k = Sernuvio\Core\Customers::class;
    $users = new UserRepository();
    $db = Database::connection();
    $plan = (int) $db->query('SELECT MIN(id) FROM plans')->fetchColumn();
    $neu = static fn (string $mail, string $rolle = 'user'): array => (array) $users->find($users->create($mail, 'N', password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]), $rolle));
    $admin = $neu('chef@example.com', 'admin');
    $haendler = $neu('haendler@example.com');
    (new Sernuvio\Repositories\MemberRepository())->setReseller((int) $haendler['id'], true);
    $haendler = (array) $users->find((int) $haendler['id']);
    $auth = Sernuvio\Core\Auth::class;

    $auth::actAs($admin);
    wirft(static fn () => $k::create('a@example.com', 'A', 'langes-kennwort-1', 'gibt es nicht'), 'unbekanntes Paket');
    wirft(static fn () => $k::create('a@example.com', 'A', 'kurz', $plan), 'kurzes Kennwort');
    $a = $k::create('a@example.com', 'A', 'langes-kennwort-1', $plan);
    gleich($plan, (int) $a['plan_id']);
    $auth::actAs($haendler);
    $b = $k::create('b@example.com', 'B', 'langes-kennwort-1', $plan);
    gleich(null, $k::find((int) $a['id']), 'fremder Kunde');
    gleich(null, $k::find((int) $admin['id']), 'Administrator ist kein Kunde');
    gleich([(int) $b['id']], array_map(static fn (array $u): int => (int) $u['id'], $k::all()));
    $auth::actAs($a);
    gleich(false, $k::mayManage());
    gleich([], $k::all(), 'ein Kunde sieht keine Kunden');

    $auth::actAs($admin);
    $sites = new WebsiteRepository();
    $laeuft = $sites->create('L', 'laeuft.example.net', '/tmp/x');
    $steht = $sites->create('S', 'steht.example.net', '/tmp/x', status: 'suspended');
    $db->exec("UPDATE websites SET owner_id = {$a['id']}, vhost_managed = 0 WHERE id IN ($laeuft, $steht)");
    App::config('url', '') === '' && $_SERVER['HTTPS'] = 'on';
    $_SERVER['HTTP_HOST'] = 'panel.example.com';
    $token = substr((string) strrchr($k::loginLink($a), '='), 1);
    gleich((int) $a['id'], (int) ($k::redeem($token)['id'] ?? 0));
    gleich(null, $k::redeem($token), 'Link gilt nur einmal');
    $offen = substr((string) strrchr($k::loginLink($a), '='), 1);
    $db->exec('UPDATE login_links SET expires_at = 1');
    gleich(null, $k::redeem($offen), 'abgelaufen');
    $offen = substr((string) strrchr($k::loginLink($a), '='), 1);
    unset($_SERVER['HTTPS'], $_SERVER['HTTP_HOST']);

    $k::suspend($a, "Rechnung\noffen");
    $a = (array) $users->find((int) $a['id']);
    gleich('Rechnung offen', $a['suspend_reason']);
    gleich(['suspended', 'suspended'], [$sites->find($laeuft)['status'], $sites->find($steht)['status']]);
    gleich(null, $k::redeem($offen), 'Link eines gesperrten Kontos');
    wirft(static fn () => $k::loginLink($a), 'kein neuer Link');
    wirft(static fn () => $k::createWebsite($a, 'neu.example.net'), 'keine neue Webseite');
    $schluessel = Sernuvio\Core\ApiTokens::generate();
    (new ApiTokenRepository())->create((int) $a['id'], 'x', $schluessel['lookup'], $schluessel['hash'], 'write', null, date('Y-m-d H:i:s'));
    gleich(null, Sernuvio\Core\ApiTokens::authenticate($schluessel['token'], time()), 'API-Schlüssel eines gesperrten Kontos');
    $k::unsuspend($a);
    $a = (array) $users->find((int) $a['id']);
    gleich(['active', 'suspended'], [$sites->find($laeuft)['status'], $sites->find($steht)['status']], 'nur was vorher lief');
    wahr(Sernuvio\Core\ApiTokens::authenticate($schluessel['token'], time()) !== null, 'Schlüssel gilt wieder');

    wirft(static fn () => $k::delete($a, false), 'hat noch Webseiten');
    wirft(static fn () => $k::delete((array) $users->find((int) $haendler['id']), true), 'hat noch Kunden');
    $db->exec("DELETE FROM websites WHERE id IN ($laeuft, $steht)");
    $k::delete($a, false);
    gleich(null, $users->find((int) $a['id']));
    foreach ([$b, $haendler, $admin] as $u) {
        $users->delete((int) $u['id']);
    }
    // Wieder ohne Konto, wie die übrigen Prüfungen
    $auth::logout();
});

pruefe('Kennwort eines Postfachs aus dem Webmail', static function (): void {
    $mail = new Sernuvio\Repositories\MailRepository();
    $manager = Sernuvio\Core\MailManager::class;
    $domain = $mail->addDomain('post.example.com', 's', 'p', '');
    $konto = $mail->addAccount($domain, 'kim', $alt = $manager::hashPassword('altes-Kennwort-1'));
    $aendern = static function (string $wer, string $bisher, string $neu): string {
        try {
            Sernuvio\Core\MailActions::changeOwnPassword($wer, $bisher, $neu);

            return '';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    };
    $falsch = t('mail.password_wrong');
    gleich($falsch, $aendern('kim@post.example.com', 'falsch', 'neues-Kennwort-1'));
    gleich($falsch, $aendern('gibtsnicht@post.example.com', 'altes-Kennwort-1', 'neues-Kennwort-1'), 'verrät keine Postfächer');
    gleich($falsch, $aendern('', '', ''));
    gleich(t('mail.invalid_password', ['min' => $manager::MIN_PASSWORD]), $aendern('kim@post.example.com', 'altes-Kennwort-1', 'kurz'));
    // Ohne Mail-Helfer lässt sich nichts übernehmen: Dann bleibt das alte
    gleich(t('mail.password_not_applied'), $aendern('Kim@post.example.com', 'altes-Kennwort-1', 'neues-Kennwort-1'));
    gleich($alt, $mail->findAccount($konto)['password_hash']);
    for ($i = 0; $i < 5; $i++) {
        $aendern('kim@post.example.com', 'falsch', 'neues-Kennwort-1');
    }
    gleich(t('mail.password_locked'), $aendern('kim@post.example.com', 'altes-Kennwort-1', 'neues-Kennwort-1'), 'gesperrt');
    gleich(0, (int) Database::connection()->query("SELECT COUNT(*) FROM login_attempts WHERE email LIKE 'mailbox:%' AND ip <> ''")->fetchColumn(), 'ohne Adresse gezählt');
    Database::connection()->exec("DELETE FROM login_attempts WHERE email LIKE 'mailbox:%'");
    $mail->deleteDomain($domain);
});

pruefe('shareTree lässt Ziele von Verknüpfungen in Ruhe', static function () use ($root, $geheim): void {
    chmod($geheim, 0600);
    symlink($geheim, $root . '/l');
    Hosting::shareTree($root);
    clearstatcache();
    gleich(0600, fileperms($geheim) & 0777, 'Rechte des Ziels');
    unlink($root . '/l');
});

pruefe('Git: Verknüpfung als Ziel, Klon im storage', static function () use ($tmp, $root, $panel, $website): void {
    $quelle = $tmp . '/quelle';
    $git = 'git -c user.name=t -c user.email=t@example.com -c init.defaultBranch=main ';
    exec("mkdir $quelle && cd $quelle && {$git}init -q && echo eins > a.txt && echo weg > b.txt && ln -s " . escapeshellarg($panel . '/storage')
        . " ziel && {$git}add . && {$git}commit -qm 1 2>&1", $aus, $code);
    gleich(0, $code, 'Repository ' . implode(' ', $aus));
    $manager = new GitManager();
    $dir = $manager->repoDir($website);
    wahr(str_starts_with($dir, $panel . '/storage/git-clones/'), 'Klon liegt bei der Webseite');
    mkdir(dirname($dir), 0750, true);
    exec("git clone -q --bare $quelle " . escapeshellarg($dir) . ' 2>&1');
    $repo = ['id' => 1, 'branch' => 'main', 'target_path' => '', 'last_commit' => '', 'cloned_at' => 'x'];
    $eins = $manager->deploy($repo, $website);
    gleich(0, $eins['code'], $eins['output']);
    gleich("eins\n", file_get_contents($root . '/a.txt'), 'veröffentlicht');

    // Zweiter Stand: b.txt entfällt. Und als Zielordner die Verknüpfung aus dem Repository
    exec("cd $quelle && {$git}rm -q b.txt && {$git}commit -qm 2 && git -C " . escapeshellarg($dir) . " fetch -q $quelle main:main 2>&1");
    $zwei = $manager->deploy(['last_commit' => $eins['commit']] + $repo, $website);
    gleich(0, $zwei['code'], $zwei['output']);
    wahr(!is_file($root . '/b.txt') && is_file($root . '/a.txt'), 'gelöschte Datei entfernt');
    $drei = $manager->deploy(['target_path' => $root . '/ziel'] + $repo, $website);
    wahr($drei['code'] !== 0 && !is_file($panel . '/storage/a.txt'), 'durch die Verknüpfung veröffentlicht');
    unlink($root . '/ziel');
});

pruefe('Git: Ordner, den die Webseite für sich gesperrt hat', static function () use ($tmp, $root, $website): void {
    $quelle = $tmp . '/quelle2';
    $git = 'git -c user.name=t -c user.email=t@example.com -c init.defaultBranch=main ';
    $manager = new GitManager();
    $dir = $manager->repoDir($website);
    $lauf = static function (string $befehl) use ($quelle, $git): void {
        exec("cd $quelle && ($befehl) && {$git}add -A && {$git}commit -qm x 2>&1", $aus, $code);
        gleich(0, $code, implode(' ', $aus));
    };
    $holen = static fn (): string => (string) shell_exec('git -C ' . escapeshellarg($dir) . " fetch -q --force $quelle main:main 2>&1");
    mkdir($quelle);
    exec("cd $quelle && {$git}init -q");
    $lauf('mkdir -p ablage/tief zzz && touch ablage/.gitkeep ablage/tief/x && echo eins > zzz/a.txt');
    $holen();
    $repo = ['id' => 1, 'branch' => 'main', 'target_path' => '', 'last_commit' => '', 'cloned_at' => 'x'];
    $eins = $manager->deploy($repo, $website);
    gleich(0, $eins['code'], $eins['output']);
    file_put_contents($root . '/ablage/schluessel', 'GEHEIM');
    foreach ([0000, 0500] as $modus) {
        chmod($root . '/ablage', $modus);
        try {
            $lauf("echo $modus > zzz/a.txt");
            $holen();
            $zwei = $manager->deploy(['last_commit' => $eins['commit']] + $repo, $website);
            gleich(0, $zwei['code'], $zwei['output']);
            wahr($zwei['commit'] !== '' && $zwei['commit'] !== $eins['commit'], 'neuer Stand gemerkt');
            wahr(str_contains($zwei['output'], 'ablage') && !str_contains($zwei['output'], 'tief'), 'ausgelassener Ordner steht im Protokoll: ' . $zwei['output']);
            gleich("$modus\n", file_get_contents($root . '/zzz/a.txt'), 'der Rest kommt an');
            clearstatcache();
            gleich($modus === 0 ? 0 : 0770, fileperms($root . '/ablage') & 0777, 'nicht betretbar bleibt gesperrt; eigene Ordner bekommt die Gruppe');
        } finally {
            chmod($root . '/ablage', 0700);
        }
    }
    // Ändert sich darin etwas, darf es nicht als veröffentlicht gelten
    chmod($root . '/ablage', 0000);
    try {
        $lauf('echo neu > ablage/neu.txt && echo drei > zzz/a.txt');
        $holen();
        $drei = $manager->deploy(['last_commit' => $zwei['commit']] + $repo, $website);
        wahr($drei['code'] !== 0 && $drei['commit'] === '' && str_contains($drei['output'], t('msg.git_ordner_gesperrt', ['v1' => 'ablage'])), 'gescheitert mit Grund: ' . $drei['output']);
    } finally {
        chmod($root . '/ablage', 0700);
    }
    gleich('GEHEIM', file_get_contents($root . '/ablage/schluessel'), 'Inhalt unberührt');
    $vier = $manager->deploy(['last_commit' => $zwei['commit']] + $repo, $website);
    gleich([0, "neu\n"], [$vier['code'], file_get_contents($root . '/ablage/neu.txt')], 'nach dem Freigeben');
    exec('rm -rf ' . escapeshellarg($root . '/ablage') . ' ' . escapeshellarg($root . '/zzz'));
});

pruefe('Sicherung einspielen folgt keiner Verknüpfung', static function () use ($tmp, $root, $panel, $geheim): void {
    $arbeit = $tmp . '/restore';
    mkdir($arbeit . '/httpdocs/sub', 0755, true);
    file_put_contents($arbeit . '/httpdocs/sub/geheim.txt', 'aus dem Archiv');
    file_put_contents($arbeit . '/httpdocs/neu.txt', 'neu');
    symlink($panel . '/storage', $root . '/sub');
    file_put_contents($root . '/alt.txt', 'alt');
    $restore = new ReflectionMethod(BackupManager::class, 'restoreFiles');
    $meldung = $restore->invoke(new BackupManager(), $arbeit, ['files_dir' => 'httpdocs'], $root, false);
    gleich('GEHEIM', file_get_contents($geheim), 'Ziel unverändert, ' . $meldung);
    gleich('aus dem Archiv', file_get_contents($root . '/sub/geheim.txt'), 'eingespielt');
    wahr(is_file($root . '/alt.txt'), 'Bestand bleibt');
    symlink($panel . '/storage', $root . '/weg');
    $restore->invoke(new BackupManager(), $arbeit, ['files_dir' => 'httpdocs'], $root, true);
    wahr(is_file($geheim) && !is_file($root . '/alt.txt') && is_file($root . '/neu.txt'), 'Leeren bleibt in der Webseite');
});

pruefe('Protokolle: root-eigener Ordner, keine Verknüpfungen', static function () use ($root, $vhosts, $geheim, $website): void {
    gleich('/var/log/sernuvio/example.com', LogManager::dir('example.com'));
    mkdir($vhosts . '/example.com/logs');
    symlink($geheim, $vhosts . '/example.com/logs/access.log');
    gleich('/var/log/sernuvio/example.com/access.log', LogManager::pathFor('example.com', 'access'), 'alter Ort nur ohne Verknüpfung');
    gleich(null, LogManager::open($vhosts . '/example.com/logs/access.log'), 'Verknüpfung geöffnet');
    unlink($vhosts . '/example.com/logs/access.log');
    file_put_contents($vhosts . '/example.com/logs/access.log', "a\n");
    gleich($vhosts . '/example.com/logs/access.log', LogManager::pathFor('example.com', 'access'), 'bis zum Umzug der alte Ort');
});

pruefe('Aufgaben: Auftrag an den Helfer', static function () use ($root, $website): void {
    file_put_contents($root . '/job.php', '<?php');
    $auftrag = json_decode(CronManager::scriptRequest($website, $root . '/job.php', ['--a', 'b'], ['-d', 'memory_limit=64M'], 30), true);
    gleich(['cron-script', 'web', 'job.php', ['--a', 'b'], ['memory_limit' => '64M'], 30],
        [$auftrag['action'], $auftrag['scope'], $auftrag['script'], $auftrag['args'], $auftrag['ini'], $auftrag['timeout']]);
});

pruefe('Aufgaben: der Helfer führt nur Skripte der Webseite aus', static function () use ($projekt, $tmp, $root, $geheim): void {
    file_put_contents($root . '/job.php', '<?php echo getcwd(), "|", ini_get("memory_limit"), "|", implode(",", array_slice($argv, 1)); exit(3);');
    file_put_contents($tmp . '/fremd.php', '<?php echo "fremd";');
    symlink($tmp . '/fremd.php', $root . '/link.php');
    file_put_contents($tmp . '/lauf.php', '<?php define("SERNUVIO_SITETOOL_TEST", true); require ' . var_export($projekt . '/deploy/sernuvio-sitetool', true) . ';
        $l = new Lauf(PHP_BINARY, null, "128M", ' . var_export($root, true) . ', ' . var_export($tmp, true) . ', "example.com", false, null, null);
        $a = ["script" => $argv[1], "args" => ["x", "-y"], "ini" => ["memory_limit" => "64M"], "timeout" => 20];
        exit(cronScript($l, $a));');
    exec(escapeshellarg(PHP_BINARY) . " $tmp/lauf.php job.php 2>&1", $aus, $code);
    gleich(3, $code, implode(' ', $aus));
    wahr(str_contains(implode("\n", $aus), $root . '|64M|x,-y'), 'Ordner, Grenze, Argumente: ' . implode(' ', $aus));
    $aus = [];
    exec(escapeshellarg(PHP_BINARY) . " $tmp/lauf.php link.php 2>&1", $aus, $code);
    wahr($code === 1 && !str_contains(implode('', $aus), 'fremd'), 'Verknüpfung nach außen ausgeführt');
});

pruefe('Aufgaben: Warteschlange', static function () use ($id): void {
    $cron = new CronManager();
    $cron->enqueue(5, $id);
    $cron->enqueue(5, $id);
    $cron->enqueue(6, $id);
    $cron->enqueue(7, 99);
    $liefen = [];
    $cron->work(static function (int $task) use (&$liefen, $cron, $id): void {
        $liefen[] = $task;
        if ($task === 5) {
            $cron->enqueue(8, $id); // kommt während eines Laufs dazu
        }
    });
    sort($liefen);
    gleich([5, 6, 7, 8], $liefen, 'jede einmal');
    gleich(0, $cron->queued());
});

pruefe('Aufgaben: ein ganzer Takt des Planers samt Arbeiter', static function () use ($panel, $root, $id): void {
    file_put_contents($root . '/takt.php', '<?php file_put_contents(__DIR__ . "/takt.txt", "lief");');
    $aufgabe = (new CronRepository())->create($id, 'Takt', 'script', 'takt.php', '', '* * * * *', true);
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($panel . '/bin/scheduler.php') . ' 2>&1', $aus);
    for ($i = 0; $i < 60 && ($stand = (new CronRepository())->find($aufgabe))['last_status'] === ''; $i++) {
        usleep(250000);
    }
    // Der Benutzer der Tests ist nicht der des Webservers: Ohne eingerichteten Helfer muss der Lauf scheitern, nicht ausweichen
    gleich(['failed', null, false], [$stand['last_status'], $stand['running_since'], is_file($root . '/takt.txt')], implode(' ', $aus));
});

pruefe('Abruf: nur öffentliche und eigene Adressen', static function (): void {
    gleich(['8.8.8.8', '192.168.1.5', '10.9.0.1'], CronManager::allowedAddresses(
        ['8.8.8.8', '169.254.169.254', '192.168.1.5', '192.168.1.6', '10.9.0.1'], ['192.168.1.5'], ['10.9.0.0/24']));
});

pruefe('Mail-Domain: Nachweis', static function (): void {
    $marke = DomainProof::token('example.com', 3, 's');
    wahr($marke !== DomainProof::token('example.com', 4, 's'), 'je Konto verschieden');
    $da = static fn (array $mx, array $ns, array $txt): bool => DomainProof::proven($mx, $ns, $txt, 'mail.host.test', ['ns1.host.test.'], $marke);
    wahr(!$da(['10 mx.fremd.test.'], ['ns1.fremd.test.'], ['"v=spf1 -all"']), 'ohne Nachweis angenommen');
    wahr($da(['10 mail.host.test.'], [], []) && $da([], ['NS1.host.test.'], []) && $da([], [], ['"' . $marke . '"']), 'MX, NS oder TXT');
    wahr(!DomainProof::proven(['10 .'], [], [], '', [], $marke), 'ohne Mailnamen zählt kein MX');
});

pruefe('Anmeldesperre: ein eigener Erfolg löscht fremde Fehlversuche nicht', static function (): void {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.5';
    LoginGuard::recordFailure('opfer@example.com');
    LoginGuard::recordFailure('ich@example.com');
    LoginGuard::clear('ich@example.com');
    gleich(1, LoginGuard::recentFailures(3600)['count']);
});

pruefe('Passwort vergessen: nie mit der Adresse aus der Anfrage', static function (): void {
    $_SERVER['HTTP_HOST'] = 'boese.test';
    $_SERVER['HTTPS'] = 'on';
    gleich(false, PasswordReset::available());
});

pruefe('Zurückgesetztes Konto verliert seine API-Schlüssel', static function (): void {
    $user = (new UserRepository())->create('api@example.com', 'A', 'x', 'user');
    $tokens = new ApiTokenRepository();
    $tokens->create($user, 'n', 'abcdefabcdef', str_repeat('a', 64), 'read', null, '2026-01-01 00:00:00');
    $tokens->deleteAll($user);
    gleich([], $tokens->forUser($user));
});

pruefe('Zahlungen: falscher Betrag, doppelte und unbekannte Meldung', static function (): void {
    $user = (new UserRepository())->create('zahler@example.com', 'Z', 'x', 'user');
    $rechnungen = new InvoiceRepository();
    $neu = static function () use ($rechnungen, $user): int {
        $id = $rechnungen->createDraft(['user_id' => $user, 'gross_cents' => 1190, 'net_cents' => 1000, 'vat_cents' => 190], []);
        $rechnungen->issue($id, new DateTimeImmutable(), 'RE-{year}-{number}');

        return $id;
    };
    $ereignis = static fn (string $e, int $r, int $cent, string $w = 'EUR'): PaymentEvent => new PaymentEvent($e, 'stripe', $r, 'settled', $cent, $w);
    $billing = new Billing();
    $a = $neu();
    wahr($billing->applyEvent($ereignis('e1', $a, 1)), 'festgehalten');
    gleich('open', $rechnungen->find($a)['status'], 'ein Cent bezahlt keine Rechnung');
    $billing->applyEvent($ereignis('e2', $a, 1190, 'usd'));
    gleich('open', $rechnungen->find($a)['status'], 'andere Währung');
    wahr($billing->applyEvent($ereignis('e3', $a, 1190, 'eur')), 'richtig');
    gleich('paid', $rechnungen->find($a)['status']);
    gleich(false, $billing->applyEvent($ereignis('e3', $a, 1190)), 'doppelt');
    gleich(3, count($rechnungen->payments($a)));
    gleich(false, $billing->applyEvent($ereignis('e4', 9999, 1190)), 'unbekannt');
    gleich(0, (int) Database::connection()->query("SELECT COUNT(*) FROM payment_events WHERE event_id = 'e4'")->fetchColumn(), 'nicht gemerkt');
});

pruefe('root-Helfer: gemeinsamer Block gleich, Verknüpfungen im Auftragsordner', static function () use ($projekt, $tmp, $geheim): void {
    $block = static function (string $helfer) use ($projekt): string {
        $s = (string) file_get_contents($projekt . '/deploy/' . $helfer);
        $a = strpos($s, '// --- Dateien im Auftragsordner');
        $b = strpos($s, '// --- Ende des gemeinsamen Blocks');
        wahr($a !== false && $b !== false, 'Block fehlt in ' . $helfer);
        // Außerhalb des Blocks schreibt kein Helfer mehr selbst in den Auftragsordner
        wahr(preg_match('/(file_put_contents|touch|chmod|unlink)\(\$(bas|marke|statusDatei)/', substr($s, $b)) !== 1, $helfer . ' schreibt am Block vorbei');

        return substr($s, $a, $b - $a);
    };
    $einer = $block('sernuvio-update');
    gleich($einer, $block('sernuvio-php'), 'sernuvio-php');
    gleich($einer, $block('sernuvio-cert'), 'sernuvio-cert');
    mkdir($tmp . '/jobs');
    file_put_contents($tmp . '/block.php', "<?php\n" . $einer . '
        chdir(' . var_export($tmp . '/jobs', true) . ');
        symlink(' . var_export($geheim, true) . ', "a.log"); jobWrite(getcwd() . "/a.log", "X"); jobWrite(getcwd() . "/a.log", "Y", true);
        symlink(' . var_export($geheim, true) . ', "b.json"); echo json_encode([jobRead(getcwd() . "/b.json"), jobRead(getcwd() . "/a.log")]);');
    gleich([null, 'XY'], json_decode((string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/block.php')), true));
    gleich('GEHEIM', file_get_contents($geheim), 'Ziel unverändert');
});

pruefe('sernuvio-apply: Protokollordner, Leeren, Dokumentenverzeichnis', static function () use ($projekt, $tmp, $geheim): void {
    $hier = $tmp . '/apply';
    mkdir($hier . '/staging', 0755, true);
    mkdir($hier . '/vhosts/tausch.test', 0755, true);
    symlink(dirname($geheim), $hier . '/vhosts/tausch.test/httpdocs');
    $helfer = str_replace("'/var/log/sernuvio'", var_export($hier . '/log', true), (string) file_get_contents($projekt . '/deploy/sernuvio-apply'));
    file_put_contents($hier . '/helfer', $helfer);
    file_put_contents($hier . '/t.php', '<?php define("SERNUVIO_APPLY_TEST", true); require "' . $hier . '/helfer";
        // Ohne root darf der Test nichts an root übereignen; alles andere bleibt sichtbar
        set_error_handler(static fn (int $nr, string $text): bool => str_starts_with($text, "chown(): Operation not permitted"));
        ob_start();
        createLogDirs(["a.conf" => "access_log ' . $hier . '/log/example.com/access.log;"], posix_getegid());
        $log = "' . $hier . '/log/example.com/access.log"; file_put_contents($log, "x");
        symlink("' . $geheim . '", "' . $hier . '/log/example.com/error.log");
        touch("' . $hier . '/staging/clear.access.log.example.com"); touch("' . $hier . '/staging/clear.error.log.example.com");
        $n = clearLogs("' . $hier . '/staging"); clearstatcache();
        $c = ["document_root_base" => "' . $hier . '/vhosts", "document_root_mode" => "2775", "document_root_owner" => "", "document_root_group" => "", "create_index" => true] ;
        $ok = createDocumentRoot("' . $hier . '/vhosts/neu.test/httpdocs", $c);
        $boese = createDocumentRoot("' . $hier . '/vhosts/tausch.test/httpdocs/x", $c);
        ob_end_clean();
        echo json_encode([$n, filesize($log), substr(sprintf("%o", fileperms(dirname($log))), -4), count(scandir("' . $hier . '/staging")), $ok, $boese]);');
    $aus = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($hier . '/t.php') . ' 2>&1');
    $ist = json_decode($aus, true);
    wahr(is_array($ist), $aus);
    gleich([2, 0, '0750', 2], array_slice($ist, 0, 4), $aus);
    wahr(is_file($hier . '/vhosts/neu.test/httpdocs/index.html'), 'Verzeichnis samt Startseite: ' . $aus);
    wahr(!file_exists(dirname($geheim) . '/x'), 'durch die Verknüpfung angelegt: ' . $aus);
    gleich('GEHEIM', file_get_contents($geheim), 'Protokoll-Verknüpfung geleert');
});

pruefe('Webseite löschen: alles weg, Fremdes bleibt', static function () use ($vhosts, $panel, $tmp): void {
    $repo = new WebsiteRepository();
    $db = Database::connection();
    $abgelegt = $panel . '/storage/vhosts';
    $ziel = $tmp . '/sites-enabled';
    @mkdir($abgelegt, 0755, true);
    mkdir($ziel);
    // Der echte Helfer, nur mit Testpfaden und ohne root
    $helfer = $tmp . '/apply.php';
    file_put_contents($helfer, '<?php define("SERNUVIO_APPLY_TEST", 1); require ' . var_export($panel . '/../helfer', true) . ';
        $c = ["staging_dir" => ' . var_export($abgelegt, true) . ', "target_dir" => ' . var_export($ziel, true) . ', "document_root_base" => ' . var_export($vhosts, true) . '];
        $p = purgeSites($c, ' . var_export($tmp . '/log', true) . ', [' . var_export($tmp . '/homes', true) . ']);
        if ($p !== null) { echo implode("\n", $p); exit($p === [] ? 0 : 1); }
        foreach (glob($c["target_dir"] . "/*.conf") as $f) { if (basename($f) !== "andere.conf" && !is_file($c["staging_dir"] . "/" . basename($f))) { unlink($f); } }');
    copy(dirname(__DIR__) . '/deploy/sernuvio-apply', $tmp . '/helfer');
    // Anführungszeichen: Der Pfad zu PHP kann Leerzeichen enthalten
    $befehl = '"' . PHP_BINARY . '" ' . $helfer;
    $einstellungen = $panel . '/config/app.php';
    $alt = (string) file_get_contents($einstellungen);
    file_put_contents($einstellungen, str_replace(["is_executable('/usr/local/sbin/sernuvio-apply')", 'sudo -n /usr/local/sbin/sernuvio-apply', 'sudo -n /usr/local/sbin/sernuvio-cert'], ['true', $befehl, ''], $alt));
    App::init($panel);
    if ((string) App::config('hosting.apply_command') !== $befehl) {
        throw new RuntimeException('apply_command lässt sich nicht setzen');
    }

    $neu = static function (string $domain) use ($repo, $vhosts, $tmp, $abgelegt, $ziel): array {
        $root = "$vhosts/$domain/httpdocs";
        mkdir($root, 0755, true);
        file_put_contents($root . '/index.php', 'x');
        mkdir("$tmp/log/$domain", 0755, true);
        file_put_contents("$tmp/log/$domain/access.log", 'x');
        foreach ([$abgelegt, $ziel] as $dir) {
            file_put_contents("$dir/$domain.conf", "root $root;");
        }
        $id = $repo->create($domain, $domain, $root, vhostManaged: true);

        return (array) $repo->find($id);
    };

    $weg = $neu('weg.example');
    $id = (int) $weg['id'];
    symlink($panel . '/storage', $weg['document_root'] . '/raus');
    file_put_contents($panel . '/storage/bleibt.txt', 'x');
    $home = $tmp . '/homes/' . substr(hash('sha256', (string) realpath($weg['document_root'])), 0, 20);
    mkdir($home, 0755, true);
    $db->prepare("INSERT INTO website_traffic (website_id, day, requests, updated_at) VALUES (?, '2026-12-27', 300, 'x')")->execute([$id]);
    $db->prepare("INSERT INTO analytics_offsets (path, inode, position, updated_at) VALUES (?, 1, 5, 'x')")->execute(['/var/log/sernuvio/weg.example/access.log']);
    $db->prepare("INSERT INTO analytics_offsets (path, inode, position, updated_at) VALUES (?, 1, 5, 'x')")->execute(['/var/log/sernuvio/weg.example.org/access.log']);
    mkdir($panel . '/storage/wordpress-jobs');
    file_put_contents($panel . "/storage/wordpress-jobs/$id.scan.json", '{}');
    file_put_contents($panel . "/storage/wordpress-jobs/{$id}1.scan.json", '{}');
    $rest = WebsiteRemoval::run($weg);
    gleich(false, is_dir("$vhosts/weg.example"), 'Ordner ' . implode(' | ', $rest));
    gleich(false, is_dir("$tmp/log/weg.example"), 'Protokolle');
    gleich(false, is_dir($home), 'Stände der Werkzeuge');
    gleich(false, is_file("$ziel/weg.example.conf"), 'Webserver-Konfiguration');
    gleich(null, $repo->find($id), 'Eintrag');
    gleich('0', (string) $db->query('SELECT COUNT(*) FROM website_traffic WHERE website_id = ' . $id)->fetchColumn(), 'Statistik');
    gleich(['/var/log/sernuvio/weg.example.org/access.log'], $db->query('SELECT path FROM analytics_offsets')->fetchAll(PDO::FETCH_COLUMN), 'Lesemarken');
    gleich([false, true], [is_file($panel . "/storage/wordpress-jobs/$id.scan.json"), is_file($panel . "/storage/wordpress-jobs/{$id}1.scan.json")], 'Aufträge');
    wahr(is_file($panel . '/storage/bleibt.txt'), 'Ziel einer Verknüpfung gelöscht');

    // Liegt eine andere Webseite im Ordner, bleibt er
    $oben = $neu('oben.example');
    $repo->create('innen', 'innen.example', "$vhosts/oben.example/innen", vhostManaged: true);
    gleich(false, WebsiteRemoval::ownsFolder($oben, $repo->all()), 'geteilter Ordner');
    $rest = WebsiteRemoval::run($oben);
    wahr(is_file($oben['document_root'] . '/index.php') && !is_dir("$tmp/log/oben.example"), 'geteilter Ordner gelöscht');
    wahr(str_contains(implode(' ', $rest), $oben['document_root']), 'Hinweis fehlt');

    // Zeigt eine fremde Konfiguration auf den Ordner, bleibt er ebenfalls
    $fremd = $neu('fremd.example');
    file_put_contents("$ziel/andere.conf", "root $vhosts/fremd.example/httpdocs;");
    $rest = WebsiteRemoval::run($fremd);
    wahr(is_file($fremd['document_root'] . '/index.php') && str_contains(implode(' ', $rest), 'andere.conf'), 'fremde Konfiguration: ' . implode(' ', $rest));

    // Der Ordner der Webseite ist eine Verknüpfung: weg ist nur sie
    $link = $neu('link.example');
    exec('rm -rf ' . escapeshellarg("$vhosts/link.example"));
    symlink($panel . '/storage', "$vhosts/link.example");
    WebsiteRemoval::run($link);
    wahr(!is_link("$vhosts/link.example") && is_file($panel . '/storage/bleibt.txt'), 'Verknüpfung verfolgt');

    // Domain ändern: Der Ordner zieht mit, die alte Adresse ist frei, Aufgaben und Zugänge passen
    $alt1 = $neu('alt.example');
    $id = (int) $alt1['id'];
    $db->prepare("INSERT INTO cron_tasks (website_id, name, type, target, schedule, created_at) VALUES (?, 'a', 'url', 'https://alt.example/cron.php?k=1', '0 3 * * *', 'x')")->execute([$id]);
    $db->prepare("INSERT INTO access_credentials (website_id, type, host, port, username, secret_encrypted, managed) VALUES (?, 'ftp', 'h', 21, 'web@alt.example', 'x', 1)")->execute([$id]);
    $hinweise = WebsiteRename::run($alt1, 'Neu.example', true);
    $jetzt = (array) $repo->find($id);
    gleich(['neu.example', 'neu.example', 'alt.example', 'alt.example', "$vhosts/neu.example/httpdocs"],
        [$jetzt['domain'], $jetzt['name'], $jetzt['aliases'], $jetzt['origin_domain'], $jetzt['document_root']], implode(' | ', $hinweise));
    wahr(is_file("$vhosts/neu.example/httpdocs/index.php") && !file_exists("$vhosts/alt.example"), 'Ordner');
    wahr(is_file("$abgelegt/neu.example.conf") && !is_file("$abgelegt/alt.example.conf") && !is_file("$ziel/alt.example.conf"), 'Konfiguration');
    wahr(str_contains((string) file_get_contents("$abgelegt/neu.example.conf"), 'alt.example'), 'alter Name bleibt erreichbar');
    gleich(false, is_dir("$tmp/log/alt.example"), 'alte Protokolle ' . implode(' | ', $hinweise));
    gleich('https://neu.example/cron.php?k=1', $db->query('SELECT target FROM cron_tasks WHERE website_id = ' . $id)->fetchColumn());
    gleich('web@neu.example', $db->query('SELECT username FROM access_credentials WHERE website_id = ' . $id)->fetchColumn());
    wirft(static fn () => WebsiteRename::run($jetzt, 'fremd.example/x', false), 'ungültiger Name');
    mkdir("$vhosts/belegt.example/httpdocs", 0755, true);
    wirft(static fn () => WebsiteRename::run($jetzt, 'belegt.example', false), 'belegter Ordner');
    wahr(is_file("$vhosts/neu.example/httpdocs/index.php"), 'nach Ablehnung unverändert');

    // Klappt das Anwenden nicht, ist nichts passiert
    $steht = $neu('steht.example');
    file_put_contents($helfer, '<?php fwrite(STDERR, "Read-only file system"); exit(1);');
    wirft(static fn () => WebsiteRemoval::run($steht), 'Fehler beim Anwenden übergangen');
    wahr(is_file("$abgelegt/steht.example.conf") && $repo->find((int) $steht['id']) !== null && is_file($steht['document_root'] . '/index.php'), 'halb gelöscht');
    wirft(static fn () => WebsiteRename::run($jetzt, 'dritte.example', false), 'Umbenennen trotz Fehler');
    wahr(is_file("$vhosts/neu.example/httpdocs/index.php") && !file_exists("$vhosts/dritte.example") && is_file("$abgelegt/neu.example.conf")
        && !is_file("$abgelegt/dritte.example.conf") && $repo->find($id)['domain'] === 'neu.example', 'halb umbenannt');
    file_put_contents($einstellungen, $alt);
    App::init($panel);
});

pruefe('Webseite umziehen: Ablauf, Umschalten und Rückweg', static function () use ($vhosts, $panel): void {
    $db = Database::connection();
    $repo = new WebsiteRepository();
    $db->prepare("INSERT INTO sync_servers (name, address, port, host_key) VALUES ('Zweiter', '10.0.0.2', 22, 'x')")->execute();
    $knoten = (int) $db->lastInsertId();
    $id = $repo->create('Umzug', 'umzug.example', $vhosts . '/umzug.example/httpdocs', vhostManaged: true, status: 'suspended');
    mkdir($vhosts . '/umzug.example/httpdocs', 0755, true);
    // Größer als ein Stück und nicht zu verdichten
    file_put_contents($vhosts . '/umzug.example/httpdocs/gross.bin', random_bytes(\Sernuvio\Core\HostedBackups::CHUNK + 5000));
    $moves = new \Sernuvio\Repositories\MoveRepository();
    $moves->put('website_robots', $id, ['mode' => 'managed', 'content' => 'User-agent: *', 'updated_at' => '2026-01-01 00:00:00', 'fremd' => 1, 'id' => 999]);
    wirft(static fn () => \Sernuvio\Core\MovePackage::read('/tmp', '../../etc/passwd', 0), 'fremde Datei im Paket');

    // Das tar von macOS kennt --warning nicht
    $einstellungen = $panel . '/config/app.php';
    $alt = (string) file_get_contents($einstellungen);
    if (PHP_OS_FAMILY === 'Darwin') {
        file_put_contents($panel . '/tar', "#!/bin/bash\nfor a in \"\$@\"; do case \"\$a\" in --warning=*|--) ;; *) b+=(\"\$a\") ;; esac; done\nexec /usr/bin/tar \"\${b[@]}\"\n");
        chmod($panel . '/tar', 0755);
        file_put_contents($einstellungen, str_replace("'tar' => 'tar'", "'tar' => " . var_export($panel . '/tar', true), $alt));
        App::init($panel);
    }

    $rufe = [];
    $dort = \Sernuvio\Core\MovePackage::dir('ziel-im-test');
    $fehlschlag = '';
    \Sernuvio\Core\WebsiteMove::$channel = static function (array $site, string $was, array $i) use (&$rufe, &$fehlschlag, $dort): array {
        $rufe[] = $was;
        if ($was === $fehlschlag) {
            throw new RuntimeException('Absicht');
        }

        return match ($was) {
            'provision' => ['root' => '/var/lib/sernuvio/site-jails/svs_' . str_repeat('a', 20) . '/site', 'php_version' => '8.3'],
            'move-put' => (static function () use ($i, $dort): array {
                \Sernuvio\Core\MovePackage::append($dort, $i['file'], $i['offset'], (string) base64_decode($i['data'], true));

                return [];
            })(),
            'move-files' => ['files' => \Sernuvio\Core\MovePackage::files($dort)],
            'move-state' => ['status' => 'done', 'notes' => ['Hinweis']],
            'move-clean' => (static function () use ($dort): array {
                array_map(unlink(...), glob($dort . '/*') ?: []);

                return [];
            })(),
            default => [],
        };
    };
    $stand = static function () use ($panel, $id, $knoten): void {
        file_put_contents($panel . '/storage/moves/' . $id . '.json', json_encode(['status' => 'running', 'step' => 'check', 'from' => null, 'to' => $knoten, 'started' => time()]));
    };
    try {
        $vorher = $repo->find($id);
        $stand();
        $fehlschlag = 'move-import';
        gleich(false, \Sernuvio\Core\WebsiteMove::run($id));
        gleich($vorher, $repo->find($id), 'Nach einem Fehler bleibt alles beim Alten');
        gleich(['move-clean', 'site-retire'], array_slice($rufe, -2), 'Ziel wird geräumt');
        gleich('Absicht', \Sernuvio\Core\WebsiteMove::state($id)['message'] ?? '');

        $rufe = [];
        $fehlschlag = '';
        $stand();
        wahr(\Sernuvio\Core\WebsiteMove::run($id), (string) (\Sernuvio\Core\WebsiteMove::state($id)['message'] ?? ''));
        gleich(['move-check', 'provision', 'move-put', 'move-put', 'move-put', 'move-files', 'move-import', 'move-state', 'move-clean'], $rufe);
        $jetzt = $repo->find($id);
        gleich([$knoten, 'active', 0, 0, '8.3'], [(int) $jetzt['hosting_server_id'], $jetzt['status'], (int) $jetzt['vhost_managed'], (int) $jetzt['ssl_enabled'], $jetzt['php_version']]);
        gleich([], $moves->rows('website_robots', $id), 'Einstellungen liegen jetzt dort');
        gleich(['Hinweis'], \Sernuvio\Core\WebsiteMove::state($id)['notes']);
        wahr(is_file($vhosts . '/umzug.example/httpdocs/gross.bin'), 'Der alte Stand bleibt bis zum Aufräumen');
    } finally {
        \Sernuvio\Core\WebsiteMove::$channel = null;
        file_put_contents($einstellungen, $alt);
        App::init($panel);
    }
});

pruefe('Mail-Domain und DNS-Zone gehen nicht mit dem Namen an den nächsten Kunden', static function () use ($vhosts): void {
    $konten = new UserRepository();
    $a = $konten->create('a@namen.test', 'A', 'x', 'user');
    $b = $konten->create('b@namen.test', 'B', 'x', 'user');
    $seiten = new WebsiteRepository();
    $namen = new \Sernuvio\Repositories\OwnershipRepository();
    $frage = static fn (string $domain, int $wer): bool => \Sernuvio\Core\CustomerAccess::nameProblem($domain, $wer) === null;
    wahr($frage('frei.test', $b), 'Freier Name');

    $id = $seiten->create('Firma', 'firma.test', $vhosts . '/firma.test/httpdocs');
    Database::connection()->prepare('UPDATE websites SET owner_id = ?, aliases = ? WHERE id = ?')->execute([$a, 'www.firma.test', $id]);
    (new \Sernuvio\Repositories\MailRepository())->addDomain('firma.test', 'sernuvio', '', '');
    $namen->setZoneOwner('firma.test.', 0);
    wahr($frage('shop.firma.test', $a), 'Unterdomain in der Zone der eigenen Webseite');
    wahr(!$frage('shop.firma.test', $b), 'Unterdomain in fremder Zone');
    (new WebsiteRemoval())::forget((array) $seiten->find($id));
    gleich([$a, $a], [$namen->mailOwner('firma.test'), $namen->zoneOwner('firma.test.')], 'Besitzer gemerkt');
    wahr($frage('firma.test', $a) && !$frage('firma.test', $b) && !$frage('neu.firma.test', $b), 'Nur der frühere Besitzer');

    (new \Sernuvio\Repositories\MailRepository())->addDomain('verwaltet.test', 'sernuvio', '', '');
    wahr(!$frage('verwaltet.test', $a), 'Vom Administrator angelegte Mail-Domain');
});

pruefe('Anmeldesperre zählt bei IPv6 das ganze Netz, das Webmail-Kennwort auch von außen', static function (): void {
    gleich(['2001:db8:1:2::/64', '192.0.2.7', '192.0.2.7', ''], array_map(LoginGuard::network(...), ['2001:db8:1:2:a:b:c:d', '192.0.2.7', '::ffff:192.0.2.7', '']));
    $vorher = $_SERVER;
    Database::connection()->exec('DELETE FROM login_attempts');
    for ($i = 0; $i < 20; $i++) {
        $_SERVER['REMOTE_ADDR'] = '2001:db8::' . dechex($i + 1);
        LoginGuard::recordFailure("opfer$i@x.test", true, false);
    }
    wahr(LoginGuard::lockedFor('neu@x.test') !== null, 'Netz nicht gesperrt');
    $_SERVER['REMOTE_ADDR'] = '2001:db8:0:9::1';
    gleich(null, LoginGuard::lockedFor('neu@x.test'));
    Database::connection()->exec('DELETE FROM login_attempts');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
    $_SERVER['SERVER_ADDR'] = '198.51.100.1';
    for ($i = 0; $i < 20; $i++) {
        wirft(static fn () => \Sernuvio\Core\MailActions::changeOwnPassword("p$i@x.test", 'falsch', 'neu'), 'angenommen');
    }
    wahr(LoginGuard::lockedFor('mailbox:p99@x.test') !== null, 'Absender nicht gesperrt');
    $_SERVER['REMOTE_ADDR'] = '198.51.100.1';
    wahr(LoginGuard::fromHere(), 'Eigener Server');
    Database::connection()->exec('DELETE FROM login_attempts');
    $_SERVER = $vorher;
});

pruefe('Zwei-Faktor-Pflicht und unbewiesene Adressen', static function (): void {
    $konten = new UserRepository();
    $admin = $konten->create('chef@zwei.test', 'Chef', 'x', 'admin');
    wahr(!\Sernuvio\Core\Router::lacksSecondFactor($konten->find($admin)), 'Ohne Pflicht');
    \Sernuvio\Core\SecuritySettings::save(['require_admin_2fa' => '1']);
    wahr(\Sernuvio\Core\Router::lacksSecondFactor($konten->find($admin)), 'Mit Pflicht');
    wahr(!\Sernuvio\Core\Router::lacksSecondFactor($konten->find($konten->create('kunde@zwei.test', 'K', 'x', 'user'))), 'Kunden nicht');
    \Sernuvio\Core\SecuritySettings::save(['require_admin_2fa' => '0']);

    $id = $konten->create('alt@zwei.test', 'Alt', 'x', 'user');
    gleich(0, (int) $konten->find($id)['email_unproven']);
    $konten->updateEmail($id, 'fremd@zwei.test');
    gleich(1, (int) $konten->find($id)['email_unproven'], 'Selbst geänderte Adresse');
    $konten->setEmailProven($id, true);
    gleich(0, (int) $konten->find($id)['email_unproven']);
});

pruefe('Neuer Server: Code, Bestätigung, Verbindung, Entfernen', static function () use ($panel): void {
    // Helfer, Netz und Anmeldung nachgebaut; alles andere ist der echte Code
    $GLOBALS['verbund'] = ['auftraege' => [], 'probe' => true, 'antwort' => true];
    eval('function cluster_helper(string $h, array $a): array { $GLOBALS["verbund"]["auftraege"][] = $a; return $a["action"] === "add" ? ["new" => ["address" => "10.213.78.2", "origin" => "https://10.213.78.2:8443",
        "subnet" => "10.213.78.0/24", "hub_address" => "10.213.78.1", "hub_key" => "k", "hub_port" => 51872, "sync_key" => "s"]] : ["active" => true, "port" => 51872, "nodes" => [["address" => "10.213.78.2", "seen" => time()]]]; }
        function cluster_request(): array { if (!$GLOBALS["verbund"]["antwort"]) { throw new RuntimeException("stumm"); } return ["version" => "1.0"]; }
        function cluster_probe(): bool { return $GLOBALS["verbund"]["probe"]; }
        function cluster_login(): array { return ["mode" => "issuer", "origin" => "https://panel.test:8443"]; }');
    $datei = $panel . '/src/Core/ClusterJoin.php';
    $code = strtr((string) file_get_contents($datei), ['RootHelper::call(' => '\cluster_helper(', 'ClusterHosting::request(' => '\cluster_request(', 'WebsiteSync::probe(' => '\cluster_probe(',
        'ClusterLogin::settings()' => '\cluster_login()', 'ClusterLogin::publicKey($login)' => "'oeffentlich'", 'is_executable(self::HELPER)' => 'is_executable(PHP_BINARY)',
        'self::shownPin($url)' => "'sha256//' . str_repeat('A', 43) . '='", 'ClusterLogin::origin(App::baseUrl())' => "'https://panel.test:8443'"]);
    file_put_contents($datei, $code);
    $j = Sernuvio\Core\ClusterJoin::class;
    $repo = new Sernuvio\Repositories\ClusterJoinRepository();
    $id = $j::create('Zwei', 'panel.test');
    $zeile = $j::open()[0];
    wahr(str_starts_with($zeile['command'], 'curl -fsSL https://sernuvio.de/get.sh | sudo bash -s -- --join='), 'Befehl');
    $code = substr((string) strrchr($zeile['command'], '='), 1);
    wahr(preg_match('/^[A-Za-z0-9_-]{80,800}$/D', $code) === 1, 'Form des Codes, wie install.sh sie prüft');
    $c = json_decode((string) base64_decode(strtr($code, '-_', '+/')), true);
    wahr(!str_contains(json_encode($repo->find($id)), $c['s']), 'das Geheimnis steht nicht offen in der Datenbank');

    $key = str_repeat('L', 42) . 'A=';
    $daten = ['name' => 'host<b>', 'key' => $key, 'pin' => 'sha256//' . str_repeat('B', 43) . '=', 'fingerprint' => implode(':', array_fill(0, 32, 'AB')),
        'ssh' => 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . pack('N', 32) . str_repeat('x', 32)), 'panel_port' => 8443, 'version' => '1.0', 'routes' => ['192.0.2.0/24', 'x; id']];
    $ruf = static fn (string $schritt, array $d, ?string $s = null): array => $j::receive(['id' => $id, 'secret' => $s ?? $c['s'], 'step' => $schritt, 'data' => $d], '203.0.113.9');
    wirft(static fn () => $ruf('hello', $daten, str_repeat('0', 40)), 'falsches Geheimnis');
    wirft(static fn () => $j::receive(['id' => str_repeat('f', 16), 'secret' => '', 'step' => 'hello'], ''), 'unbekannte Kennung');
    wirft(static fn () => $ruf('wait', ['key' => $key]), 'Warten ohne Meldung');
    foreach (['key' => "x\nPostUp = id", 'pin' => 'x', 'ssh' => 'x', 'panel_port' => '8443', 'fingerprint' => 'x'] as $feld => $schlecht) {
        wirft(static fn () => $ruf('hello', [$feld => $schlecht] + $daten), $feld);
    }
    gleich('waiting', $ruf('hello', $daten)['state']);
    $zeile = $j::open()[0];
    gleich(['hostb', ['192.0.2.0/24'], '203.0.113.9', ''], [$zeile['data']['host'], $zeile['data']['routes'], $zeile['data']['from'], $zeile['command']]);
    wirft(static fn () => $ruf('hello', ['key' => str_repeat('M', 42) . 'A='] + $daten), 'der Code gehört dem ersten Server');
    gleich(['state' => 'waiting'], $ruf('wait', ['key' => $key]), 'ohne Bestätigung keine Zugangsdaten');
    gleich(['state' => 'waiting'], $ruf('ready', ['key' => $key]), 'ready vor der Bestätigung');
    wirft(static fn () => $j::approve($id, 'x'), 'Adresse');
    gleich(1, count($GLOBALS['verbund']['auftraege']), 'bis hier nur vorbereitet');
    $j::approve($id, '203.0.113.9');
    wirft(static fn () => $j::approve($id, '203.0.113.9'), 'zweimal bestätigen');
    wirft(static fn () => $ruf('hello', ['pin' => 'sha256//' . str_repeat('C', 43) . '='] + $daten), 'Zertifikat nach der Bestätigung getauscht');
    $antwort = $ruf('wait', ['key' => $key]);
    gleich(['approved', '10.213.78.2', 'panel.test', 'https://panel.test:8443', 'oeffentlich'], [$antwort['state'], $antwort['config']['address'], $antwort['config']['hub_endpoint'], $antwort['config']['issuer'], $antwort['config']['public_key']]);
    $GLOBALS['verbund']['antwort'] = false;
    wirft(static fn () => $ruf('ready', ['key' => $key]), 'Panel antwortet nicht');
    gleich(null, $repo->serverIdAt('10.213.78.2'), 'halb aufgenommen gibt es nicht');
    gleich('stumm', $j::open()[0]['error']);
    $GLOBALS['verbund']['antwort'] = true;
    gleich('done', $ruf('ready', ['key' => $key])['state']);
    $nr = (int) $repo->serverIdAt('10.213.78.2');
    gleich(2222, (int) $repo->server($nr)['port']);
    gleich('ok', $j::check($nr)[0]['state']);
    Database::connection()->exec("UPDATE users SET hosting_server_id = $nr WHERE id = (SELECT MIN(id) FROM users)");
    wirft(static fn () => $j::remove($nr), 'Server mit Benutzern');
    Database::connection()->exec('UPDATE users SET hosting_server_id = NULL');
    $GLOBALS['verbund']['antwort'] = false;
    gleich(false, $j::remove($nr), 'auch ein toter Server lässt sich entfernen');
    gleich([null, 'remove'], [$repo->server($nr), end($GLOBALS['verbund']['auftraege'])['action']]);

    $alt = $j::create('Drei', 'panel.test');
    Database::connection()->exec("UPDATE cluster_joins SET expires_at = 1 WHERE id = '$alt'");
    gleich('expired', array_column($j::open(), 'state', 'id')[$alt]);
    wirft(static fn () => $j::receive(['id' => $alt, 'secret' => 'x', 'step' => 'hello'], ''), 'abgelaufen');
});

foreach ($fehler as $zeile) {
    echo '  FEHLER ' . $zeile . "\n";
}
printf("%d Sicherheitsprüfungen, %d fehlgeschlagen\n", $gut + count($fehler), count($fehler));
exit($fehler === [] ? 0 : 1);
