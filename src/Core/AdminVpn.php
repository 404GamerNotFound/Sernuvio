<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;

/**
 * Geräte von Administratoren im WireGuard-Netz des Verbunds, über den root-Helfer sernuvio-vpn.
 *
 * Der private Schlüssel eines Geräts entsteht hier, steht einmal in der Antwort und
 * wird nirgends abgelegt; der Helfer bekommt nur den öffentlichen.
 */
final class AdminVpn
{
    public const HELPER = '/usr/local/sbin/sernuvio-vpn';
    /** Schreibt der Helfer, für alle lesbar: Namen, Adressen, öffentliche Schlüssel. */
    private const STATE = '/etc/sernuvio/admin-vpn.json';
    public const ERRORS = ['apply', 'firewalld', 'full', 'no_cluster', 'no_subnet', 'no_tools', 'request', 'root', 'state',
        'unknown_device', 'write'];

    /** Die Server des Verbunds mit ihren Adressen im VPN. @return array<string, string> Adresse => Name */
    public static function servers(): array
    {
        $server = [];
        foreach ((new WebsiteSyncRepository())->servers() as $zeile) {
            $adresse = WebsiteSync::privateAddress((string) $zeile['address']);
            if ($adresse !== null) {
                $server[$adresse] = (string) $zeile['name'];
            }
        }

        return $server;
    }

    /** @return array<string, mixed> siehe normalize() */
    public static function status(): array
    {
        return self::normalize(self::call(['action' => 'status', 'servers' => array_keys(self::servers())]));
    }

    /**
     * @param array{id: int, name: string} $besitzer
     * @param string $schluessel öffentlicher Schlüssel des Geräts; leer: Paar hier erzeugen
     * @return array{config: string, state: array<string, mixed>}
     */
    public static function add(string $name, array $besitzer, string $endpunkt, string $schluessel = ''): array
    {
        $privat = '';
        if ($schluessel === '') {
            $paar = sodium_crypto_box_keypair();
            $privat = base64_encode(sodium_crypto_box_secretkey($paar));
            $schluessel = base64_encode(sodium_crypto_box_publickey($paar));
            sodium_memzero($paar);
        }
        $daten = self::call(['action' => 'add', 'servers' => array_keys(self::servers()), 'name' => $name,
            'owner' => $besitzer['id'], 'owner_name' => $besitzer['name'], 'key' => $schluessel]);

        return ['config' => self::config($privat, (array) ($daten['new'] ?? []), $endpunkt), 'state' => self::normalize($daten)];
    }

    public static function remove(string $id): void
    {
        self::call(['action' => 'remove', 'id' => $id]);
    }

    /**
     * Geräte von Konten, die es nicht mehr gibt oder die keine Administratoren mehr
     * sind. Der Planer ruft das jede Minute auf; ohne Geräte kostet es einen Dateizugriff.
     *
     * @return list<string> Namen der entfernten Geräte
     */
    public static function prune(): array
    {
        $daten = is_readable(self::STATE) ? json_decode((string) file_get_contents(self::STATE), true) : null;
        $geraete = is_array($daten['devices'] ?? null) ? $daten['devices'] : [];
        if ($geraete === []) {
            return [];
        }
        $weg = [];
        foreach (self::orphans($geraete, (new UserRepository())->all()) as $geraet) {
            self::remove((string) $geraet['id']);
            $weg[] = (string) $geraet['name'];
        }

        return $weg;
    }

    /**
     * @param list<array<string, mixed>> $geraete
     * @param list<array<string, mixed>> $konten
     * @return list<array<string, mixed>>
     */
    public static function orphans(array $geraete, array $konten): array
    {
        $admins = [];
        foreach ($konten as $konto) {
            if (Role::isAdmin((string) $konto['role'])) {
                $admins[(int) $konto['id']] = true;
            }
        }

        return array_values(array_filter($geraete, static fn (array $g): bool => !isset($admins[(int) ($g['owner'] ?? 0)])));
    }

    /** Vorschlag für die Adresse, unter der Geräte diesen Server von außen erreichen. */
    public static function endpoint(): string
    {
        $eigen = (string) App::config('hosting.access_host', '');
        if ($eigen === '') {
            $eigen = (string) (DnsTemplates::detected()['ipv4'] ?? '');
        }

        return $eigen !== '' ? $eigen : (string) Hosting::accessHost();
    }

    public static function validEndpoint(string $wert): bool
    {
        return Hosting::isValidHostname($wert) || filter_var($wert, FILTER_VALIDATE_IP) !== false;
    }

    /** @param array<string, mixed> $neu Antwort des Helfers auf „add“ */
    public static function config(string $privat, array $neu, string $endpunkt): string
    {
        $netze = array_filter((array) ($neu['nets'] ?? []), 'is_string');

        return "[Interface]\n"
            . 'PrivateKey = ' . ($privat !== '' ? $privat : t('vpn.own_private_key')) . "\n"
            . 'Address = ' . ($neu['ip'] ?? '') . "/32\n\n[Peer]\n"
            . 'PublicKey = ' . ($neu['server_key'] ?? '') . "\n"
            . 'AllowedIPs = ' . implode(', ', [($neu['server_ip'] ?? '') . '/32', ...$netze]) . "\n"
            . 'Endpoint = ' . (str_contains($endpunkt, ':') ? '[' . $endpunkt . ']' : $endpunkt) . ':' . ($neu['port'] ?? '') . "\n"
            . "PersistentKeepalive = 25\n";
    }

    /**
     * @param array<string, mixed> $daten Antwort des Helfers
     * @return array{tools: bool, cluster: ?array{dev: string, nets: list<string>}, active: bool, firewalld: bool, port: int, subnet: string,
     *               nets: list<string>, outdated: bool,
     *               devices: list<array{id: string, name: string, owner: int, owner_name: string, ip: string, created: int, seen: int}>}
     */
    public static function normalize(array $daten): array
    {
        $texte = static fn (mixed $liste): array => is_array($liste) ? array_values(array_filter($liste, 'is_string')) : [];
        $geraete = [];
        foreach (is_array($daten['devices'] ?? null) ? $daten['devices'] : [] as $g) {
            if (is_array($g) && is_string($g['id'] ?? null) && preg_match('/^[a-f0-9]{12}$/D', $g['id']) === 1) {
                $geraete[] = ['id' => $g['id'], 'name' => (string) ($g['name'] ?? ''), 'owner' => (int) ($g['owner'] ?? 0),
                    'owner_name' => (string) ($g['owner_name'] ?? ''), 'ip' => (string) ($g['ip'] ?? ''),
                    'created' => (int) ($g['created'] ?? 0), 'seen' => (int) ($g['seen'] ?? 0)];
            }
        }
        $verbund = $daten['cluster'] ?? null;

        return [
            'tools' => ($daten['tools'] ?? false) === true,
            'cluster' => is_array($verbund) ? ['dev' => (string) ($verbund['dev'] ?? ''), 'nets' => $texte($verbund['nets'] ?? null)] : null,
            'active' => ($daten['active'] ?? false) === true,
            'firewalld' => ($daten['firewalld'] ?? false) === true,
            'port' => (int) ($daten['port'] ?? 0),
            'subnet' => (string) ($daten['subnet'] ?? ''),
            'nets' => $texte($daten['nets'] ?? null),
            'outdated' => ($daten['outdated'] ?? false) === true,
            'devices' => $geraete,
        ];
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag): array
    {
        if (!is_file(self::HELPER)) {
            throw new RuntimeException(t('vpn.error.missing'));
        }
        $ergebnis = ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            ['SERNUVIO_VPN' => json_encode($auftrag, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 60, 1048576, t('vpn.error.unknown'));
        $daten = NodeApps::lastJson($ergebnis['output']);
        $fehler = (string) ($daten['error'] ?? '');
        if ($ergebnis['code'] !== 0 || $fehler !== '' || !isset($daten['tools'])) {
            throw new RuntimeException(t('vpn.error.' . (in_array($fehler, self::ERRORS, true) ? $fehler : 'unknown')));
        }

        return $daten;
    }
}
