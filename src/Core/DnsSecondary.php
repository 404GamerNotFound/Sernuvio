<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Throwable;

/**
 * Weitere Nameserver, die alle Zonen von hier kopieren (AXFR). Fällt dieser Server aus, bleiben die Domains auflösbar.
 *
 * Hier steht nur die Seite des Hauptservers: Zonen als „Master“, Abholen für die Adresse erlauben, bei Änderungen
 * Bescheid geben, NS-Eintrag ergänzen. Den zweiten Server richtet deploy/dns-secondary.sh ein, oder ein Anbieter betreibt ihn.
 */
final class DnsSecondary
{
    private const KEY = 'dns_secondaries';
    private const MAX = 4;

    /** @return list<array{name: string, ip: string}> */
    public static function all(): array
    {
        $liste = json_decode(SecuritySettings::get(self::KEY, '[]'), true);

        return is_array($liste) ? array_values(array_filter($liste, static fn (mixed $e): bool => is_array($e) && isset($e['name'], $e['ip']))) : [];
    }

    public static function add(PowerDns $api, string $name, string $ip): int
    {
        $name = strtolower(rtrim(trim($name), '.'));
        $ip = trim($ip);
        if (!Hosting::isValidHostname($name) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException(t('dns2.invalid'));
        }
        $liste = array_values(array_filter(self::all(), static fn (array $e): bool => $e['name'] !== $name));
        if (count($liste) >= self::MAX) {
            throw new RuntimeException(t('dns2.too_many', ['max' => self::MAX]));
        }
        $liste[] = ['name' => $name, 'ip' => $ip];
        SecuritySettings::save([self::KEY => json_encode($liste, JSON_THROW_ON_ERROR)]);

        return self::applyAll($api);
    }

    /** Der NS-Eintrag verschwindet mit, sonst fragte die Welt einen Server, der nichts mehr weiß. */
    public static function remove(PowerDns $api, string $name): int
    {
        SecuritySettings::save([self::KEY => json_encode(array_values(array_filter(self::all(), static fn (array $e): bool => $e['name'] !== $name)), JSON_THROW_ON_ERROR)]);

        return self::applyAll($api, $name . '.');
    }

    /**
     * Der Planer, jede Minute: nach einer Änderung noch dreimal Bescheid geben. Der erste Bescheid kommt oft an, während PowerDNS die
     * alte Seriennummer noch zwischengespeichert hat; der andere Server hält die Zone dann für aktuell und fragt erst nach Stunden wieder.
     */
    public static function tick(): void
    {
        $api = self::all() === [] ? null : PowerDns::fromConfig();
        if ($api === null) {
            return;
        }
        $datei = App::root() . '/storage/dns-zones.json';
        $alt = json_decode((string) @file_get_contents($datei), true);
        [$rufen, $neu] = self::due($api->states(), is_array($alt) ? $alt : []);
        if ($neu !== $alt) {
            file_put_contents($datei, json_encode($neu, JSON_THROW_ON_ERROR), LOCK_EX);
        }
        foreach ($rufen as $zone) {
            $api->notify($zone);
        }
    }

    /**
     * @param array<string, string> $zonen Stand jetzt
     * @param array<string, array{0: string, 1: int}> $alt Stand beim letzten Mal, dazu offene Wiederholungen
     * @return array{0: list<string>, 1: array<string, array{0: string, 1: int}>}
     */
    public static function due(array $zonen, array $alt): array
    {
        $rufen = $neu = [];
        foreach ($zonen as $zone => $stand) {
            $offen = ($alt[$zone][0] ?? null) === $stand ? (int) ($alt[$zone][1] ?? 0) : 3;
            if ($offen > 0) {
                $rufen[] = (string) $zone;
            }
            $neu[$zone] = [$stand, max(0, $offen - 1)];
        }

        return [$rufen, $neu];
    }

    /** Alle Zonen nachziehen. @return int Zahl der Zonen; eine gescheiterte bricht mit ihrem Namen ab */
    private static function applyAll(PowerDns $api, string $entfernt = ''): int
    {
        $zonen = $api->zones();
        foreach ($zonen as $zone) {
            try {
                self::apply($api, $zone, $entfernt);
            } catch (RuntimeException $fehler) {
                throw new RuntimeException(rtrim($zone, '.') . ': ' . $fehler->getMessage());
            }
        }

        return count($zonen);
    }

    /** Eine Zone so einstellen, dass die weiteren Nameserver sie bekommen. Auch nach dem Anlegen einer Zone. */
    public static function apply(PowerDns $api, string $zone, string $entfernt = ''): void
    {
        $liste = self::all();
        if ($liste === [] && $entfernt === '') {
            return;
        }
        $ips = array_column($liste, 'ip');
        $api->setKind($zone, $liste === [] ? 'Native' : 'Master');
        $api->setMetadata($zone, 'ALLOW-AXFR-FROM', $ips);
        $api->setMetadata($zone, 'ALSO-NOTIFY', array_map(static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']:53' : $ip . ':53', $ips));
        $aenderung = self::records($zone, $api->zone($zone), $liste, $entfernt);
        if ($aenderung !== []) {
            $api->patch($zone, $aenderung);
        }
        if ($liste !== []) {
            $api->notify($zone);
        }
    }

    /**
     * NS-Einträge der Zone und, wenn der Name des Nameservers selbst in dieser Zone liegt, seine Adresse. Rein.
     *
     * @param list<array<string, mixed>> $rrsets
     * @param list<array{name: string, ip: string}> $liste
     * @return list<array<string, mixed>>
     */
    public static function records(string $zone, array $rrsets, array $liste, string $entfernt = ''): array
    {
        $flach = DnsRecords::flatten($rrsets);
        $werte = static fn (string $name, string $typ): array => array_values(array_map(static fn (array $e): string => (string) $e['content'],
            array_filter($flach, static fn (array $e): bool => $e['name'] === $name && $e['type'] === $typ)));
        $ns = $werte($zone, 'NS');
        $soll = array_values(array_unique([...array_filter($ns, static fn (string $n): bool => $n !== $entfernt), ...array_map(static fn (array $e): string => $e['name'] . '.', $liste)]));
        $aus = [];
        // Ganz ohne NS wäre die Zone kaputt
        if ($soll !== [] && $soll !== $ns) {
            $aus[] = DnsRecords::ersetzen($zone, 'NS', DnsRecords::TTL_DEFAULT, $soll);
        }
        foreach ($liste as $e) {
            $typ = str_contains($e['ip'], ':') ? 'AAAA' : 'A';
            if (str_ends_with('.' . $e['name'] . '.', '.' . $zone) && $werte($e['name'] . '.', $typ) === []) {
                $aus[] = DnsRecords::ersetzen($e['name'] . '.', $typ, DnsRecords::TTL_DEFAULT, [$e['ip']]);
            }
        }

        return $aus;
    }

    /**
     * Hat jeder weitere Nameserver den aktuellen Stand einer Zone? Fragt sie direkt.
     *
     * @return list<array{name: string, ip: string, state: string}> state: ok, behind, missing, unknown (kein dig)
     */
    public static function check(string $zone, DnsLookup $dns): array
    {
        $seriell = static function (string $server) use ($zone, $dns): ?string {
            $antwort = $dns->query($zone, 'SOA', $server, false);

            return $antwort !== null && $antwort['aa'] ? (explode(' ', $antwort['records'][0] ?? '')[2] ?? null) : null;
        };
        $hier = $dns->canAskServers() ? $seriell('127.0.0.1') : null;

        return array_map(static function (array $e) use ($hier, $seriell): array {
            $dort = $hier === null ? null : $seriell($e['ip']);

            return $e + ['state' => match (true) { $hier === null => 'unknown', $dort === null => 'missing', $dort === $hier => 'ok', default => 'behind' }];
        }, self::all());
    }

    /** Kann PowerDNS schon weitergeben? Erst ein Lauf von install.sh ab 0.35 schaltet es ein. */
    public static function ready(PowerDns $api): bool
    {
        try {
            $c = $api->config();

            return ($c['primary'] ?? $c['master'] ?? 'no') === 'yes';
        } catch (Throwable) {
            return true;
        }
    }
}
