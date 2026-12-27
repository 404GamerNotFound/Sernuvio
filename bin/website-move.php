<?php
declare(strict_types=1);

/**
 * Umzug einer Webseite im Hintergrund (Core\WebsiteMove). Wird von der Oberfläche gestartet.
 *
 *   php bin/website-move.php --site=<id>             Umzug steuern (Hauptserver)
 *   php bin/website-move.php --export|--import=<id>  packen oder auspacken (Hosting-Server)
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\PackageJobs;
use Sernuvio\Core\WebsiteMove;

if (PHP_SAPI !== 'cli' || preg_match('/^--(site|export|import)=(\d{1,9})$/D', $argv[1] ?? '', $m) !== 1) {
    exit(1);
}
App::init(dirname(__DIR__));
set_time_limit(0);
$ok = PackageJobs::asSystem(static fn (): bool => $m[1] === 'site' ? WebsiteMove::run((int) $m[2]) : WebsiteMove::node((int) $m[2], $m[1]));
exit($ok ? 0 : 1);
