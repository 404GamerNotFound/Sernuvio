<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\WebsiteSyncRepository;
use Throwable;

/**
 * Alle Server des Verbunds an einer Stelle, egal, wie sie dazugehören.
 *
 * Ein Server kann auf drei Wegen bekannt sein: als Ziel oder Quelle der
 * Synchronisierung (sync_servers, Empfangskonfiguration), als Hosting-Knoten
 * (cluster-hosting.json) oder als Mitglied des HA-Verbunds (cluster.servers).
 * Jede Seite las bisher nur ihre eigene Quelle und ließ unvollständig
 * eingerichtete Server still weg. Hier steht jeder, und dazu, was ihm fehlt.
 *
 * Messwerte kommen zuerst aus dem Austausch (SyncStatus). Fehlen sie dort oder
 * sind sie alt, fragt live() eingerichtete Knoten über die signierte Leitung.
 */
final class ClusterOverview
{
    private const FRESH_SECONDS = 60;
    private const CACHE = '/storage/cluster-servers.json';

    /**
     * @param bool $live Knoten ohne frische Messung direkt fragen (höchstens einmal je Minute)
     * @return list<array<string, mixed>> dieser Server zuerst
     */
    public static function servers(bool $live = false): array
    {
        $topology = ['name' => gethostname() ?: 'Sernuvio', 'address' => null, 'source' => false, 'target' => false, 'peers' => []];
        $sync = [];
        try {
            $topology = SyncStatus::overview();
            $sync = (new WebsiteSyncRepository())->servers();
        } catch (Throwable $fehler) {
            // Vor der Migration gibt es die Tabelle nicht; der eigene Server steht trotzdem da
            error_log('Server des Verbunds: ' . $fehler->getMessage());
        }

        $login = ClusterLogin::settings();
        $peers = self::merge($topology['peers'], $sync, ClusterHosting::configured(), array_keys(ClusterHosting::nodes()),
            self::haServers(), $login, self::localAddresses());

        if ($live) {
            $peers = self::withLiveReadings($peers);
        }

        return [[
            'id' => 0, 'name' => $topology['name'], 'local' => true, 'address' => $topology['address'],
            'role' => match (true) {
                $topology['source'] && $topology['target'] => 'both',
                $topology['source'] => 'source',
                $topology['target'] => 'target',
                default => $peers === [] ? 'standalone' : 'source',
            },
            'public_ip' => null, 'origin' => $login['origin'] ?? null, 'status' => self::localReading(),
            'hosting' => true, 'problems' => [],
        ], ...$peers];
    }

    /** Nur die anderen Server, in der Form von SyncStatus::overview()['peers']. @return list<array<string, mixed>> */
    public static function peers(): array
    {
        return array_slice(self::servers(), 1);
    }

    /**
     * Die Quellen zusammenführen. Schlüssel ist die private Adresse: sie steht in allen dreien.
     *
     * @param list<array<string, mixed>> $peers aus SyncStatus::overview()
     * @param list<array<string, mixed>> $sync Zeilen aus sync_servers
     * @param array<string, array<string, mixed>> $hosting private Adresse => Eintrag aus cluster-hosting.json
     * @param list<int> $ready Kennungen der vollständig eingerichteten Knoten
     * @param array<string, string> $ha private Adresse => Name
     * @param array<string, mixed>|null $login Anmeldekonfiguration
     * @param list<string> $local Adressen dieses Servers
     * @return list<array<string, mixed>>
     */
    public static function merge(array $peers, array $sync, array $hosting, array $ready, array $ha, ?array $login, array $local): array
    {
        $ids = array_column($sync, 'id', 'address');
        $servers = [];
        foreach ($peers as $p) {
            $adresse = (string) $p['address'];
            $servers[$adresse] = self::entry((int) ($ids[$adresse] ?? 0), (string) $p['name'], $adresse, (string) $p['role'], $p['status']);
        }
        foreach ($hosting as $adresse => $knoten) {
            $adresse = (string) $adresse;
            $servers[$adresse] ??= self::entry(0, $adresse, $adresse, 'target', null);
            $servers[$adresse]['public_ip'] = filter_var($knoten['public_ip'] ?? '', FILTER_VALIDATE_IP) ?: null;
            $servers[$adresse]['origin'] = ClusterLogin::origin((string) ($knoten['origin'] ?? ''));
        }
        foreach ($ha as $adresse => $name) {
            if (!in_array((string) $adresse, $local, true)) {
                $servers[(string) $adresse] ??= self::entry(0, $name, (string) $adresse, 'ha', null);
            }
        }

        // Was fehlt, sagt nur der Hauptserver: auf einem Ziel ist es nicht einzurichten
        $isMain = ($login['mode'] ?? null) !== 'target';
        foreach ($servers as $adresse => &$s) {
            $s['hosting'] = $s['id'] > 0 && in_array($s['id'], $ready, true);
            if (!$isMain || $s['role'] !== 'target' || $s['hosting']) {
                continue;
            }
            $s['problems'][] = match (true) {
                $s['id'] === 0 => 'sync',
                ($login['mode'] ?? null) !== 'issuer' => 'login',
                !isset($hosting[$adresse]) => 'hosting',
                $s['origin'] === null || !in_array($s['origin'], $login['targets'] ?? [], true) => 'trust',
                default => 'invalid',
            };
        }
        unset($s);
        usort($servers, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $servers;
    }

    /**
     * Panels, die für die Verbund-Anmeldung freigegeben, aber mit keinem Server verknüpft sind.
     *
     * @param list<array<string, mixed>> $servers
     * @return list<string>
     */
    public static function loginOnly(array $servers): array
    {
        $login = ClusterLogin::settings();
        $bekannt = array_filter(array_column($servers, 'origin'));

        return ($login['mode'] ?? null) === 'issuer' ? array_values(array_diff($login['targets'], $bekannt)) : [];
    }

    /** current, stale oder pending — wie auf der Seite „Leistung“. @param array<string, mixed> $server */
    public static function state(array $server, ?int $now = null): string
    {
        $status = $server['status'];

        return match (true) {
            $status === null => 'pending',
            !$server['local'] && $status['taken_at'] < ($now ?? time()) - SyncStatus::FRESH_SECONDS => 'stale',
            default => 'current',
        };
    }

    /** @param array<string, mixed>|null $status @return array<string, mixed> */
    private static function entry(int $id, string $name, string $address, string $role, ?array $status): array
    {
        return ['id' => $id, 'name' => $name, 'local' => false, 'address' => $address, 'role' => $role, 'public_ip' => null,
            'origin' => null, 'status' => $status, 'hosting' => false, 'problems' => []];
    }

    /** @return array<string, mixed>|null */
    private static function localReading(): ?array
    {
        try {
            return SyncStatus::reading();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, string> */
    private static function haServers(): array
    {
        $aus = [];
        foreach (ClusterServers::available() as $id => $name) {
            $adresse = App::config('cluster.proxy.origins', [])[$id]['address'] ?? null;
            if (is_string($adresse) && filter_var($adresse, FILTER_VALIDATE_IP) !== false) {
                $aus[$adresse] = $name;
            }
        }

        return $aus;
    }

    /** @return list<string> */
    private static function localAddresses(): array
    {
        $aus = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $schnittstelle) {
            foreach ($schnittstelle['unicast'] ?? [] as $eintrag) {
                if (isset($eintrag['address'])) {
                    $aus[] = (string) $eintrag['address'];
                }
            }
        }

        return $aus;
    }

    /** @param list<array<string, mixed>> $servers @return list<array<string, mixed>> */
    private static function withLiveReadings(array $servers): array
    {
        $datei = App::root() . self::CACHE;
        $roh = json_decode((string) @file_get_contents($datei), true);
        $cache = is_array($roh) ? $roh : [];
        $jetzt = time();
        $neu = false;

        foreach ($servers as &$s) {
            if (!$s['hosting'] || self::state($s) === 'current') {
                continue;
            }
            $stand = $cache[$s['id']] ?? null;
            // Auch ein Fehlschlag gilt eine Minute: ein abgeschalteter Server soll nicht jeden Aufruf aufhalten
            if (!is_array($stand) || (int) ($stand['at'] ?? 0) < $jetzt - self::FRESH_SECONDS) {
                try {
                    $antwort = ClusterHosting::request(ClusterHosting::serverTarget($s['id']), 'server-status', [], 2, 6);
                } catch (Throwable) {
                    $antwort = null;
                }
                $stand = $cache[$s['id']] = ['at' => $jetzt, 'status' => $antwort];
                $neu = true;
            }
            $messung = SyncStatus::node($stand['status'] ?? null);
            if ($messung !== null && $messung['taken_at'] > ($s['status']['taken_at'] ?? 0)) {
                $s['status'] = $messung;
            }
        }
        unset($s);
        if ($neu) {
            @file_put_contents($datei, json_encode($cache, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        }

        return $servers;
    }
}
