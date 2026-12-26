<?php
/**
 * Läuft im Ordner des Pterodactyl-Panels unter dessen Konto und benutzt dessen Klassen
 * (geschrieben gegen Panel 1.11 bis 1.15). Aufrufe, jeweils über deploy/game-connect.sh:
 *
 *   keys <E-Mail des Panel-Administrators>
 *       Standort „Sernuvio“ und zwei API-Schlüssel anlegen, Ergebnis als JSON auf stdout.
 *   node <Hostname> <MB Speicher> <MB Platte> <IPv4> <Herkunft der Oberfläche>
 *       Knoten samt Spielports anlegen, Wings-Konfiguration als YAML auf stdout.
 *
 * Beides ist wiederholbar: Vorhandenes wird benutzt, nicht verdoppelt.
 */
declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Pterodactyl\Models\ApiKey;
use Pterodactyl\Models\Location;
use Pterodactyl\Models\Node;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Acl\Api\AdminAcl;
use Pterodactyl\Services\Allocations\AssignmentService;
use Pterodactyl\Services\Api\KeyCreationService;
use Pterodactyl\Services\Locations\LocationCreationService;
use Pterodactyl\Services\Nodes\NodeCreationService;
use Symfony\Component\Yaml\Yaml;

const PORTS = '25565-25665';

require getcwd() . '/vendor/autoload.php';
$app = require getcwd() . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

try {
    $standort = Location::query()->where('short', 'Sernuvio')->first()
        ?? $app->make(LocationCreationService::class)->handle(['short' => 'Sernuvio', 'long' => 'Sernuvio']);

    if ($argv[1] === 'keys') {
        $konto = User::query()->where('email', $argv[2])->where('root_admin', true)->firstOrFail();
        // Ein Rest von einem abgebrochenen Lauf: sein Klartext ist nirgends gespeichert
        ApiKey::query()->where('user_id', $konto->id)->where('memo', 'Sernuvio')->delete();

        $lesen = AdminAcl::READ;
        $anwendung = $app->make(KeyCreationService::class)->setKeyType(ApiKey::TYPE_APPLICATION)
            ->handle(['memo' => 'Sernuvio', 'user_id' => $konto->id], [
                'r_' . AdminAcl::RESOURCE_SERVERS => AdminAcl::READ | AdminAcl::WRITE,
                'r_' . AdminAcl::RESOURCE_NODES => $lesen,
                'r_' . AdminAcl::RESOURCE_ALLOCATIONS => $lesen,
                'r_' . AdminAcl::RESOURCE_LOCATIONS => $lesen,
                'r_' . AdminAcl::RESOURCE_NESTS => $lesen,
                'r_' . AdminAcl::RESOURCE_EGGS => $lesen,
                'r_' . AdminAcl::RESOURCE_USERS => $lesen,
            ]);
        // plainTextToken ist nur der hintere Teil; die Kennung davor (ptlc_…) steht am Eintrag
        $kunde = $konto->createToken('Sernuvio', []);
        echo json_encode([
            'api_key' => $anwendung->identifier . decrypt($anwendung->token),
            'client_api_key' => $kunde->accessToken->identifier . $kunde->plainTextToken,
            'owner_user_id' => $konto->id, 'location_id' => $standort->id, 'port_range' => PORTS,
        ], JSON_THROW_ON_ERROR);
        exit(0);
    }

    if ($argv[1] === 'node') {
        [, , $host, $speicher, $platte, $adresse, $herkunft] = $argv;
        $knoten = Node::query()->where('fqdn', $host)->first()
            ?? $app->make(NodeCreationService::class)->handle([
                'name' => substr(explode('.', $host)[0], 0, 100), 'description' => 'Sernuvio', 'location_id' => $standort->id,
                'scheme' => 'https', 'fqdn' => $host, 'public' => true, 'behind_proxy' => false, 'maintenance_mode' => false,
                'memory' => (int) $speicher, 'memory_overallocate' => 0, 'disk' => (int) $platte, 'disk_overallocate' => 0,
                'upload_size' => 100, 'daemonListen' => 8080, 'daemonSFTP' => 2022, 'daemonBase' => '/var/lib/pterodactyl/volumes',
            ]);
        // Schon vorhandene Ports überspringt das Panel (insertIgnore)
        $app->make(AssignmentService::class)->handle($knoten, ['allocation_ip' => $adresse, 'allocation_ports' => [PORTS]]);
        // Die Live-Konsole im Browser kommt von der Oberfläche, nicht vom Pterodactyl-Panel
        echo Yaml::dump($knoten->refresh()->getConfiguration() + ['allowed_origins' => [$herkunft]], 4, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        exit(0);
    }
} catch (Throwable $fehler) {
    fwrite(STDERR, '    ' . $fehler->getMessage() . "\n");
    exit(1);
}
fwrite(STDERR, "Unbekannter Aufruf\n");
exit(1);
