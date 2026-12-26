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
 * sind sie alt, zählt die Antwort des Knotens auf der signierten Leitung. Die fragt der Planer
 * jede Minute ab (refresh()); dabei fällt auch auf, wenn ein Server keine Aufträge mehr annimmt.
 */
final class ClusterOverview
{
    /** So lange gilt eine Antwort der Leitung: bei frischer Messung über Sync reicht es alle fünf Minuten. */
    private const FRESH_SECONDS = 50;
    private const CHECK_SECONDS = 300;
    private const ALERT_SECONDS = 600;
    /** Der Knoten antwortet, kennt die Abfrage aber nicht: Er läuft mit einer Fassung vor 0.14. */
    private const OLD = 'old';
    /** Der Austausch über dieselbe private Adresse läuft, nur das Panel ist dort nicht zu erreichen. */
    private const PORT = 'port';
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

        $peers = self::withNodeAnswers($peers, $live);

        return [[
            'id' => 0, 'name' => $topology['name'], 'local' => true, 'address' => $topology['address'],
            'role' => match (true) {
                $topology['source'] && $topology['target'] => 'both',
                $topology['source'] => 'source',
                $topology['target'] => 'target',
                default => $peers === [] ? 'standalone' : 'source',
            },
            'public_ip' => null, 'origin' => $login['origin'] ?? null, 'status' => self::localReading(),
            'hosting' => true, 'problems' => [], 'reason' => '', 'presented' => null,
        ], ...$peers];
    }

    /** Für den Planer: die Knoten im Hintergrund fragen, damit keine Seite darauf wartet. */
    public static function refresh(): void
    {
        if (ClusterHosting::nodes() !== []) {
            self::servers(true);
        }
    }

    /**
     * Knoten, die seit zehn Minuten keine Aufträge annehmen. Nur gespeicherte Stände.
     *
     * @return array<int, string> Kennung => Name
     */
    public static function failing(int $now): array
    {
        $cache = self::readCache();

        return array_filter(array_map(static fn (array $n): string => $n['name'], ClusterHosting::nodes()),
            static fn (int $id): bool => ($cache[$id]['since'] ?? 0) > 0 && $cache[$id]['since'] <= $now - self::ALERT_SECONDS,
            ARRAY_FILTER_USE_KEY);
    }

    /**
     * Was bei einem Server zu tun ist, als fertige Sätze: Einrichtung, Verbindung, Version.
     *
     * @param array<string, mixed> $server
     * @return list<string>
     */
    public static function notes(array $server, string $current = Version::NUMBER): array
    {
        $aus = array_map(static fn (string $p): string => t('servers.problem_' . $p), $server['problems']);
        if (($server['reason'] ?? '') !== '') {
            $aus[] = t('servers.reason_' . $server['reason']);
        } elseif (!$server['local'] && $server['hosting'] && $server['status'] !== null) {
            $version = (string) ($server['status']['version'] ?? '');
            if ($version === '') {
                $aus[] = t('servers.version_unknown', ['current' => $current]);
            } elseif (version_compare($version, $current, '<')) {
                $aus[] = t('servers.version_behind', ['version' => $version, 'current' => $current]);
            }
        }

        return $aus;
    }

    /** „Aktuell“, „Ausstehend“ oder wie alt die Messung ist. @param array<string, mixed> $server */
    public static function stateText(array $server): string
    {
        return ($stand = self::state($server)) === 'stale'
            ? t('servers.measured_ago', ['time' => duration_text(time() - $server['status']['taken_at'])])
            : t('monitor.readings_' . $stand);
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
            'origin' => null, 'status' => $status, 'hosting' => false, 'problems' => [], 'reason' => '', 'presented' => null];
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

    /**
     * Die Antworten der Knoten dazulegen: neuere Messwerte und, wenn nichts ankommt, woran es liegt.
     *
     * @param list<array<string, mixed>> $servers
     * @param bool $ask fällige Knoten jetzt fragen, sonst nur Gespeichertes
     * @return list<array<string, mixed>>
     */
    private static function withNodeAnswers(array $servers, bool $ask): array
    {
        $cache = self::readCache();
        $jetzt = time();
        $neu = false;

        foreach ($servers as &$s) {
            if (!$s['hosting']) {
                continue;
            }
            // Nach einem Fehlschlag jede Minute, sonst stünde er noch da, wenn der Server längst wieder antwortet
            $frist = self::state($s) === 'current' && ($cache[$s['id']]['reason'] ?? '') === '' ? self::CHECK_SECONDS : self::FRESH_SECONDS;
            // Auch ein Fehlschlag gilt so lange: ein abgeschalteter Server soll nicht jeden Aufruf aufhalten
            if ($ask && (int) ($cache[$s['id']]['at'] ?? 0) < $jetzt - $frist) {
                $cache[$s['id']] = self::ask($s['id'], $jetzt, $cache[$s['id']] ?? []);
                $neu = true;
            }
            $s = self::withAnswer($s, $cache[$s['id']] ?? []);
        }
        unset($s);
        if ($neu) {
            @file_put_contents(App::root() . self::CACHE, json_encode($cache, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
        }

        return $servers;
    }

    /** @param array<string, mixed> $server @param array<string, mixed> $answer @return array<string, mixed> */
    public static function withAnswer(array $server, array $answer): array
    {
        $austausch = self::state($server) === 'current';
        $messung = SyncStatus::node($answer['status'] ?? null);
        if ($messung !== null && $messung['taken_at'] > ($server['status']['taken_at'] ?? 0)) {
            $server['status'] = $messung;
        }
        $server['reason'] = (string) ($answer['reason'] ?? '');
        if ($austausch && $server['reason'] === NodeError::UNREACHABLE) {
            $server['reason'] = self::PORT;
        }
        $server['presented'] = is_array($answer['presented'] ?? null) ? $answer['presented'] : null;

        return $server;
    }

    /** @param array<string, mixed> $vorher @return array<string, mixed> */
    private static function ask(int $id, int $jetzt, array $vorher): array
    {
        try {
            $status = ClusterHosting::request(ClusterHosting::serverTarget($id), 'server-status', [], 2, 6);
            // Eingegangen ist die Antwort jetzt. Nach der Uhr des Knotens gerechnet, wäre eine frische
            // Messung bei falsch gehender Uhr dauerhaft veraltet oder läge in der Zukunft.
            return ['at' => $jetzt, 'status' => ['taken_at' => $jetzt] + $status, 'reason' => ''];
        } catch (Throwable $fehler) {
            $grund = $fehler instanceof NodeError ? $fehler->reason : NodeError::OTHER;
            error_log('Server des Verbunds, Kennung ' . $id . ': ' . $grund . ', ' . $fehler->getMessage());

            return ['at' => $jetzt, 'status' => $vorher['status'] ?? null,
                'reason' => $grund === NodeError::ANSWERED ? self::OLD : $grund,
                'since' => $grund === NodeError::ANSWERED ? 0 : (($vorher['since'] ?? 0) ?: $jetzt),
                'presented' => $grund === NodeError::CERTIFICATE ? ClusterHosting::presented($id) : null];
        }
    }

    /** Nach einem bestätigten Zertifikat sofort neu fragen. */
    public static function forget(int $id): void
    {
        $cache = self::readCache();
        unset($cache[$id]);
        @file_put_contents(App::root() . self::CACHE, json_encode($cache, JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX);
    }

    /** @return array<int, array<string, mixed>> */
    private static function readCache(): array
    {
        $roh = json_decode((string) @file_get_contents(App::root() . self::CACHE), true);

        return is_array($roh) ? array_filter($roh, is_array(...)) : [];
    }
}
