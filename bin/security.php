<?php
declare(strict_types=1);

/**
 * Sicherheitseinstellungen von der Kommandozeile. Rettungsanker, wenn man sich
 * über die erlaubten Netze ausgesperrt hat oder keinen zweiten Faktor mehr hat.
 *
 * Aufruf:
 *   php bin/security.php                         zeigt den Stand
 *   php bin/security.php --clear-admin-networks  Administratoren wieder von überall
 *   php bin/security.php --add-admin-network=NETZ
 *   php bin/security.php --no-admin-2fa          Pflicht zur Zwei-Faktor-Anmeldung aus
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\AdminNetworks;
use Sernuvio\Core\App;
use Sernuvio\Core\SecuritySettings;

App::init(dirname(__DIR__));

$geaendert = [];
foreach (array_slice($argv, 1) as $argument) {
    if ($argument === '--clear-admin-networks') {
        $geaendert[SecuritySettings::ADMIN_NETWORKS] = '';
    } elseif ($argument === '--no-admin-2fa') {
        $geaendert[SecuritySettings::REQUIRE_ADMIN_2FA] = '0';
    } elseif (str_starts_with($argument, '--add-admin-network=')) {
        $netz = AdminNetworks::normalize(substr($argument, strlen('--add-admin-network=')));
        if ($netz === null) {
            fwrite(STDERR, "Kein gültiges Netz: $argument\n");
            exit(1);
        }
        // Mehrere Angaben in einem Aufruf bauen aufeinander auf
        $netze = isset($geaendert[SecuritySettings::ADMIN_NETWORKS])
            ? AdminNetworks::parse($geaendert[SecuritySettings::ADMIN_NETWORKS])['networks']
            : SecuritySettings::adminNetworks();
        $netze[] = $netz;
        $geaendert[SecuritySettings::ADMIN_NETWORKS] = implode("\n", array_values(array_unique($netze)));
    } else {
        fwrite(STDERR, "Unbekannte Angabe: $argument\n"
            . "Erlaubt: --clear-admin-networks, --add-admin-network=NETZ, --no-admin-2fa\n");
        exit(1);
    }
}

if ($geaendert !== []) {
    SecuritySettings::save($geaendert);
}

$netze = SecuritySettings::adminNetworks();
echo 'Administratoren erlaubt aus: ' . ($netze === [] ? 'überall' : implode(', ', $netze)) . "\n";
echo 'Zwei-Faktor-Pflicht für Administratoren: ' . (SecuritySettings::requireAdmin2fa() ? 'an' : 'aus') . "\n";
echo 'Sicherheitsmeldungen: ' . (SecuritySettings::alertsEnabled() ? 'an' : 'aus')
    . ', ab ' . SecuritySettings::loginAlertThreshold() . " Fehlversuchen je Stunde\n";
