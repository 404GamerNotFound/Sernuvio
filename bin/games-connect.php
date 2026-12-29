<?php
declare(strict_types=1);

/**
 * Verbindung zum Spieleserver-Panel speichern, ohne Handarbeit in der Oberfläche.
 * Aufgerufen von install.sh (--game-connect) unter dem Konto der Oberfläche:
 *
 *   php bin/games-connect.php --check          Rückgabe 0, wenn schon verbunden
 *   php bin/games-connect.php <https-Adresse>  Schlüssel als JSON über stdin
 */
require dirname(__DIR__) . '/vendor/autoload.php';

use Sernuvio\Core\App;
use Sernuvio\Core\GameServerManager;
use Sernuvio\Core\Translator;

App::init(dirname(__DIR__));
Translator::use(Translator::cliLocale());
$spiele = new GameServerManager();
$adresse = (string) ($argv[1] ?? '');

try {
    if ($adresse === '--check') {
        $stand = $spiele->settings();
        exit($stand['enabled'] && $stand['key_set'] && $stand['client_key_set'] ? 0 : 1);
    }
    $daten = json_decode((string) stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR);
    if (preg_match('~^https://[a-z0-9.-]+(:\d{1,5})?$~D', $adresse) !== 1 || !is_array($daten)) {
        throw new RuntimeException(Translator::cli('Invalid address or data', 'Adresse oder Daten ungültig'));
    }
    $spiele->saveSettings([
        'enabled' => true, 'base_url' => $adresse, 'api_key' => (string) $daten['api_key'],
        'client_api_key' => (string) $daten['client_api_key'], 'owner_user_id' => (int) $daten['owner_user_id'],
        'location_id' => (int) $daten['location_id'], 'port_range' => (string) $daten['port_range'],
    ]);
    $spiele->testConnection();
} catch (Throwable $fehler) {
    fwrite(STDERR, '    ' . $fehler->getMessage() . "\n");
    exit(1);
}
