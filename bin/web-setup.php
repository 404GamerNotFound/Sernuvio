<?php
declare(strict_types=1);

/**
 * Ersteinrichtung im Browser. Wird von `sudo ./install.sh --web` gestartet:
 *
 *   php bin/web-setup.php <Arbeitsordner> <Port> [Minuten]
 *
 * Der Arbeitsordner (root, 0700) enthält cert.pem, key.pem und code. Ohne den
 * Autoloader aus vendor/: den gibt es vor der Einrichtung unter Umständen nicht.
 */

use Sernuvio\Core\App;
use Sernuvio\Core\SetupServer;
use Sernuvio\Core\Translator;

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    $datei = $root . '/src/' . strtr(substr($class, 9), '\\', '/') . '.php';
    if (str_starts_with($class, 'Sernuvio\\') && is_file($datei)) {
        require $datei;
    }
});
require $root . '/src/Core/helpers.php';

/** Ohne die posix-Erweiterung (auf RHEL ein eigenes Paket) genügt der Besitzer einer neuen Datei. */
function getmyuid_real(): int
{
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    $datei = tmpfile();

    return $datei === false ? -1 : (int) fstat($datei)['uid'];
}

$ordner = rtrim((string) ($argv[1] ?? ''), '/');
$port = (int) ($argv[2] ?? 0);
$stat = $ordner === '' ? false : @lstat($ordner);
if ($port < 1 || $port > 65535 || $stat === false || ($stat['mode'] & 0170777) !== 0040700 || $stat['uid'] !== getmyuid_real()) {
    fwrite(STDERR, Translator::cli('Please use sudo ./install.sh --web.', 'Bitte sudo ./install.sh --web benutzen.') . "\n");
    exit(1);
}

App::boot($root);
umask(0077);
try {
    (new SetupServer($root, $ordner, trim((string) file_get_contents($ordner . '/code')), SetupServer::facts($port), max(1, (int) ($argv[3] ?? 60))))->run($port);
} catch (Throwable $fehler) {
    fwrite(STDERR, $fehler->getMessage() . "\n");
    exit(1);
}
