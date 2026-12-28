<?php

declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Kleiner Client für die HTTP-API des eigenen PowerDNS-Servers. Sprich nur mit
 * Loopback: der API-Schlüssel darf das Gerät nicht verlassen.
 */
final class PowerDns
{
    private const SERVER = 'localhost';

    public function __construct(private readonly string $url, private readonly string $key)
    {
    }

    /** Null, solange kein Schlüssel hinterlegt oder die Adresse nicht lokal ist. */
    public static function fromConfig(): ?self
    {
        $url = rtrim((string) App::config('dns.api_url', 'http://127.0.0.1:8081'), '/');
        $datei = (string) App::config('dns.api_key_file', '/etc/sernuvio/powerdns.key');
        if (!self::validUrl($url) || !is_readable($datei)) {
            return null;
        }
        $key = trim((string) file_get_contents($datei));

        return $key === '' ? null : new self($url, $key);
    }

    public static function validUrl(string $url): bool
    {
        $teile = parse_url($url);

        return is_array($teile)
            && ($teile['scheme'] ?? '') === 'http'
            && in_array(strtolower((string) ($teile['host'] ?? '')), ['127.0.0.1', 'localhost'], true)
            && !isset($teile['user'], $teile['pass'])
            && !isset($teile['path'], $teile['query']);
    }

    /** @return list<string> Zonennamen mit Punkt am Ende */
    public function zones(): array
    {
        return array_keys($this->states());
    }

    /** @return array<string, string> Zone => Seriennummer und DNSSEC; ändert sich bei jeder Änderung */
    public function states(): array
    {
        $namen = [];
        foreach ($this->request('GET', '/zones') as $zone) {
            $namen[(string) ($zone['name'] ?? '')] = (int) ($zone['serial'] ?? 0) . (($zone['dnssec'] ?? false) === true ? 's' : '');
        }

        unset($namen['']);

        return $namen;
    }

    /** @return list<array<string, mixed>> RRsets der Zone */
    public function zone(string $name): array
    {
        $antwort = $this->request('GET', '/zones/' . rawurlencode($name));

        return array_values((array) ($antwort['rrsets'] ?? []));
    }

    /** @param list<string> $nameservers */
    public function createZone(string $name, array $nameservers): void
    {
        $this->request('POST', '/zones', [
            'name' => $name,
            'kind' => 'Native',
            'nameservers' => array_values($nameservers),
        ]);
        DnsSecondary::apply($this, $name);
    }

    public function setKind(string $zone, string $kind): void
    {
        $this->request('PUT', '/zones/' . rawurlencode($zone), ['kind' => $kind]);
    }

    /** @param list<string> $werte leer = entfernen */
    public function setMetadata(string $zone, string $art, array $werte): void
    {
        $pfad = '/zones/' . rawurlencode($zone) . '/metadata/' . $art;
        $werte === [] ? $this->request('DELETE', $pfad) : $this->request('PUT', $pfad, ['kind' => $art, 'metadata' => $werte]);
    }

    /** Den weiteren Nameservern Bescheid geben. Scheitert es, holen sie die Zone eine Minute später von selbst. */
    public function notify(string $zone): void
    {
        try {
            $this->request('PUT', '/zones/' . rawurlencode($zone) . '/notify');
        } catch (RuntimeException) {
        }
    }

    /** Erneuert die Unterschriften jede Woche samt Seriennummer, sonst blieben sie auf den weiteren Nameservern stehen. */
    public function setDnssec(string $zone, bool $an): void
    {
        $this->request('PUT', '/zones/' . rawurlencode($zone), $an ? ['dnssec' => true, 'soa_edit' => 'INCEPTION-INCREMENT', 'api_rectify' => true] : ['dnssec' => false]);
        // Dieselben NS-Einträge noch einmal schreiben erhöht die Seriennummer. Sonst holen die weiteren Nameserver die Unterschriften nicht
        foreach ($this->zone($zone)['rrsets'] ?? [] as $satz) {
            if ($satz['type'] === 'NS' && $satz['name'] === $zone) {
                $this->patch($zone, [['name' => $zone, 'type' => 'NS', 'ttl' => $satz['ttl'], 'changetype' => 'REPLACE', 'records' => $satz['records']]]);
            }
        }
        $this->notify($zone);
    }

    /** @return list<array<string, mixed>> */
    public function cryptoKeys(string $zone): array
    {
        return array_values(array_filter($this->request('GET', '/zones/' . rawurlencode($zone) . '/cryptokeys'), 'is_array'));
    }

    /** @return array<string, string> */
    public function config(): array
    {
        $aus = [];
        foreach ($this->request('GET', '/config') as $e) {
            $aus[(string) ($e['name'] ?? '')] = (string) ($e['value'] ?? '');
        }

        return $aus;
    }

    public function deleteZone(string $name): void
    {
        $this->request('DELETE', '/zones/' . rawurlencode($name));
    }

    /** @param list<array<string, mixed>> $rrsets */
    public function patch(string $name, array $rrsets): void
    {
        $this->request('PATCH', '/zones/' . rawurlencode($name), ['rrsets' => $rrsets]);
    }

    /** @return array<mixed> */
    private function request(string $methode, string $pfad, ?array $body = null): array
    {
        $ch = curl_init($this->url . '/api/v1/servers/' . self::SERVER . $pfad);
        if ($ch === false) {
            throw new RuntimeException(t('dns.unreachable'));
        }

        $kopf = ['X-API-Key: ' . $this->key, 'Accept: application/json'];
        if ($body !== null) {
            $kopf[] = 'Content-Type: application/json';
        }

        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $methode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $kopf,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        }

        $antwort = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $fehler = curl_errno($ch) !== 0;
        curl_close($ch);

        if ($fehler || $antwort === false) {
            throw new RuntimeException(t('dns.unreachable'));
        }

        $daten = json_decode((string) $antwort, true);
        $daten = is_array($daten) ? $daten : [];

        if ($status >= 400) {
            $meldung = is_string($daten['error'] ?? null) ? $daten['error'] : 'HTTP ' . $status;
            throw new RuntimeException(t('dns.api_error', ['message' => $meldung]));
        }

        return $daten;
    }
}
