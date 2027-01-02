<?php
declare(strict_types=1);

/**
 * Startet das echte Panel für die Oberflächentests: auf der Bühne der Demo (erfundene Daten, ohne Netz und Programme),
 * aber mit echter Anmeldung, echten Formularen und eigener Datenbank. Nur auf 127.0.0.1, am Ende ist alles wieder weg.
 *
 *   php tests/ui/server.php 8141
 */
if (PHP_SAPI !== 'cli' || preg_match('/^\d{4,5}$/D', $argv[1] ?? '') !== 1) {
    exit(2);
}
$project = dirname(__DIR__, 2);
require $project . '/resources/demo/stage/build.php';
$stage = (new DemoBuild($project, '', '0'))->stand('de');
$aufraeumen = static function () use ($stage): void {
    $alle = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($alle as $datei) {
        $datei->isDir() && !$datei->isLink() ? @rmdir($datei->getPathname()) : @unlink($datei->getPathname());
    }
    @rmdir($stage);
};
copy(__DIR__ . '/router.php', $stage . '/app/router.php');
$db = new PDO('sqlite:' . $stage . '/app/storage/de.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$hash = password_hash('oberflaeche-test', PASSWORD_BCRYPT, ['cost' => 4]);
$db->prepare('UPDATE users SET password_hash = ?')->execute([$hash]);
// Nur ein Konto (Nummer 3) fragt nach dem zweiten Faktor
$db->exec('UPDATE users SET totp_secret = NULL WHERE id <> 3');
$db->exec("DELETE FROM panel_settings WHERE name = 'require_admin_2fa'");
$db = null;
posix_setpgid(0, 0);
$server = proc_open([...DemoBuild::php($stage), '-S', '127.0.0.1:' . $argv[1], '-t', $stage . '/app/public', $stage . '/app/router.php'], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], STDERR], $pipes, $stage . '/app',
    ['LANG' => 'C.UTF-8', 'TMPDIR' => $stage . '/app/storage/tmp', 'PHP_CLI_SERVER_WORKERS' => '6', 'PATH' => $stage . '/usr/bin']);
$schluss = false;
// php -S lässt seine Arbeiter stehen; in einer eigenen Gruppe lassen sich alle beenden
pcntl_async_signals(true);
foreach ([SIGTERM, SIGINT, SIGHUP] as $signal) {
    pcntl_signal($signal, static function () use (&$schluss): void { $schluss = true; });
}
while (!$schluss && proc_get_status($server)['running']) {
    usleep(200000);
}
pcntl_signal(SIGTERM, SIG_IGN);
posix_kill(0, SIGTERM);
proc_close($server);
usleep(300000);
$aufraeumen();
