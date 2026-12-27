<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Spieleserver über Pterodactyl anlegen.
 *
 * Ablauf eines Klicks: Egg und seine Standardwerte laden, Server über die API
 * anlegen lassen. Eine explizite Hostwahl bindet die Anlage an dessen Port.
 * Sernuvio merkt sich nur die Kennung, den Rest verwaltet das Panel.
 */
final class GameServerManager
{
    public function __construct(private readonly GameServerRepository $repository = new GameServerRepository())
    {
    }

    /**
     * @return array{enabled: bool, base_url: string, owner_user_id: int, location_id: int,
     *     port_range: string, key_set: bool, client_key_set: bool}
     */
    public function settings(): array
    {
        $r = $this->repository->settings();

        return [
            'enabled' => (bool) ($r['enabled'] ?? 0),
            'base_url' => (string) ($r['base_url'] ?? ''),
            'owner_user_id' => (int) ($r['owner_user_id'] ?? 1),
            'location_id' => (int) ($r['location_id'] ?? 0),
            'port_range' => (string) ($r['port_range'] ?? '25565-25665'),
            'key_set' => (string) ($r['api_key'] ?? '') !== '',
            'client_key_set' => (string) ($r['client_api_key'] ?? '') !== '',
        ];
    }

    /** Ein leeres Schlüsselfeld lässt den bisherigen Schlüssel stehen. @param array<string, mixed> $input */
    public function saveSettings(array $input): void
    {
        $bisher = $this->repository->settings();
        $samePanel = rtrim((string) ($bisher['base_url'] ?? ''), '/') === $input['base_url'];
        $schluessel = $samePanel ? (string) ($bisher['api_key'] ?? '') : '';
        $clientKey = $samePanel ? ($bisher['client_api_key'] ?? null) : null;

        if ((string) $input['api_key'] !== '') {
            $schluessel = Crypto::encrypt((string) $input['api_key']);
        }
        if (($input['client_api_key'] ?? '') !== '') {
            (new GameOperations($this->repository))->checkAccount($input['base_url'], $input['client_api_key'], $input['owner_user_id']);
            $clientKey = Crypto::encrypt($input['client_api_key']);
        } elseif ($clientKey !== null && $input['owner_user_id'] !== (int) $bisher['owner_user_id']) {
            $clientKey = null;
        }

        $this->repository->saveSettings([
            'enabled' => $input['enabled'] ? 1 : 0,
            'base_url' => $input['base_url'],
            'api_key' => $schluessel,
            'client_api_key' => $clientKey,
            'owner_user_id' => $input['owner_user_id'],
            'location_id' => $input['location_id'],
            'port_range' => $input['port_range'],
            'updated_at' => CronManager::stamp(),
        ]);
    }

    /** Liefert die Zahl der Standorte, die das Panel kennt. Wirft bei Fehlern. */
    public function testConnection(): int
    {
        return count($this->locations());
    }

    /** @return list<array{id: int, short: string}> */
    public function locations(): array
    {
        $liste = [];
        foreach ($this->client()->get('/api/application/locations')['data'] ?? [] as $eintrag) {
            $a = $eintrag['attributes'] ?? [];
            $liste[] = ['id' => (int) ($a['id'] ?? 0), 'short' => (string) ($a['short'] ?? '')];
        }

        return $liste;
    }

    /** @return list<array{id: int, name: string, nest_id: int, nest: string}> */
    public function eggs(): array
    {
        $liste = [];
        foreach (GameEggs::nests() as $nest) {
            foreach ($nest['eggs'] as $egg) {
                $liste[] = ['id' => $egg['id'], 'name' => $egg['name'], 'nest_id' => $nest['id'], 'nest' => $nest['name']];
            }
        }

        return $liste;
    }

    /** @return list<array{id: int, name: string, memory: ?int, disk: ?int, maintenance: bool}> */
    public function nodes(int $locationId): array
    {
        $client = $this->client();
        $nodes = [];
        foreach ($client->items('/api/application/nodes') as $node) {
            if ((int) ($node['location_id'] ?? 0) !== $locationId || (int) ($node['id'] ?? 0) < 1) {
                continue;
            }
            $nodes[] = [
                'id' => (int) $node['id'],
                'name' => (string) $node['name'],
                'memory' => self::availableCapacity($node, 'memory'),
                'disk' => self::availableCapacity($node, 'disk'),
                'maintenance' => (bool) ($node['maintenance_mode'] ?? false),
            ];
        }

        return $nodes;
    }

    /** @param array<string, mixed> $node */
    public static function availableCapacity(array $node, string $resource): ?int
    {
        $overallocate = (int) ($node[$resource . '_overallocate'] ?? 0);
        if ($overallocate < 0) {
            return null;
        }

        $limit = intdiv((int) $node[$resource] * (100 + $overallocate), 100);

        return max(0, $limit - (int) ($node['allocated_resources'][$resource] ?? 0));
    }

    /** @param array<string, mixed> $settings */
    private function selectAllocation(PterodactylClient $client, int $nodeId, array $settings, int $memory, int $disk): int
    {
        $result = $client->get('/api/application/nodes/' . $nodeId, ['include' => 'allocations']);
        $node = $result['attributes'] ?? [];
        if ((int) ($node['id'] ?? 0) !== $nodeId || (int) ($node['location_id'] ?? 0) !== $settings['location_id']
            || !empty($node['maintenance_mode'])) {
            throw new RuntimeException(t('games.error_node'));
        }

        $availableMemory = self::availableCapacity($node, 'memory');
        $availableDisk = self::availableCapacity($node, 'disk');
        if (($availableMemory !== null && $availableMemory < $memory) || ($availableDisk !== null && $availableDisk < $disk)) {
            throw new RuntimeException(t('games.error_node_capacity'));
        }

        $allocations = $node['relationships']['allocations']['data'] ?? null;
        if (!is_array($allocations)) {
            throw new RuntimeException(t('games.error_allocation_access'));
        }

        [$firstPort, $lastPort] = array_pad(explode('-', $settings['port_range'], 2), 2, null);
        $lastPort ??= $firstPort;
        foreach ($allocations as $entry) {
            $allocation = $entry['attributes'] ?? [];
            $port = (int) ($allocation['port'] ?? 0);
            if (($allocation['assigned'] ?? true) === false && (int) ($allocation['id'] ?? 0) > 0
                && $port >= (int) $firstPort && $port <= (int) $lastPort) {
                return (int) $allocation['id'];
            }
        }

        throw new RuntimeException(t('games.error_node_ports'));
    }

    /**
     * Legt einen Spieleserver an.
     *
     * @param array<string, mixed> $input name, egg, memory, disk, cpu, node (optional), env (Variablen, optional)
     * @return array{id: int, identifier: string}
     */
    public function create(array $input, array $actor): array
    {
        $admin = Role::isAdmin((string) $actor['role']);
        $actorId = (int) $actor['id'];
        if (!$admin && !FeatureAccess::allows($actor, 'games')) {
            throw new RuntimeException(t('error.403'), 403);
        }
        $einstellungen = $this->settings();
        if (!$einstellungen['enabled']) {
            throw new RuntimeException(t('games.error_disabled'));
        }
        if ($einstellungen['location_id'] < 1) {
            throw new RuntimeException(t('games.error_location'));
        }

        $name = trim((string) $input['name']);
        $memory = (int) $input['memory'];
        $disk = (int) $input['disk'];
        $cpu = (int) $input['cpu'];
        $eggId = (int) $input['egg'];
        $nodeId = filter_var($input['node'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($name === '' || mb_strlen($name) > 60 || preg_match('/[\x00-\x1F]/', $name) === 1) {
            throw new RuntimeException(t('games.error_name'));
        }
        if ($memory < 256 || $disk < 512 || $cpu < ($admin ? 0 : 1) || $cpu > 10000) {
            throw new RuntimeException(t($admin ? 'games.error_limits' : 'games.customer_limits'));
        }
        if ($nodeId === false || (!$admin && $nodeId !== 0)) {
            throw new RuntimeException(t('games.error_node'));
        }

        $egg = null;
        foreach ($this->eggs() as $eintrag) {
            if ($eintrag['id'] === $eggId) {
                $egg = $eintrag;
            }
        }
        if ($egg === null) {
            throw new RuntimeException(t('games.error_egg'));
        }

        $details = $this->eggDetails($egg['nest_id'], $eggId);

        $parameters = [
            'name' => $name,
            'owner' => $einstellungen['owner_user_id'],
            'egg' => $eggId,
            'image' => $details['image'],
            'startup' => $details['startup'],
            'environment' => self::environment($details['variables'], (array) ($input['env'] ?? []), $admin),
            'memory' => $memory,
            'disk' => $disk,
            'cpu' => $cpu,
            'location' => $einstellungen['location_id'],
            'port_range' => $einstellungen['port_range'],
        ];
        $client = $this->client();

        $record = [
            'name' => $name, 'egg_id' => $eggId, 'egg_name' => $egg['name'], 'memory_mb' => $memory,
            'disk_mb' => $disk, 'cpu_percent' => $cpu, 'created_by' => $actorId, 'created_at' => CronManager::stamp(),
            'owner_id' => $admin ? null : $actorId,
        ];

        return self::withProvisionLock(function () use ($client, $einstellungen, $parameters, $record, $nodeId, $memory, $disk, $admin, $actorId): array {
            if (!$admin) {
                $customer = $this->customer($actorId);
                if ($this->repository->pending($actorId) !== null) {
                    throw new RuntimeException(t('games.provision_pending'));
                }
                GameQuota::assertFits($customer, $record);
                $externalId = 'sernuvio-' . bin2hex(random_bytes(16));
                $payload = self::payload($parameters) + ['external_id' => $externalId];
                $this->repository->reserve($actorId, $externalId, $einstellungen['base_url'], $payload, $record);
                return $this->submit($client, $externalId, $payload, $record, true);
            }
            if ($nodeId > 0) {
                $parameters['allocation'] = $this->selectAllocation($client, $nodeId, $einstellungen, $memory, $disk);
            }
            $response = self::order($client, self::payload($parameters), true);
            $record = $this->serverRecord($response, $record);
            $this->repository->insertServer($record);

            return ['id' => $record['ptero_server_id'], 'identifier' => $record['identifier']];
        });
    }

    public function retry(int $actorId): array
    {
        return self::withProvisionLock(function () use ($actorId): array {
            $customer = $this->customer($actorId);
            $pending = $this->repository->pending($actorId);
            $settings = $this->settings();
            if ($pending === null || $pending['panel_url'] !== $settings['base_url'] || !$settings['enabled']) {
                throw new RuntimeException(t('games.provision_unavailable'));
            }
            $external = $pending['external_id'];
            $record = json_decode($pending['record'], true, 16, JSON_THROW_ON_ERROR);
            $client = $this->client();
            try {
                $response = $client->get('/api/application/servers/external/' . $external);
            } catch (RuntimeException $failure) {
                if ($failure->getCode() !== 404) {
                    throw $failure;
                }
                GameQuota::assertFits($customer, $record);
                $payload = GameServerRepository::payload($pending);
                if ((int) $payload['user'] !== $settings['owner_user_id']
                    || $payload['deploy']['locations'] !== [$settings['location_id']]
                    || $payload['deploy']['port_range'] !== [$settings['port_range']]) {
                    throw new RuntimeException(t('games.provision_unavailable'));
                }
                return $this->submit($client, $external, $payload, $record, false);
            }

            return $this->complete($external, $response, $record);
        });
    }

    /**
     * Legt den Server bei Pterodactyl an. Findet es selbst keinen Platz, steht in seiner Antwort nur ein englischer Satz
     * über „allocations“; daraus wird eine Meldung, die sagt, was zu tun ist. Der Code bleibt, daran hängt submit().
     */
    private static function order(PterodactylClient $client, array $payload, bool $admin): array
    {
        try {
            return $client->post('/api/application/servers', $payload);
        } catch (RuntimeException $failure) {
            $text = self::deploymentProblem($failure->getMessage(), implode(', ', (array) ($payload['deploy']['port_range'] ?? [])), $admin);

            throw $text === null ? $failure : new RuntimeException($text, $failure->getCode(), $failure);
        }
    }

    /** Kunden können weder Ports noch Spielhosts ändern, sie erfahren nur, an wen sie sich wenden. */
    public static function deploymentProblem(string $message, string $ports, bool $admin): ?string
    {
        return match (true) {
            str_contains($message, 'No allocations satisfying') => t($admin ? 'games.error_no_ports' : 'games.error_full_customer', ['ports' => $ports]),
            str_contains($message, 'No nodes satisfying') => t($admin ? 'games.error_no_nodes' : 'games.error_full_customer'),
            default => null,
        };
    }

    private function submit(PterodactylClient $client, string $external, array $payload, array $record, bool $first): array
    {
        try {
            $response = self::order($client, $payload, false);
        } catch (RuntimeException $failure) {
            // Abgelehnte Neuaufträge haben keinen Server erzeugt. Bei einem
            // Verbindungsabbruch kann derselbe Auftrag beim Panel noch laufen.
            if ($first && in_array($failure->getCode(), [400, 401, 403, 404, 422], true)) {
                $this->repository->release($external);
                throw $failure;
            }
            throw new RuntimeException(t('games.provision_pending'), previous: $failure);
        }

        return $this->complete($external, $response, $record);
    }

    private function complete(string $external, array $response, array $record): array
    {
        if (($response['attributes']['external_id'] ?? null) !== $external) {
            throw new RuntimeException(t('games.provision_pending'));
        }
        $record = $this->serverRecord($response, $record);
        $this->repository->complete($external, $record);

        return ['id' => $record['ptero_server_id'], 'identifier' => $record['identifier']];
    }

    private function serverRecord(array $response, array $record): array
    {
        $server = $response['attributes'] ?? [];
        $id = (int) ($server['id'] ?? 0);
        $identifier = (string) ($server['identifier'] ?? '');
        $uuid = (string) ($server['uuid'] ?? '');
        if ($id < 1 || !GameOperations::validIdentifier($identifier)
            || preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD', $uuid) !== 1) {
            throw new RuntimeException(t('games.error_unexpected'));
        }

        return $record + ['ptero_server_id' => $id, 'identifier' => $identifier, 'ptero_uuid' => $uuid];
    }

    private function customer(int $id): array
    {
        FeatureAccess::forget($id);
        $customer = (new UserRepository())->find($id);
        if ($customer === null || Role::isAdmin((string) $customer['role']) || !FeatureAccess::allows($customer, 'games')) {
            throw new RuntimeException(t('error.403'), 403);
        }

        return $customer;
    }

    /** Gemeinsame Sperre für Anlage, Anschluss eines Auftrags und Ressourcenänderungen. */
    public static function withProvisionLock(callable $operation): mixed
    {
        $lock = @fopen(App::root() . '/storage/game-create.lock', 'ce');
        if ($lock === false) {
            throw new RuntimeException(t('games.error_create_lock'));
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException(t('games.error_create_busy'));
            }

            return $operation();
        } finally {
            fclose($lock);
        }
    }

    /**
     * Die Anfrage zum Anlegen. Reine Funktion, damit sie ohne Netz prüfbar ist.
     *
     * @param array<string, mixed> $p
     * @return array<string, mixed>
     */
    public static function payload(array $p): array
    {
        $placement = isset($p['allocation'])
            ? ['allocation' => ['default' => $p['allocation']]]
            : ['deploy' => [
                'locations' => [$p['location']],
                'dedicated_ip' => false,
                'port_range' => [$p['port_range']],
            ]];

        return [
            'name' => $p['name'],
            'user' => $p['owner'],
            'egg' => $p['egg'],
            'docker_image' => $p['image'],
            'startup' => $p['startup'],
            'environment' => $p['environment'],
            'description' => 'Über Sernuvio angelegt',
            'skip_scripts' => false,
            'start_on_completion' => true,
            'limits' => [
                'memory' => $p['memory'],
                'swap' => 0,
                'disk' => $p['disk'],
                'io' => 500,
                'cpu' => $p['cpu'],
            ],
            'feature_limits' => [
                'databases' => 0,
                'allocations' => 1,
                'backups' => 3,
            ],
        ] + $placement;
    }

    public function client(): PterodactylClient
    {
        $r = $this->repository->settings();
        $url = (string) ($r['base_url'] ?? '');
        $schluessel = (string) ($r['api_key'] ?? '');

        if ($url === '' || $schluessel === '') {
            throw new RuntimeException(t('games.error_not_configured'));
        }

        return new PterodactylClient($url, Crypto::decrypt($schluessel));
    }

    /**
     * Die Variablen eines Eggs für das Formular. `rules` sind die Regeln von Laravel („required|string|in:a,b“).
     *
     * @param array<string, mixed> $egg attributes aus der API
     * @return list<array{env: string, name: string, description: string, default: string, required: bool, options: list<string>, visible: bool, editable: bool}>
     */
    public static function variables(array $egg): array
    {
        $aus = [];
        foreach ($egg['relationships']['variables']['data'] ?? [] as $eintrag) {
            $v = $eintrag['attributes'] ?? [];
            $env = (string) ($v['env_variable'] ?? '');
            if (preg_match('/^\w{1,191}$/D', $env) !== 1) {
                continue;
            }
            $regeln = (string) ($v['rules'] ?? '');
            $teile = explode('|', $regeln);
            $vorgabe = (string) ($v['default_value'] ?? '');
            $pflicht = in_array('required', $teile, true);
            $wahl = [];
            foreach (str_contains($regeln, 'regex:') ? [] : $teile as $teil) {
                if (str_starts_with($teil, 'in:')) {
                    $wahl = array_map(static fn (?string $w): string => (string) $w, str_getcsv(substr($teil, 3), ',', '"', ''));
                }
            }
            // Was nicht zur Auswahl steht, muss trotzdem erkennbar vorgewählt sein
            if ($wahl !== [] && !in_array($vorgabe, $wahl, true) && ($vorgabe !== '' || !$pflicht)) {
                array_unshift($wahl, $vorgabe);
            }
            $aus[] = ['env' => $env, 'name' => (string) ($v['name'] ?? '') ?: $env, 'description' => (string) ($v['description'] ?? ''), 'default' => $vorgabe,
                'required' => $pflicht, 'options' => $wahl, 'visible' => (bool) ($v['user_viewable'] ?? false), 'editable' => (bool) ($v['user_editable'] ?? false)];
        }

        return $aus;
    }

    /** Kunden füllen nur aus, was das Egg ihnen freigibt. @param list<array<string, mixed>> $variables @return list<array<string, mixed>> */
    public static function askable(array $variables, bool $admin): array
    {
        return $admin ? $variables : array_values(array_filter($variables, static fn (array $v): bool => $v['visible'] && $v['editable']));
    }

    /**
     * Umgebung für die Anlage: Vorgaben des Eggs, darüber die Eingaben. Die übrigen Regeln prüft Pterodactyl.
     *
     * @param list<array<string, mixed>> $variables aus variables()
     * @param array<mixed> $input
     * @return array<string, string>
     */
    public static function environment(array $variables, array $input, bool $admin): array
    {
        $aus = array_column($variables, 'default', 'env');
        foreach (self::askable($variables, $admin) as $v) {
            $wert = $input[$v['env']] ?? null;
            if (is_scalar($wert)) {
                $aus[$v['env']] = str_replace("\0", '', trim((string) $wert));
            }
        }
        foreach ($variables as $v) {
            if (strlen($aus[$v['env']]) > 10000) {
                throw new RuntimeException(t('games.error_variable_long', ['name' => $v['name']]));
            }
            if ($v['required'] && $aus[$v['env']] === '') {
                throw new RuntimeException(t('games.error_variable', ['name' => $v['name']]));
            }
        }

        return $aus;
    }

    /**
     * Ein Egg für das Formular zum Anlegen.
     *
     * @return ?array{id: int, name: string, nest_id: int, nest: string, variables: list<array<string, mixed>>}
     */
    public function eggForm(int $eggId, bool $admin): ?array
    {
        foreach ($this->eggs() as $egg) {
            if ($egg['id'] === $eggId) {
                return $egg + ['variables' => self::askable($this->eggDetails($egg['nest_id'], $eggId)['variables'], $admin)];
            }
        }

        return null;
    }

    /** @return array{image: string, startup: string, variables: list<array<string, mixed>>} */
    private function eggDetails(int $nestId, int $eggId): array
    {
        $daten = $this->client()->get('/api/application/nests/' . $nestId . '/eggs/' . $eggId, ['include' => 'variables']);
        $a = $daten['attributes'] ?? [];

        return [
            'image' => (string) ($a['docker_image'] ?? ''),
            'startup' => (string) ($a['startup'] ?? ''),
            'variables' => self::variables($a),
        ];
    }
}
