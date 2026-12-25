<?php
declare(strict_types=1);

/**
 * Lizenz von der Kommandozeile, dasselbe wie Einstellungen → Lizenz.
 * Unter dem Konto der Oberfläche aufrufen, etwa: sudo -u sernuvio php bin/license.php
 *
 *   php bin/license.php                 Stand zeigen
 *   php bin/license.php --activate KEY  Schlüssel eintragen
 *   php bin/license.php --check         jetzt nachfragen
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\License;

if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    // Als root angelegte Dateien in storage/ könnte die Oberfläche nicht mehr schreiben
    fwrite(STDERR, "Bitte unter dem Konto der Oberfläche: sudo -u sernuvio php bin/license.php\n");
    exit(1);
}
App::init(dirname(__DIR__));
$fehler = match ($argv[1] ?? '') {
    '--activate' => License::activate($argv[2] ?? ''),
    '--check' => License::refresh(),
    default => '',
};
if ($fehler !== '') {
    fwrite(STDERR, $fehler . "\n");
    exit(1);
}
$s = License::state();
echo t('license.type.' . $s['type']), $s['key_hint'] === '' ? '' : ' · ' . $s['key_hint'], $s['until'] > 0 ? ' · ' . date('d.m.Y', $s['until']) : '', "\n";
exit($s['usable'] ? 0 : 2);
