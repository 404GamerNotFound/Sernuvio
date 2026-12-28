<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * DNS-Abfragen für die Diagnose.
 *
 * **Mit dig, wenn es da ist.** Nur dig kann einen bestimmten Nameserver fragen
 * (ob jeder eingetragene Nameserver antwortet und dieselbe Seriennummer hat),
 * und nur dig unterscheidet „gibt es nicht“ (NXDOMAIN) von „Server antwortet
 * nicht“ (SERVFAIL, Zeitüberschreitung). Ohne dig fällt die Klasse auf
 * `dns_get_record()` zurück; dann entfallen die Fragen an einzelne Server.
 *
 * Jede Antwort kommt in derselben Form, gleich woher: eine Liste von Texten,
 * wie dig sie schreibt (`10 mail.example.com.` für MX, der zusammengesetzte
 * Text für TXT, `0 issue "letsencrypt.org"` für CAA). `null` heißt: keine
 * brauchbare Antwort; `[]` heißt: Name oder Typ gibt es nicht.
 */
class DnsLookup
{
    public const TYPES = ['A', 'AAAA', 'NS', 'MX', 'TXT', 'CAA', 'SOA', 'CNAME', 'DS'];

    private ?string $dig;

    /** @param string $resolver Adresse eines Resolvers; leer = der des Systems */
    public function __construct(private readonly string $resolver = '', ?string $dig = null)
    {
        $this->dig = $dig ?? self::findDig();
    }

    /**
     * Der Resolver der Diagnose: `dns.diagnose_resolver` in der Konfiguration,
     * sonst SERNUVIO_DNS_RESOLVER, sonst der des Systems. Ein eigener Wert
     * lohnt, wenn der Server sich selbst fragt (lokaler PowerDNS als Resolver)
     * und so die eigene Zone statt der öffentlichen Sicht sähe.
     */
    public static function fromConfig(): self
    {
        $wert = trim((string) App::config('dns.diagnose_resolver', ''));
        if ($wert === '') {
            $wert = trim((string) getenv('SERNUVIO_DNS_RESOLVER'));
        }

        return new self(filter_var($wert, FILTER_VALIDATE_IP) !== false ? $wert : '');
    }

    public static function findDig(): ?string
    {
        foreach (['/usr/bin/dig', '/usr/local/bin/dig', '/bin/dig'] as $pfad) {
            if (is_file($pfad) && is_executable($pfad)) {
                return $pfad;
            }
        }

        return null;
    }

    public function canAskServers(): bool
    {
        return $this->dig !== null;
    }

    /**
     * @param string $server ein bestimmter Nameserver (Name oder Adresse), sonst der Resolver
     * @return array{status: string, records: list<string>, aa: bool}|null status wie dig: NOERROR, NXDOMAIN, SERVFAIL …
     */
    public function query(string $name, string $type, string $server = '', bool $recurse = true): ?array
    {
        if (!in_array($type, self::TYPES, true) || DnsRecords::fqdn($name) === null) {
            return null;
        }
        $ziel = $server !== '' ? $server : $this->resolver;
        if ($ziel !== '' && filter_var($ziel, FILTER_VALIDATE_IP) === false && DnsRecords::fqdn($ziel) === null) {
            return null;
        }
        if ($this->dig === null) {
            return $server !== '' ? null : self::nativeQuery($name, $type);
        }

        $args = [$this->dig, '+time=2', '+tries=1', '+noall', '+answer', '+comments'];
        if (!$recurse) {
            $args[] = '+norecurse';
        }
        if ($ziel !== '') {
            $args[] = '@' . $ziel;
        }
        array_push($args, '-q', rtrim($name, '.') . '.', '-t', $type);
        $ergebnis = ProcessRunner::run($args, null, ['PATH' => '/usr/bin:/bin', 'LC_ALL' => 'C'], 8, 262144);

        return self::parseDig($ergebnis['output'], $type);
    }

    /**
     * Ausgabe von `dig +noall +answer +comments` lesen.
     *
     * @return array{status: string, records: list<string>, aa: bool}|null
     */
    public static function parseDig(string $output, string $type): ?array
    {
        if (preg_match('/->>HEADER<<-.*status: ([A-Z]+)/', $output, $kopf) !== 1) {
            return null;
        }
        $aa = preg_match('/;; flags:([a-z ]*);/', $output, $flaggen) === 1 && in_array('aa', explode(' ', trim($flaggen[1])), true);
        $eintraege = [];
        foreach (preg_split('/\R/', $output) ?: [] as $zeile) {
            if ($zeile === '' || $zeile[0] === ';') {
                continue;
            }
            $teile = preg_split('/\s+/', trim($zeile), 5);
            if ($teile === false || count($teile) < 5 || strtoupper($teile[2]) !== 'IN' || strtoupper($teile[3]) !== $type) {
                continue;
            }
            $eintraege[] = $type === 'TXT' ? self::joinTxt($teile[4]) : trim($teile[4]);
        }

        return ['status' => $kopf[1], 'records' => $eintraege, 'aa' => $aa];
    }

    /** `"v=spf1 " "ip4:…"` → `v=spf1 ip4:…` */
    public static function joinTxt(string $rdata): string
    {
        if (preg_match_all('/"((?:[^"\\\\]|\\\\.)*)"/', $rdata, $stuecke) > 0) {
            return implode('', array_map(static fn (string $s): string => stripcslashes($s), $stuecke[1]));
        }

        return trim($rdata);
    }

    /** @return array{status: string, records: list<string>, aa: bool}|null */
    private static function nativeQuery(string $name, string $type): ?array
    {
        $konstante = ['A' => DNS_A, 'AAAA' => DNS_AAAA, 'NS' => DNS_NS, 'MX' => DNS_MX, 'TXT' => DNS_TXT,
            'CAA' => DNS_CAA, 'SOA' => DNS_SOA, 'CNAME' => DNS_CNAME][$type] ?? null;
        if ($konstante === null) {
            return null;
        }
        $antwort = @dns_get_record(rtrim($name, '.'), $konstante);
        if ($antwort === false) {
            return null;
        }
        $eintraege = [];
        foreach ($antwort as $r) {
            if (strtoupper((string) ($r['type'] ?? '')) !== $type) {
                continue;
            }
            $eintraege[] = match ($type) {
                'A' => (string) $r['ip'],
                'AAAA' => (string) $r['ipv6'],
                'NS', 'CNAME' => rtrim((string) $r['target'], '.') . '.',
                'MX' => (int) $r['pri'] . ' ' . rtrim((string) $r['target'], '.') . '.',
                'TXT' => (string) $r['txt'],
                'CAA' => (int) ($r['flags'] ?? 0) . ' ' . (string) ($r['tag'] ?? '') . ' "' . (string) ($r['value'] ?? '') . '"',
                'SOA' => rtrim((string) $r['mname'], '.') . '. ' . rtrim((string) $r['rname'], '.') . '. ' . (int) $r['serial'],
            };
        }

        return ['status' => 'NOERROR', 'records' => $eintraege, 'aa' => false];
    }
}
