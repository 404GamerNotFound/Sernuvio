<?php

declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Prüfung von DNS-Einträgen, bevor sie an PowerDNS gehen. Rein und ohne Netz,
 * damit die Tests sie ohne Server prüfen können.
 */
final class DnsRecords
{
    /** Reicht für DKIM-Schlüssel mit 4096 Bit. */
    private const TXT_MAX = 2000;

    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'];
    public const TTL_MIN = 60;
    public const TTL_MAX = 86400;
    public const TTL_DEFAULT = 3600;

    /** Zonenname mit Punkt am Ende, z. B. "example.com.", oder null. */
    public static function zone(string $eingabe): ?string
    {
        $name = strtolower(trim($eingabe));
        if (!Hosting::isValidHostname(rtrim($name, '.'))) {
            return null;
        }

        return rtrim($name, '.') . '.';
    }

    /**
     * Die Zone, in der ein Name liegt: die längste passende Zone aus der Liste.
     *
     * @param list<string> $zonen Zonennamen mit Punkt am Ende
     */
    public static function zoneFor(string $name, array $zonen): ?string
    {
        $fqdn = strtolower(rtrim(trim($name), '.')) . '.';
        $beste = null;
        foreach ($zonen as $zone) {
            $zone = strtolower($zone);
            if (($fqdn === $zone || str_ends_with($fqdn, '.' . $zone)) && ($beste === null || strlen($zone) > strlen($beste))) {
                $beste = $zone;
            }
        }

        return $beste;
    }

    /** Vollständiger Name mit Punkt am Ende, oder null bei ungültiger Schreibweise. */
    public static function fqdn(string $eingabe): ?string
    {
        $name = rtrim(strtolower(trim($eingabe)), '.');
        if ($name === '' || strlen($name) > 253) {
            return null;
        }

        foreach (explode('.', $name) as $label) {
            if (preg_match('/^(\*|[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)$/', $label) !== 1) {
                return null;
            }
        }

        return $name . '.';
    }

    /**
     * Name eines Eintrags innerhalb der Zone. "@" oder leer ist der Zonenapex,
     * "www" wird zu www.<zone>. Mit Punkt muss der Name in der Zone enden.
     */
    public static function recordName(string $zone, string $eingabe): ?string
    {
        $zone = rtrim($zone, '.');
        $name = strtolower(trim($eingabe));
        if ($name === '' || $name === '@') {
            return $zone . '.';
        }

        $name = rtrim($name, '.');
        if ($name === $zone || str_ends_with($name, '.' . $zone)) {
            $voll = $name;
        } elseif (str_contains($name, '.')) {
            // Ein Name mit Punkt, der nicht in der Zone endet, ist zu doppeldeutig
            return null;
        } else {
            $voll = $name . '.' . $zone;
        }
        $fqdn = self::fqdn($voll);

        if ($fqdn === null || $fqdn !== $zone . '.' && !str_ends_with($fqdn, '.' . $zone . '.')) {
            return null;
        }

        return $fqdn;
    }

    public static function ttl(mixed $eingabe): ?int
    {
        $wert = filter_var($eingabe, FILTER_VALIDATE_INT);
        if ($wert === false || $wert < self::TTL_MIN || $wert > self::TTL_MAX) {
            return null;
        }

        return $wert;
    }

    /** Inhalt eines Eintrags in der Schreibweise, die PowerDNS erwartet, oder null. */
    public static function content(string $typ, string $inhalt): ?string
    {
        // Steuerzeichen zuerst prüfen, sonst entfernt trim() einen Zeilenumbruch am Ende
        if (preg_match('/[\x00-\x1f\x7f]/', $inhalt) === 1) {
            return null;
        }
        $inhalt = trim($inhalt);
        if ($inhalt === '') {
            return null;
        }

        switch ($typ) {
            case 'A':
                return filter_var($inhalt, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $inhalt : null;

            case 'AAAA':
                return filter_var($inhalt, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $inhalt : null;

            case 'CNAME':
            case 'NS':
                return self::fqdn($inhalt);

            case 'MX':
                if (preg_match('/^(\d{1,5}) (\S+)$/', $inhalt, $m) !== 1 || (int) $m[1] > 65535) {
                    return null;
                }
                $host = self::fqdn($m[2]);

                return $host === null ? null : (int) $m[1] . ' ' . $host;

            case 'SRV':
                if (preg_match('/^(\d{1,5}) (\d{1,5}) (\d{1,5}) (\S+)$/', $inhalt, $m) !== 1
                    || (int) $m[1] > 65535 || (int) $m[2] > 65535 || (int) $m[3] > 65535) {
                    return null;
                }
                $ziel = self::fqdn($m[4]);

                return $ziel === null ? null : (int) $m[1] . ' ' . (int) $m[2] . ' ' . (int) $m[3] . ' ' . $ziel;

            case 'TXT':
                // PowerDNS verlangt Anführungszeichen; Inhalt darf keine enthalten
                if (strlen($inhalt) > self::TXT_MAX || str_contains($inhalt, '"') || str_contains($inhalt, '\\')) {
                    return null;
                }

                // Ein Stück fasst 255 Zeichen; längere Werte (DKIM) stehen in mehreren hintereinander
                return '"' . implode('" "', str_split($inhalt, 255)) . '"';

            case 'CAA':
                return preg_match('/^(0|128) (issue|issuewild|iodef) "[^"]{1,255}"$/', $inhalt) === 1 ? $inhalt : null;

            default:
                return null;
        }
    }

    /**
     * RRset-Körper für PowerDNS. REPLACE setzt die Liste der Inhalte vollständig.
     *
     * @param list<string> $inhalte
     * @return array<string, mixed>
     */
    public static function ersetzen(string $name, string $typ, int $ttl, array $inhalte): array
    {
        return [
            'name' => $name,
            'type' => $typ,
            'ttl' => $ttl,
            'changetype' => 'REPLACE',
            'records' => array_map(
                static fn (string $c): array => ['content' => $c, 'disabled' => false],
                array_values($inhalte)
            ),
        ];
    }

    /** @return array<string, mixed> */
    public static function loeschen(string $name, string $typ): array
    {
        return ['name' => $name, 'type' => $typ, 'changetype' => 'DELETE', 'records' => []];
    }

    /**
     * Antwort der API (RRsets) in eine flache Liste je Inhalt. SOA-Einträge
     * verwaltet PowerDNS selbst und bleiben draußen.
     *
     * @param list<array<string, mixed>> $rrsets
     * @return list<array{name: string, type: string, ttl: int, content: string}>
     */
    public static function flatten(array $rrsets): array
    {
        $liste = [];
        foreach ($rrsets as $rrset) {
            $typ = (string) ($rrset['type'] ?? '');
            if ($typ === 'SOA') {
                continue;
            }
            foreach ((array) ($rrset['records'] ?? []) as $eintrag) {
                $liste[] = [
                    'name' => (string) ($rrset['name'] ?? ''),
                    'type' => $typ,
                    'ttl' => (int) ($rrset['ttl'] ?? 0),
                    'content' => (string) ($eintrag['content'] ?? ''),
                ];
            }
        }

        return $liste;
    }
}
