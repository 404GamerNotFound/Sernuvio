<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * DNS-Diagnose einer Domain: alles, was beim Support zuerst gefragt wird,
 * auf einen Blick — NS und Delegation, ob jeder Nameserver antwortet, A/AAAA,
 * www, MX, SPF, DKIM, DMARC und CAA.
 *
 * **Gefragt wird die Welt, nicht die eigene Zone.** Was in PowerDNS steht,
 * zeigt die DNS-Seite schon; die Diagnose fragt einen Resolver, so wie es
 * ein Besucher oder ein fremder Mailserver tut. Nur so fallen die typischen
 * Fehler auf: Domain zeigt noch auf die alten Nameserver, ein Nameserver
 * antwortet nicht, A-Eintrag zeigt woandershin, zwei SPF-Einträge.
 *
 * **Was erwartet wird**, kommt aus dem Panel (`context()`): liegt die Webseite
 * hier, muss A auf die eigene Adresse zeigen; liegt die Mail-Domain hier,
 * braucht es MX, SPF, DKIM; liegt die Zone hier, muss die Delegation auf die
 * eigenen Nameserver zeigen. Ohne diese Angaben wird nur beschrieben.
 *
 * Jede Prüfung liefert ok, info, warn oder error, eine übersetzte Meldung und
 * die gefundenen Einträge. Die Klasse fragt nur DNS, schreibt nichts und
 * braucht keine Rechte — sie läuft im Webserver-Prozess.
 */
final class DnsDiagnosis
{
    public const STATES = ['ok', 'info', 'warn', 'error'];

    /** SPF zählt höchstens zehn Mechanismen, die eine weitere Abfrage auslösen (RFC 7208, 4.6.4). */
    private const SPF_LOOKUP_LIMIT = 10;

    public function __construct(private readonly DnsLookup $lookup)
    {
    }

    /**
     * Was das Panel über die Domain weiß.
     *
     * @return array{ipv4: string, ipv6: string, mail_host: string, nameservers: list<string>, website: bool,
     *     www: bool, mail: ?array{selector: string, public: string}, zone_local: bool, dns_server: bool}
     */
    public static function context(string $domain): array
    {
        $vorgaben = DnsTemplates::defaults((array) App::config('dns', []), DnsTemplates::detected());
        $kontext = $vorgaben + ['website' => false, 'www' => false, 'mail' => null, 'zone_local' => false, 'dns_server' => false];
        try {
            $seite = (new WebsiteRepository())->findByDomain($domain);
            if ($seite !== null && (int) ($seite['hosting_server_id'] ?? 0) <= 0) {
                $kontext['website'] = true;
                $kontext['www'] = in_array('www.' . $domain, Hosting::parseAliases((string) ($seite['aliases'] ?? ''), $domain), true);
            }
            $mail = (new MailRepository())->findDomainByName($domain);
            if ($mail !== null) {
                $kontext['mail'] = ['selector' => (string) ($mail['dkim_selector'] ?? ''), 'public' => (string) ($mail['dkim_public'] ?? '')];
            }
        } catch (Throwable) {
            // Ohne Datenbank bleibt es bei der Beschreibung
        }
        try {
            $api = PowerDns::fromConfig();
            $kontext['dns_server'] = $api !== null;
            $kontext['zone_local'] = $api !== null && in_array($domain, array_map(
                static fn (string $z): string => rtrim($z, '.'), $api->zones()), true);
            if ($kontext['zone_local']) {
                $kontext['ds'] = Dnssec::status($api, $domain . '.')['ds'];
            }
        } catch (Throwable) {
            $kontext['zone_local'] = false;
        }

        return $kontext;
    }

    /**
     * @param array<string, mixed> $context siehe context()
     * @return array{domain: string, servers: bool, checks: list<array{id: string, status: string, message: string, records: list<string>}>, counts: array<string, int>}
     */
    public function run(string $domain, array $context): array
    {
        $domain = strtolower(rtrim($domain, '.'));
        $pruefungen = [];
        $ns = $this->nameservers($domain, $context, $pruefungen);
        if ($ns !== null) {
            $this->serversAnswer($domain, $ns, $pruefungen);
            $this->addresses($domain, $context, $pruefungen);
            $this->mx($domain, $context, $pruefungen);
            $this->spf($domain, $context, $pruefungen);
            $this->dkim($domain, $context, $pruefungen);
            $this->dmarc($domain, $context, $pruefungen);
            $this->caa($domain, $context, $pruefungen);
            $this->dnssec($domain, $context, $pruefungen);
        }
        $zaehler = array_fill_keys(self::STATES, 0);
        foreach ($pruefungen as $p) {
            $zaehler[$p['status']]++;
        }

        return ['domain' => $domain, 'servers' => $this->lookup->canAskServers(), 'checks' => $pruefungen, 'counts' => $zaehler];
    }

    /** @param list<array<string, mixed>> $liste @param list<string> $eintraege @param array<string, mixed> $werte */
    private static function add(array &$liste, string $id, string $status, string $schluessel, array $werte = [], array $eintraege = []): void
    {
        $liste[] = ['id' => $id, 'status' => $status, 'message' => t('dnsdiag.' . $schluessel, $werte),
            'records' => array_values(array_map('strval', $eintraege))];
    }

    /** @return ?list<string> */
    private function records(string $name, string $type): ?array
    {
        $antwort = $this->lookup->query($name, $type);

        return $antwort === null || !in_array($antwort['status'], ['NOERROR', 'NXDOMAIN'], true) ? null : $antwort['records'];
    }

    private static function host(string $name): string
    {
        return strtolower(rtrim($name, '.'));
    }

    /**
     * @param array<string, mixed> $kontext
     * @param list<array<string, mixed>> $p
     * @return ?list<string> Nameserver, oder null, wenn es nicht weitergeht
     */
    private function nameservers(string $domain, array $kontext, array &$p): ?array
    {
        $antwort = $this->lookup->query($domain, 'NS');
        if ($antwort === null || !in_array($antwort['status'], ['NOERROR', 'NXDOMAIN'], true)) {
            self::add($p, 'ns', 'error', 'ns_failed', ['status' => $antwort['status'] ?? 'timeout']);

            return null;
        }
        if ($antwort['status'] === 'NXDOMAIN') {
            self::add($p, 'ns', 'error', 'ns_nxdomain', ['domain' => $domain]);

            return null;
        }
        $namen = array_values(array_unique(array_map([self::class, 'host'], $antwort['records'])));
        sort($namen);
        if ($namen === []) {
            // Eine Unterdomain hat oft keine eigenen NS-Einträge; dann gilt die Zone darüber
            self::add($p, 'ns', 'info', 'ns_inherited', ['domain' => $domain]);

            return [];
        }
        $eigene = array_map([self::class, 'host'], (array) $kontext['nameservers']);
        if (($kontext['zone_local'] ?? false) && $eigene !== []) {
            $gemeinsam = array_intersect($namen, $eigene);
            if ($gemeinsam === []) {
                self::add($p, 'ns', 'error', 'ns_foreign', ['expected' => implode(', ', $eigene)], $namen);
            } elseif (count($gemeinsam) < count($namen) || count($gemeinsam) < count($eigene)) {
                self::add($p, 'ns', 'warn', 'ns_partial', ['expected' => implode(', ', $eigene)], $namen);
            } else {
                self::add($p, 'ns', 'ok', 'ns_ok_local', ['count' => count($namen)], $namen);
            }
        } elseif (($kontext['dns_server'] ?? false) && $eigene !== [] && array_intersect($namen, $eigene) !== []) {
            // Zeigt auf die Nameserver hier, aber hier gibt es die Zone nicht: jede Abfrage scheitert
            self::add($p, 'ns', 'error', 'ns_here_no_zone', [], $namen);
        } elseif (count($namen) < 2) {
            self::add($p, 'ns', 'warn', 'ns_single', [], $namen);
        } else {
            self::add($p, 'ns', 'ok', 'ns_ok', ['count' => count($namen)], $namen);
        }

        return $namen;
    }

    /**
     * Jeden Nameserver selbst fragen, ohne Rekursion: antwortet er, und zwar
     * maßgeblich (aa), und haben alle dieselbe Seriennummer?
     *
     * @param list<string> $namen @param list<array<string, mixed>> $p
     */
    private function serversAnswer(string $domain, array $namen, array &$p): void
    {
        if ($namen === []) {
            return;
        }
        if (!$this->lookup->canAskServers()) {
            self::add($p, 'ns_answer', 'info', 'ns_answer_skipped');

            return;
        }
        $zeilen = [];
        $fehler = [];
        $serien = [];
        foreach ($namen as $name) {
            $adressen = $this->records($name, 'A') ?? [];
            $adressen = array_values(array_filter($adressen, static fn (string $a): bool => filter_var($a, FILTER_VALIDATE_IP) !== false));
            if ($adressen === []) {
                $fehler[] = $name;
                $zeilen[] = $name . ' — ' . t('dnsdiag.no_address');
                continue;
            }
            $antwort = $this->lookup->query($domain, 'SOA', $adressen[0], false);
            if ($antwort === null || $antwort['status'] !== 'NOERROR' || $antwort['records'] === []) {
                $fehler[] = $name;
                $zeilen[] = $name . ' (' . $adressen[0] . ') — ' . t('dnsdiag.no_answer');
                continue;
            }
            if (!$antwort['aa']) {
                $fehler[] = $name;
                $zeilen[] = $name . ' (' . $adressen[0] . ') — ' . t('dnsdiag.not_authoritative');
                continue;
            }
            $teile = preg_split('/\s+/', $antwort['records'][0]) ?: [];
            $serie = $teile[2] ?? '?';
            $serien[$serie] = true;
            $zeilen[] = $name . ' (' . $adressen[0] . ') — ' . t('dnsdiag.serial', ['serial' => $serie]);
        }
        if ($fehler !== []) {
            self::add($p, 'ns_answer', 'error', 'ns_answer_failed', ['servers' => implode(', ', $fehler)], $zeilen);
        } elseif (count($serien) > 1) {
            self::add($p, 'ns_answer', 'warn', 'ns_serial_differs', [], $zeilen);
        } else {
            self::add($p, 'ns_answer', 'ok', 'ns_answer_ok', [], $zeilen);
        }
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    private function addresses(string $domain, array $k, array &$p): void
    {
        $a = array_values(array_filter($this->records($domain, 'A') ?? [], static fn (string $x): bool => filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false));
        $aaaa = array_values(array_filter($this->records($domain, 'AAAA') ?? [], static fn (string $x): bool => filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false));
        $hier = (bool) ($k['website'] ?? false);
        $v4 = (string) ($k['ipv4'] ?? '');
        $v6 = (string) ($k['ipv6'] ?? '');

        if ($a === [] && $aaaa === []) {
            self::add($p, 'a', $hier ? 'error' : 'warn', 'a_missing');
        } elseif ($a === []) {
            self::add($p, 'a', $hier ? 'warn' : 'info', 'a_only_ipv6', [], $aaaa);
        } elseif ($hier && $v4 !== '' && !in_array($v4, $a, true)) {
            self::add($p, 'a', 'error', 'a_elsewhere', ['ip' => $v4], $a);
        } elseif ($hier && $v4 !== '' && count($a) > 1) {
            self::add($p, 'a', 'warn', 'a_extra', ['ip' => $v4], $a);
        } else {
            self::add($p, 'a', 'ok', $hier && $v4 !== '' ? 'a_ok_here' : 'a_ok', [], $a);
        }

        if ($hier && $v6 !== '' && $aaaa === []) {
            self::add($p, 'aaaa', 'info', 'aaaa_missing', ['ip' => $v6]);
        } elseif ($hier && $aaaa !== [] && ($v6 === '' || !in_array(self::ipv6($v6), array_map([self::class, 'ipv6'], $aaaa), true))) {
            self::add($p, 'aaaa', 'warn', $v6 === '' ? 'aaaa_unexpected' : 'aaaa_elsewhere', ['ip' => $v6], $aaaa);
        } elseif ($aaaa !== []) {
            self::add($p, 'aaaa', 'ok', 'aaaa_ok', [], $aaaa);
        }

        if ($hier) {
            $www = 'www.' . $domain;
            $antwort = array_merge($this->records($www, 'A') ?? [], $this->records($www, 'AAAA') ?? []);
            if ($antwort === []) {
                self::add($p, 'www', ($k['www'] ?? false) ? 'warn' : 'info', 'www_missing', ['name' => $www]);
            } else {
                self::add($p, 'www', 'ok', 'www_ok', ['name' => $www], array_values(array_unique($antwort)));
            }
        }
    }

    private static function ipv6(string $ip): string
    {
        $bin = @inet_pton($ip);

        return $bin === false ? $ip : (string) inet_ntop($bin);
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    private function mx(string $domain, array $k, array &$p): void
    {
        $mail = $k['mail'] ?? null;
        $eintraege = $this->records($domain, 'MX');
        if ($eintraege === null) {
            self::add($p, 'mx', 'warn', 'lookup_failed', ['type' => 'MX']);

            return;
        }
        $ziele = [];
        foreach ($eintraege as $e) {
            $teile = preg_split('/\s+/', trim($e)) ?: [];
            if (count($teile) === 2) {
                $ziele[] = self::host($teile[1]);
            }
        }
        if ($ziele === ['']) {
            self::add($p, 'mx', $mail !== null ? 'error' : 'info', 'mx_null', [], $eintraege);

            return;
        }
        if ($ziele === []) {
            self::add($p, 'mx', $mail !== null ? 'error' : 'info', $mail !== null ? 'mx_missing' : 'mx_none');

            return;
        }
        $eigen = (string) ($k['mail_host'] ?? '');
        if ($mail === null && $eigen !== '' && in_array(self::host($eigen), $ziele, true)) {
            self::add($p, 'mx', 'warn', 'mx_here_unconfigured', ['host' => $eigen], $eintraege);

            return;
        }
        if ($mail === null) {
            self::add($p, 'mx', 'info', 'mx_external', [], $eintraege);

            return;
        }
        $ohne = [];
        foreach ($ziele as $ziel) {
            if (array_merge($this->records($ziel, 'A') ?? [], $this->records($ziel, 'AAAA') ?? []) === []) {
                $ohne[] = $ziel;
            }
        }
        if ($ohne !== []) {
            self::add($p, 'mx', 'error', 'mx_unresolvable', ['hosts' => implode(', ', $ohne)], $eintraege);
        } elseif ($eigen !== '' && !in_array(self::host($eigen), $ziele, true)) {
            self::add($p, 'mx', 'warn', 'mx_elsewhere', ['host' => $eigen], $eintraege);
        } else {
            self::add($p, 'mx', 'ok', 'mx_ok', [], $eintraege);
        }
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    private function spf(string $domain, array $k, array &$p): void
    {
        $mail = ($k['mail'] ?? null) !== null;
        $txt = $this->records($domain, 'TXT');
        if ($txt === null) {
            self::add($p, 'spf', 'warn', 'lookup_failed', ['type' => 'TXT']);

            return;
        }
        $spf = array_values(array_filter($txt, static fn (string $t): bool => preg_match('/^v=spf1(\s|$)/i', trim($t)) === 1));
        if (count($spf) > 1) {
            self::add($p, 'spf', 'error', 'spf_multiple', [], $spf);

            return;
        }
        if ($spf === []) {
            self::add($p, 'spf', $mail ? 'warn' : 'info', $mail ? 'spf_missing' : 'spf_missing_nomail');

            return;
        }
        $analyse = self::analyzeSpf($spf[0]);
        $v4 = (string) ($k['ipv4'] ?? '');
        if ($analyse['all'] === '+') {
            self::add($p, 'spf', 'error', 'spf_pass_all', [], $spf);
        } elseif ($analyse['lookups'] > self::SPF_LOOKUP_LIMIT) {
            self::add($p, 'spf', 'error', 'spf_too_many_lookups', ['count' => $analyse['lookups']], $spf);
        } elseif ($analyse['all'] === null && !$analyse['redirect']) {
            self::add($p, 'spf', 'warn', 'spf_no_all', [], $spf);
        } elseif ($analyse['all'] === '?') {
            self::add($p, 'spf', 'warn', 'spf_neutral', [], $spf);
        } elseif ($mail && $v4 !== '' && !in_array($v4, $analyse['ip4'], true) && !$analyse['a'] && !$analyse['mx']
            && !$analyse['include'] && !$analyse['redirect']) {
            self::add($p, 'spf', 'warn', 'spf_server_missing', ['ip' => $v4], $spf);
        } else {
            self::add($p, 'spf', 'ok', 'spf_ok', ['all' => ($analyse['all'] ?? '') . 'all'], $spf);
        }
    }

    /**
     * Ein SPF-Eintrag in seine Teile: Abschluss (all), Abfragen, erlaubte Adressen.
     *
     * @return array{all: ?string, lookups: int, ip4: list<string>, a: bool, mx: bool, include: bool, redirect: bool}
     */
    public static function analyzeSpf(string $record): array
    {
        $ergebnis = ['all' => null, 'lookups' => 0, 'ip4' => [], 'a' => false, 'mx' => false, 'include' => false, 'redirect' => false];
        foreach (preg_split('/\s+/', strtolower(trim($record))) ?: [] as $begriff) {
            if ($begriff === '' || $begriff === 'v=spf1') {
                continue;
            }
            $qualifier = in_array($begriff[0], ['+', '-', '~', '?'], true) ? $begriff[0] : '+';
            $kern = in_array($begriff[0], ['+', '-', '~', '?'], true) ? substr($begriff, 1) : $begriff;
            if ($kern === 'all') {
                $ergebnis['all'] = $qualifier;
                continue;
            }
            if (str_starts_with($kern, 'redirect=')) {
                $ergebnis['redirect'] = true;
                $ergebnis['lookups']++;
                continue;
            }
            $name = (string) preg_replace('/[:\/].*$/', '', $kern);
            if (in_array($name, ['include', 'a', 'mx', 'ptr', 'exists'], true)) {
                $ergebnis['lookups']++;
            }
            if ($qualifier === '+') {
                if ($name === 'ip4') {
                    $ergebnis['ip4'][] = (string) preg_replace('#/32$#', '', substr($kern, 4));
                }
                $ergebnis['a'] = $ergebnis['a'] || $name === 'a';
                $ergebnis['mx'] = $ergebnis['mx'] || $name === 'mx';
                $ergebnis['include'] = $ergebnis['include'] || $name === 'include';
            }
        }

        return $ergebnis;
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    private function dkim(string $domain, array $k, array &$p): void
    {
        $mail = $k['mail'] ?? null;
        if ($mail === null) {
            return;
        }
        if ($mail['selector'] === '' || $mail['public'] === '') {
            self::add($p, 'dkim', 'warn', 'dkim_no_key');

            return;
        }
        $name = $mail['selector'] . '._domainkey.' . $domain;
        $txt = $this->records($name, 'TXT');
        $stand = MailManager::evaluateDkimDns($txt === null ? false : array_map(static fn (string $t): array => ['txt' => $t], $txt), $mail['public']);
        match ($stand) {
            'verified' => self::add($p, 'dkim', 'ok', 'dkim_ok', ['name' => $name]),
            'missing' => self::add($p, 'dkim', 'error', 'dkim_missing', ['name' => $name]),
            'mismatch' => self::add($p, 'dkim', 'error', 'dkim_mismatch', ['name' => $name], $txt ?? []),
            default => self::add($p, 'dkim', 'warn', 'lookup_failed', ['type' => 'DKIM']),
        };
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    private function dmarc(string $domain, array $k, array &$p): void
    {
        $mail = ($k['mail'] ?? null) !== null;
        $txt = $this->records('_dmarc.' . $domain, 'TXT');
        if ($txt === null) {
            self::add($p, 'dmarc', 'warn', 'lookup_failed', ['type' => 'DMARC']);

            return;
        }
        $dmarc = array_values(array_filter($txt, static fn (string $t): bool => preg_match('/^v=DMARC1\s*(;|$)/i', trim($t)) === 1));
        if (count($dmarc) > 1) {
            self::add($p, 'dmarc', 'error', 'dmarc_multiple', [], $dmarc);

            return;
        }
        if ($dmarc === []) {
            self::add($p, 'dmarc', $mail ? 'warn' : 'info', 'dmarc_missing');

            return;
        }
        $policy = preg_match('/(?:^|;)\s*p\s*=\s*([a-z]+)/i', $dmarc[0], $treffer) === 1 ? strtolower($treffer[1]) : '';
        match ($policy) {
            'reject', 'quarantine' => self::add($p, 'dmarc', 'ok', 'dmarc_ok', ['policy' => $policy], $dmarc),
            'none' => self::add($p, 'dmarc', 'info', 'dmarc_none', [], $dmarc),
            default => self::add($p, 'dmarc', 'error', 'dmarc_invalid', [], $dmarc),
        };
    }

    /** @param array<string, mixed> $k @param list<array<string, mixed>> $p */
    /** Steht oben ein DS, muss die Zone passend unterschrieben sein; sonst ist sie für viele Menschen weg. */
    private function dnssec(string $domain, array $k, array &$p): void
    {
        $oben = $this->lookup->canAskServers() ? $this->records($domain, 'DS') : null;
        if ($oben === null) {
            return;
        }
        $hier = $k['ds'] ?? null;
        if ($hier === null) {
            // Die Zone liegt woanders: nur beschreiben
            self::add($p, 'dnssec', $oben === [] ? 'info' : 'ok', $oben === [] ? 'dnssec_off' : 'dnssec_ds', [], $oben);

            return;
        }
        $stand = Dnssec::state($oben, $hier);
        self::add($p, 'dnssec', ['off' => 'info', 'pending' => 'warn', 'ok' => 'ok', 'broken' => 'error'][$stand] ?? 'info', 'dnssec_' . $stand, [], $stand === 'pending' ? $hier : $oben);
    }

    private function caa(string $domain, array $k, array &$p): void
    {
        // CAA gilt auch von oben: ohne eigenen Eintrag zählt der der Elternzone
        $name = $domain;
        $eintraege = [];
        $gefundenBei = $domain;
        while (substr_count($name, '.') >= 1) {
            $antwort = $this->records($name, 'CAA');
            if ($antwort === null) {
                self::add($p, 'caa', 'warn', 'lookup_failed', ['type' => 'CAA']);

                return;
            }
            if ($antwort !== []) {
                $eintraege = $antwort;
                $gefundenBei = $name;
                break;
            }
            $name = substr($name, strpos($name, '.') + 1);
        }
        if ($eintraege === []) {
            self::add($p, 'caa', 'ok', 'caa_none');

            return;
        }
        $aussteller = [];
        foreach ($eintraege as $e) {
            if (preg_match('/^\d+\s+issue\s+"([^"]*)"/i', trim($e), $t) === 1) {
                $aussteller[] = strtolower(trim(explode(';', $t[1])[0]));
            }
        }
        if ($aussteller === []) {
            self::add($p, 'caa', 'ok', 'caa_no_issue', ['name' => $gefundenBei], $eintraege);
        } elseif (in_array('letsencrypt.org', $aussteller, true)) {
            self::add($p, 'caa', 'ok', 'caa_le', ['name' => $gefundenBei], $eintraege);
        } else {
            self::add($p, 'caa', ($k['website'] ?? false) ? 'error' : 'warn', 'caa_blocks_le', ['name' => $gefundenBei], $eintraege);
        }
    }
}
