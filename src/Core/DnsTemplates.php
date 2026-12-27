<?php

declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Standard-Einträge für eine Webseiten-Zone: A, AAAA, MX, SPF, DKIM, DMARC und CAA.
 * Rein gehalten: die Tests prüfen die Liste ohne Datenbank und ohne PowerDNS.
 */
final class DnsTemplates
{
    /** Ein DKIM-Schlüssel ist länger als eine TXT-Zeichenkette erlaubt. PowerDNS fügt mehrere zusammen. */
    private const DKIM_STUECK = 200;

    /**
     * @return list<array{name: string, type: string, ttl: int, content: string, prefix: string}>
     *         prefix: '' heißt "belegt, wenn überhaupt ein Eintrag dieses Typs da ist",
     *         sonst "belegt, wenn ein Inhalt mit diesem Anfang da ist" (SPF, DKIM, DMARC).
     */
    public static function build(string $zone, string $ipv4, string $ipv6, string $mailHost, ?string $dkimPublic): array
    {
        $zone = DnsRecords::zone($zone);
        if ($zone === null) {
            return [];
        }
        $name = rtrim($zone, '.');
        $ttl = DnsRecords::TTL_DEFAULT;
        $vorlagen = [];

        $add = static function (string $eintrag, string $typ, ?string $inhalt, string $prefix) use (&$vorlagen, $ttl): void {
            if ($inhalt !== null) {
                $vorlagen[] = ['name' => $eintrag, 'type' => $typ, 'ttl' => $ttl, 'content' => $inhalt, 'prefix' => $prefix];
            }
        };

        $add($zone, 'A', $ipv4 === '' ? null : DnsRecords::content('A', $ipv4), '');
        $add($zone, 'AAAA', $ipv6 === '' ? null : DnsRecords::content('AAAA', $ipv6), '');

        $mailFqdn = DnsRecords::fqdn($mailHost);
        $mx = $mailFqdn === null ? null : DnsRecords::content('MX', '10 ' . $mailHost);
        $add($zone, 'MX', $mx, '');

        // Liegt der Mailname in dieser Zone (mail.example.com), braucht er eigene Adresseinträge
        if ($mailFqdn !== null && $mailFqdn !== $zone && str_ends_with($mailFqdn, '.' . $zone)) {
            $add($mailFqdn, 'A', $ipv4 === '' ? null : DnsRecords::content('A', $ipv4), '');
            $add($mailFqdn, 'AAAA', $ipv6 === '' ? null : DnsRecords::content('AAAA', $ipv6), '');
        }

        // Mailprogramme finden den Server auch ohne Webseite (RFC 6186)
        if ($mailFqdn !== null) {
            $add('_imaps._tcp.' . $zone, 'SRV', DnsRecords::content('SRV', '0 1 993 ' . $mailHost), '');
            $add('_submission._tcp.' . $zone, 'SRV', DnsRecords::content('SRV', '0 1 587 ' . $mailHost), '');
        }

        $add($zone, 'TXT', DnsRecords::content('TXT', 'v=spf1 mx -all'), '"v=spf1');

        if ($dkimPublic !== null && $dkimPublic !== '') {
            $add(MailManager::SELECTOR . '._domainkey.' . $zone, 'TXT', self::dkimInhalt($dkimPublic), '"v=DKIM1');
        }

        $add('_dmarc.' . $zone, 'TXT', DnsRecords::content('TXT', 'v=DMARC1; p=none; rua=mailto:postmaster@' . $name), '"v=DMARC1');

        // Nur Let's Encrypt darf Zertifikate ausstellen; "issue" gilt ohne "issuewild" auch für
        // Wildcards. Ein Eintrag genügt, denn jede Vorlage ersetzt den ganzen Satz gleichen Namens.
        $add($zone, 'CAA', DnsRecords::content('CAA', '0 issue "letsencrypt.org"'), '');

        return [...$vorlagen, ...Plugins::dnsRecords($zone)];
    }

    /**
     * Vorgaben für Vorlagen und neue Zonen. Die Konfiguration (dns.ipv4, dns.ipv6, dns.mail_host,
     * dns.nameservers) gewinnt, sonst gilt, was install.sh in /etc/sernuvio/dns.json erkannt hat.
     * Private Adressen werden verworfen: sie gehören nicht in öffentliches DNS.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $erkannt
     * @return array{ipv4: string, ipv6: string, mail_host: string, nameservers: list<string>}
     */
    public static function defaults(array $config, array $erkannt): array
    {
        $wert = static fn (string $k): string => trim((string) (($config[$k] ?? '') !== '' ? $config[$k] : ($erkannt[$k] ?? '')));
        $oeffentlich = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        $v4 = $wert('ipv4');
        $v4 = filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $oeffentlich) !== false ? $v4 : '';
        $v6 = $wert('ipv6');
        $v6 = filter_var($v6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | $oeffentlich) !== false ? $v6 : '';
        $host = strtolower($wert('mail_host'));
        $host = DnsRecords::fqdn($host) !== null && str_contains($host, '.') ? rtrim($host, '.') : '';

        $ns = (array) (($config['nameservers'] ?? []) !== [] ? $config['nameservers'] : ($erkannt['nameservers'] ?? []));
        $liste = [];
        foreach ($ns as $name) {
            $fqdn = DnsRecords::fqdn((string) $name);
            if ($fqdn !== null && str_contains(rtrim($fqdn, '.'), '.')) {
                $liste[] = $fqdn;
            }
        }

        return ['ipv4' => $v4, 'ipv6' => $v6, 'mail_host' => $host, 'nameservers' => array_values(array_unique($liste))];
    }

    /** Liest /etc/sernuvio/dns.json, leer wenn es die Datei nicht gibt. @return array<string, mixed> */
    public static function detected(string $datei = '/etc/sernuvio/dns.json'): array
    {
        if (!is_readable($datei)) {
            return [];
        }
        $daten = json_decode((string) file_get_contents($datei), true);

        return is_array($daten) ? $daten : [];
    }

    /** Der DKIM-Wert in Stücke geteilt, jedes Stück in Anführungszeichen. Nur Base64-Zeichen erlaubt. */
    public static function dkimInhalt(string $publicKey): ?string
    {
        $wert = MailManager::dkimRecord($publicKey);
        if (preg_match('/^[A-Za-z0-9+\/=; .]+$/', $wert) !== 1) {
            return null;
        }

        $stuecke = str_split($wert, self::DKIM_STUECK);

        return implode(' ', array_map(static fn (string $s): string => '"' . $s . '"', $stuecke));
    }
}
