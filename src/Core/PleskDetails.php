<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Was der Plesk-Umzug über Dateien, Datenbanken und Postfächer hinaus
 * mitnimmt: DNS-Zone, Kunde und Paket. Rein und ohne Netz, damit die Tests
 * die Umrechnung ohne Plesk-Server prüfen.
 *
 * Bewusst nicht übernommen: Zertifikate. In Plesk sind es fast immer
 * Let's-Encrypt-Zertifikate, die sich nach dem Umstellen in Minuten neu
 * ausstellen lassen; ein eigener Pfad für fremde Schlüssel bräuchte einen
 * eigenen Weg durch Webserver-Konfiguration und Zertifikatshelfer.
 */
final class PleskDetails
{
    /** Plesk-Paketgrenze → Sernuvio-Paketgrenze, mit Teiler (Bytes → MB). */
    public const LIMIT_MAP = [
        'disk_space' => ['max_disk_mb', 1048576],
        'max_traffic' => ['max_traffic_mb', 1048576],
        'max_db' => ['max_databases', 1],
        'max_site' => ['max_websites', 1],
        'max_box' => ['max_mailboxes', 1],
        'mbox_quota' => ['mailbox_quota_mb', 1048576],
    ];

    /** Typen, die übernommen werden. NS und SOA setzt dieser Server selbst. */
    private const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA'];

    /**
     * DNS-Einträge je Plesk-Domain-ID: Zeilen „dom_id, type, host, val, opt".
     *
     * @return array<int, list<array{type: string, host: string, val: string, opt: string}>>
     */
    public static function parseDns(string $output): array
    {
        $zonen = [];
        foreach (self::rows($output, 5) as [$domId, $typ, $host, $wert, $opt]) {
            $zonen[(int) $domId][] = ['type' => strtoupper(trim($typ)), 'host' => strtolower(trim($host)),
                'val' => trim($wert), 'opt' => trim($opt)];
        }

        return $zonen;
    }

    /** @return list<string> die IP-Adressen des Plesk-Servers */
    public static function parseIps(string $output): array
    {
        $ips = [];
        foreach (explode("\n", str_replace("\r", '', $output)) as $zeile) {
            $ip = trim($zeile);
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[] = strtolower($ip);
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * Kunde je Plesk-Domain-ID: Zeilen „dom_id, login, name, email, type".
     * Domains des Plesk-Administrators haben keinen Kunden.
     *
     * @return array<int, array{login: string, name: string, email: string}>
     */
    public static function parseCustomers(string $output): array
    {
        $kunden = [];
        foreach (self::rows($output, 5) as [$domId, $login, $name, $email, $typ]) {
            $email = strtolower(trim($email));
            if ($typ === 'admin' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || strlen($email) > 254) {
                continue;
            }
            $name = trim($name) !== '' ? trim($name) : trim($login);
            $kunden[(int) $domId] = ['login' => mb_substr(trim($login), 0, 60), 'name' => mb_substr($name, 0, 100),
                'email' => $email];
        }

        return $kunden;
    }

    /**
     * Paket je Plesk-Domain-ID, mit umgerechneten Grenzen.
     * $plans: Zeilen „dom_id, plan_id, plan_name"; $limits: „plan_id, element, value".
     * Plesk schreibt -1 für „unbegrenzt", Sernuvio 0.
     *
     * @return array<int, array{name: string, limits: array<string, int>}>
     */
    public static function parsePlans(string $plans, string $limits): array
    {
        $grenzen = [];
        foreach (self::rows($limits, 3) as [$planId, $element, $wert]) {
            if (!isset(self::LIMIT_MAP[$element]) || preg_match('/^-?\d{1,20}$/D', trim($wert)) !== 1) {
                continue;
            }
            [$feld, $teiler] = self::LIMIT_MAP[$element];
            $zahl = (int) trim($wert);
            $grenzen[(int) $planId][$feld] = $zahl <= 0 ? 0 : max(1, intdiv($zahl, $teiler));
        }

        $pakete = [];
        foreach (self::rows($plans, 3) as [$domId, $planId, $name]) {
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 80) {
                continue;
            }
            $pakete[(int) $domId] = ['name' => $name, 'limits' => $grenzen[(int) $planId] ?? []];
        }

        return $pakete;
    }

    /**
     * Die Plesk-Einträge einer Zone als RRsets für PowerDNS. Adressen des alten
     * Servers werden durch die dieses Servers ersetzt, auch in SPF-Einträgen.
     * DKIM-Schlüssel des alten Servers bleiben draußen: sie passen nicht zu
     * dem Schlüssel, mit dem dieser Server signiert.
     *
     * @param list<array{type: string, host: string, val: string, opt: string}> $records
     * @param list<string> $oldIps
     * @return array{rrsets: list<array<string, mixed>>, skipped: list<string>, replaced: int}
     */
    public static function rrsets(string $zone, array $records, array $oldIps, string $ipv4, string $ipv6): array
    {
        $alt = array_flip(array_map('strtolower', $oldIps));
        $gruppen = [];
        $ausgelassen = [];
        $ersetzt = 0;

        foreach ($records as $eintrag) {
            $typ = $eintrag['type'];
            if (in_array($typ, ['NS', 'SOA', 'PTR'], true)) {
                continue;
            }
            $beschreibung = $typ . ' ' . $eintrag['host'] . ' ' . $eintrag['val'];
            if (!in_array($typ, self::DNS_TYPES, true)) {
                $ausgelassen[] = $beschreibung;
                continue;
            }
            $name = DnsRecords::recordName($zone, $eintrag['host']);
            if ($name === null || ($typ === 'TXT' && str_contains($name, '._domainkey.'))) {
                $ausgelassen[] = $beschreibung;
                continue;
            }

            $wert = $eintrag['val'];
            if (($typ === 'A' || $typ === 'AAAA') && isset($alt[strtolower($wert)])) {
                $neu = $typ === 'A' ? $ipv4 : $ipv6;
                if ($neu === '') {
                    $ausgelassen[] = $beschreibung;
                    continue;
                }
                $wert = $neu;
                $ersetzt++;
            } elseif ($typ === 'TXT') {
                $vorher = $wert;
                $wert = (string) preg_replace_callback('/\b(ip4|ip6):([0-9a-fA-F:.]+)/', static function (array $m) use ($alt, $ipv4, $ipv6): string {
                    if (!isset($alt[strtolower($m[2])])) {
                        return $m[0];
                    }
                    $neu = $m[1] === 'ip4' ? $ipv4 : $ipv6;

                    return $neu === '' ? $m[0] : $m[1] . ':' . $neu;
                }, $wert);
                $ersetzt += $vorher !== $wert ? 1 : 0;
            }

            $inhalt = match ($typ) {
                'MX' => DnsRecords::content('MX', $eintrag['opt'] . ' ' . $wert),
                'SRV' => DnsRecords::content('SRV', $eintrag['opt'] . ' ' . $wert),
                'CAA' => DnsRecords::content('CAA', $eintrag['opt'] . ' ' . $wert),
                default => DnsRecords::content($typ, $wert),
            };
            if ($inhalt === null) {
                $ausgelassen[] = $beschreibung;
                continue;
            }
            $gruppen[$name . ' ' . $typ]['name'] = $name;
            $gruppen[$name . ' ' . $typ]['type'] = $typ;
            $gruppen[$name . ' ' . $typ]['contents'][$inhalt] = true;
        }

        // Ein CNAME verträgt keine anderen Einträge mit demselben Namen
        $namenMitAnderem = [];
        foreach ($gruppen as $gruppe) {
            if ($gruppe['type'] !== 'CNAME') {
                $namenMitAnderem[$gruppe['name']] = true;
            }
        }

        $rrsets = [];
        foreach ($gruppen as $gruppe) {
            $inhalte = array_keys($gruppe['contents']);
            if ($gruppe['type'] === 'CNAME' && (isset($namenMitAnderem[$gruppe['name']]) || count($inhalte) > 1)) {
                $ausgelassen[] = 'CNAME ' . $gruppe['name'] . ' ' . implode(', ', $inhalte);
                continue;
            }
            $rrsets[] = DnsRecords::ersetzen($gruppe['name'], $gruppe['type'], DnsRecords::TTL_DEFAULT, $inhalte);
        }

        return ['rrsets' => $rrsets, 'skipped' => $ausgelassen, 'replaced' => $ersetzt];
    }

    /** @return list<list<string>> */
    private static function rows(string $output, int $columns): array
    {
        $rows = [];
        foreach (explode("\n", str_replace("\r", '', $output)) as $line) {
            if ($line === '') {
                continue;
            }
            $cells = explode("\t", $line);
            if (count($cells) === $columns) {
                $rows[] = array_map(static fn (string $cell): string => $cell === 'NULL' ? '' : $cell, $cells);
            }
        }

        return $rows;
    }
}
