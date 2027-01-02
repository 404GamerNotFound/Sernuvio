<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\ClusterJoinRepository;
use Throwable;

/**
 * Neue Server mit einem Code in den Verbund aufnehmen, ihre Verbindung prüfen und sie wieder entfernen.
 *
 * Ablauf: Code anlegen (open) → der neue Server meldet sich (waiting) → ein Administrator vergleicht und bestätigt
 * (approved) → der neue Server richtet sich ein und wird über das private Netz geprüft (done).
 * Der Code allein nimmt also nichts auf. Er gehört dem ersten Server, der sich damit meldet.
 * VPN, Schlüssel und die Dateien unter /etc/sernuvio führt der root-Helfer sernuvio-cluster.
 */
final class ClusterJoin
{
    public const PATH = '/_sernuvio/join';
    public const HELPER = '/usr/local/sbin/sernuvio-cluster';
    public const SECONDS = 3600;
    public const ERRORS = ['apply', 'busy', 'firewall', 'full', 'hosting', 'is_node', 'login', 'no_kernel', 'no_subnet', 'no_tools', 'not_installed',
        'not_joined', 'overlap', 'project', 'request', 'state', 'sync', 'write'];
    private const COMMAND = 'curl -fsSL https://sernuvio.de/get.sh | sudo bash -s -- --join=';
    /** So lange darf der letzte Handschlag her sein; WireGuard erneuert ihn alle zwei Minuten. */
    private const SEEN = 200;

    /** Warum dieser Server gerade keinen aufnehmen kann, sonst leer. */
    public static function problem(): string
    {
        return match (true) {
            !is_executable(self::HELPER) => t('helper.missing', ['name' => basename(self::HELPER)]),
            ClusterRuntime::enabled() => t('cluster_join.ha'),
            ClusterLogin::origin(App::baseUrl()) === null => t('cluster_join.no_https'),
            default => '',
        };
    }

    /** @return string die Kennung der Aufnahme */
    public static function create(string $name, string $endpoint): string
    {
        $url = ClusterLogin::origin(App::baseUrl());
        $problem = self::problem();
        if ($problem !== '' || $url === null) {
            throw new RuntimeException($problem ?: t('cluster_join.no_https'));
        }
        $pin = self::shownPin($url);
        // Legt auf diesem Server das private Netz an, falls es noch keins gibt
        self::helper(['action' => 'prepare', 'origin' => $url, 'panel_port' => (int) ($_SERVER['SERVER_PORT'] ?? 8443)]);
        $id = bin2hex(random_bytes(8));
        $secret = bin2hex(random_bytes(20));
        $repo = new ClusterJoinRepository();
        $repo->prune(time() - 86400);
        $repo->create($id, $name, $endpoint, hash('sha256', $secret), Crypto::encrypt(self::encode($url, $pin, $id, $secret)), time() + self::SECONDS);

        return $id;
    }

    public static function encode(string $url, string $pin, string $id, string $secret): string
    {
        return ClusterLogin::encode(json_encode(['u' => $url, 'p' => $pin, 'i' => $id, 's' => $secret], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Dieselbe Rechnung wie compareCode() im Helfer. */
    public static function words(string $id, string $key, string $pin, string $ssh): string
    {
        return implode('-', str_split(strtoupper(substr(hash('sha256', implode("\n", [$id, $key, $pin, $ssh])), 0, 12)), 4));
    }

    /** @return list<array<string, mixed>> für die Seite; `data` ist geprüft, `command` nur, solange niemand den Code benutzt hat */
    public static function open(): array
    {
        $aus = [];
        foreach ((new ClusterJoinRepository())->all() as $z) {
            $daten = (array) json_decode((string) $z['data'], true);
            $abgelaufen = (int) $z['expires_at'] < time();
            if ($abgelaufen && $z['state'] !== 'done') {
                $z['state'] = 'expired';
            }
            $aus[] = ['id' => (string) $z['id'], 'name' => (string) $z['name'], 'state' => (string) $z['state'], 'error' => (string) $z['error'],
                'server_id' => (int) $z['server_id'], 'expires_at' => (int) $z['expires_at'], 'data' => $daten,
                'command' => $z['state'] === 'open' ? self::COMMAND . Crypto::decrypt((string) $z['code']) : '',
                'words' => isset($daten['key']) ? self::words((string) $z['id'], $daten['key'], $daten['pin'], $daten['ssh']) : ''];
        }

        return $aus;
    }

    public static function cancel(string $id): void
    {
        $repo = new ClusterJoinRepository();
        $z = $repo->find($id) ?? throw new RuntimeException(t('cluster_join.gone'));
        $adresse = (string) (json_decode((string) $z['data'], true)['config']['address'] ?? '');
        if ($z['state'] === 'approved' && $adresse !== '') {
            self::helper(['action' => 'remove', 'address' => $adresse]);
        }
        $repo->delete($id);
    }

    /** Ein Administrator hat verglichen und bestätigt: Der neue Server bekommt seinen Platz im privaten Netz. */
    public static function approve(string $id, string $publicIp): void
    {
        $repo = new ClusterJoinRepository();
        $z = $repo->find($id);
        if ($z === null || $z['state'] !== 'waiting' || (int) $z['expires_at'] < time()) {
            throw new RuntimeException(t('cluster_join.gone'));
        }
        if (filter_var($publicIp, FILTER_VALIDATE_IP) === false) {
            throw new RuntimeException(t('cluster_join.ip_invalid'));
        }
        $daten = (array) json_decode((string) $z['data'], true);
        $neu = (array) (self::helper(['action' => 'add', 'name' => (string) $z['name'], 'key' => $daten['key'], 'pin' => $daten['pin'], 'public_ip' => $publicIp,
            'panel_port' => $daten['panel_port'], 'routes' => $daten['routes']])['new'] ?? []);
        $login = ClusterLogin::settings();
        if (($login['mode'] ?? '') !== 'issuer' || !isset($neu['address'])) {
            throw new RuntimeException(t('cluster_join.error.login', ['detail' => '']));
        }
        $daten['public_ip'] = $publicIp;
        $daten['config'] = $neu + ['hub_endpoint' => (string) $z['endpoint'], 'issuer' => $login['origin'], 'public_key' => ClusterLogin::publicKey($login)];
        if (!$repo->move($id, ['waiting'], 'approved', $daten, '', time() + self::SECONDS)) {
            throw new RuntimeException(t('cluster_join.gone'));
        }
    }

    /**
     * Eine Nachricht des neuen Servers. Ohne gültigen Code gibt es immer dieselbe Antwort.
     *
     * @param array<string, mixed> $nachricht
     * @return array<string, mixed>
     */
    public static function receive(array $nachricht, string $absender): array
    {
        $repo = new ClusterJoinRepository();
        $id = is_string($nachricht['id'] ?? null) ? $nachricht['id'] : '';
        $z = preg_match('/^[a-f0-9]{16}$/D', $id) === 1 ? $repo->find($id) : null;
        if (!hash_equals((string) ($z['secret_hash'] ?? str_repeat('0', 64)), hash('sha256', is_string($nachricht['secret'] ?? null) ? $nachricht['secret'] : ''))
            || (int) $z['expires_at'] < time()) {
            throw new RuntimeException(t('cluster_join.code_invalid'));
        }
        $daten = (array) json_decode((string) $z['data'], true);
        $eingabe = is_array($nachricht['data'] ?? null) ? $nachricht['data'] : [];
        // Ab der ersten Meldung gehört der Code zu genau einem Schlüssel
        if (isset($daten['key']) && ($eingabe['key'] ?? null) !== $daten['key']) {
            throw new RuntimeException(t('cluster_join.code_used'));
        }
        if (($nachricht['step'] ?? '') === 'hello') {
            $neu = self::hello($eingabe, $absender);
            if ($z['state'] === 'open' || $z['state'] === 'waiting') {
                $repo->move($id, ['open', 'waiting'], 'waiting', $neu, '', (int) $z['expires_at']) || throw new RuntimeException(t('cluster_join.code_used'));

                return ['state' => 'waiting'];
            }
            // Nach der Bestätigung noch einmal ausgeführt: weiter, wo es stand. Verglichen wurden genau diese Angaben
            if (array_intersect_key($neu, ['pin' => 1, 'ssh' => 1, 'panel_port' => 1]) !== array_intersect_key($daten, ['pin' => 1, 'ssh' => 1, 'panel_port' => 1])) {
                throw new RuntimeException(t('cluster_join.changed'));
            }
        } elseif (!isset($daten['key'])) {
            throw new RuntimeException(t('cluster_join.code_invalid'));
        }
        if (($nachricht['step'] ?? '') === 'ready' && $z['state'] === 'approved') {
            return self::ready($repo, $id, $z, $daten);
        }

        return in_array($z['state'], ['approved', 'done'], true) ? ['state' => 'approved', 'config' => $daten['config']] : ['state' => 'waiting'];
    }

    /** @param array<string, mixed> $d @return array<string, mixed> */
    public static function hello(array $d, string $absender): array
    {
        $netze = array_values(array_filter(is_array($d['routes'] ?? null) ? array_slice($d['routes'], 0, 60) : [],
            static fn (mixed $n): bool => is_string($n) && preg_match('#^[\d.]{7,15}(/\d{1,2})?$#D', $n) === 1));
        $name = is_string($d['name'] ?? null) ? mb_substr((string) preg_replace('/[^A-Za-z0-9._-]/', '', $d['name']), 0, 100) : '';
        $ssh = is_string($d['ssh'] ?? null) ? WebsiteSync::publicKey($d['ssh']) : null;
        $port = $d['panel_port'] ?? null;
        if (!is_string($d['key'] ?? null) || preg_match('~^[A-Za-z0-9+/]{42}[AEIMQUYcgkosw048]=$~D', $d['key']) !== 1 || !ClusterHosting::validPin($d['pin'] ?? null)
            || $ssh === null || !is_int($port) || $port < 1 || $port > 65535
            || !is_string($d['fingerprint'] ?? null) || preg_match('/^(?:[A-F0-9]{2}:){31}[A-F0-9]{2}$/D', $d['fingerprint']) !== 1) {
            throw new RuntimeException(t('cluster_join.code_invalid'));
        }

        return ['host' => $name, 'key' => $d['key'], 'pin' => $d['pin'], 'fingerprint' => $d['fingerprint'], 'ssh' => $ssh, 'panel_port' => $port, 'routes' => $netze,
            'version' => is_string($d['version'] ?? null) && preg_match('/^[0-9A-Za-z.-]{1,20}$/D', $d['version']) === 1 ? $d['version'] : '',
            'from' => filter_var($absender, FILTER_VALIDATE_IP) !== false ? $absender : ''];
    }

    /** Der neue Server ist fertig. Ob es wirklich geht, zeigt erst ein Auftrag über das private Netz. */
    private static function ready(ClusterJoinRepository $repo, string $id, array $z, array $daten): array
    {
        $adresse = (string) $daten['config']['address'];
        $server = ['address' => $adresse, 'port' => WebsiteSync::DEFAULT_PORT, 'host_key' => $daten['ssh']];
        $vorhanden = $repo->serverIdAt($adresse);
        try {
            if (!WebsiteSync::probe($server)) {
                throw new RuntimeException(t('cluster_join.step_sync_failed'));
            }
            $nummer = $vorhanden ?? $repo->addServer((string) $z['name'], $adresse, WebsiteSync::DEFAULT_PORT, $daten['ssh']);
            try {
                ClusterHosting::request(ClusterHosting::serverTarget($nummer), 'server-status', [], 4, 15);
            } catch (Throwable $e) {
                $vorhanden !== null || $repo->deleteServer($nummer);
                throw $e;
            }
        } catch (RuntimeException $e) {
            $repo->move($id, ['approved'], 'approved', $daten, mb_substr($e->getMessage(), 0, 500), (int) $z['expires_at']);
            throw $e;
        }
        $repo->move($id, ['approved'], 'done', $daten, '', time() + 86400, $nummer);
        ClusterOverview::forget($nummer);
        AuditLog::record('server_added', (string) $z['name']);

        return ['state' => 'done'];
    }

    /**
     * Die Verbindung Schritt für Schritt. Was von einem gescheiterten Schritt abhängt, wird nicht mehr geprüft.
     *
     * @return list<array{step: string, state: string, text: string}> state: ok, fail oder skip
     */
    public static function check(int $id): array
    {
        $server = (new ClusterJoinRepository())->server($id) ?? throw new RuntimeException(t('cluster_join.gone'));
        $knoten = ClusterHosting::nodes()[$id] ?? null;
        $schritte = [];
        if ((int) $server['joined'] === 1) {
            $schritte['vpn'] = static function () use ($server): string {
                $stand = self::helper(['action' => 'status']);
                $gesehen = array_column($stand['nodes'] ?? [], 'seen', 'address')[$server['address']] ?? 0;
                if (!$stand['active'] || $gesehen < time() - self::SEEN) {
                    throw new RuntimeException(t($gesehen > 0 ? 'cluster_join.vpn_lost' : 'cluster_join.vpn_never', ['time' => duration_text(time() - $gesehen), 'port' => (string) $stand['port']]));
                }

                return t('cluster_join.vpn_ok', ['address' => $server['address']]);
            };
        }
        $schritte['panel'] = static function () use ($knoten, $id): string {
            $zeigt = $knoten === null ? null : ClusterHosting::presented($id);
            if ($knoten === null || $zeigt === null) {
                throw new RuntimeException(t($knoten === null ? 'servers.problem_hosting' : 'servers.reason_port'));
            }

            return $zeigt['pin'] === $knoten['pin'] ? t('cluster_join.panel_ok') : throw new RuntimeException(t('servers.reason_certificate'));
        };
        $schritte['orders'] = static function () use ($id): string {
            $stand = ClusterHosting::request(ClusterHosting::serverTarget($id), 'server-status', [], 3, 10);

            return t('cluster_join.orders_ok', ['version' => (string) ($stand['version'] ?? '?')]);
        };
        $schritte['sync'] = static fn (): string => WebsiteSync::probe($server) ? t('cluster_join.sync_ok') : throw new RuntimeException(t('cluster_join.step_sync_failed'));
        $aus = [];
        $weiter = true;
        foreach ($schritte as $name => $pruefen) {
            try {
                $aus[] = $weiter ? ['step' => $name, 'state' => 'ok', 'text' => $pruefen()] : ['step' => $name, 'state' => 'skip', 'text' => ''];
            } catch (RuntimeException $e) {
                $aus[] = ['step' => $name, 'state' => 'fail', 'text' => $e->getMessage()];
                $weiter = false;
            }
        }

        return $aus;
    }

    /** @return bool ob der entfernte Server sich selbst abgemeldet hat; sonst muss dort noch --leave laufen */
    public static function remove(int $id): bool
    {
        $repo = new ClusterJoinRepository();
        $server = $repo->server($id) ?? throw new RuntimeException(t('cluster_join.gone'));
        $belegt = $repo->usage($id);
        if (array_sum($belegt) > 0) {
            throw new RuntimeException(t('cluster_join.in_use', ['websites' => (string) $belegt['websites'], 'users' => (string) $belegt['users'], 'copies' => (string) $belegt['copies']]));
        }
        $abgemeldet = false;
        if ((int) $server['joined'] === 1) {
            try {
                $abgemeldet = ClusterHosting::request(ClusterHosting::serverTarget($id), 'cluster-leave', [], 3, 15) !== [];
            } catch (RuntimeException $e) {
                error_log('Server ' . $id . ' meldet sich nicht ab: ' . $e->getMessage());
            }
        }
        self::helper(['action' => 'remove', 'address' => (string) $server['address']]);
        $repo->deleteServer($id);
        ClusterOverview::forget($id);
        ClusterUpdates::forget();
        AuditLog::record('server_removed', (string) $server['name']);

        return $abgemeldet;
    }

    /**
     * Der Schlüssel, den Besucher unter dieser Adresse sehen: Nur daran erkennt der neue Server den richtigen Hauptserver.
     * Hinter manchem Router erreicht ein Server seine eigene öffentliche Adresse nicht, dann über die lokale.
     */
    private static function shownPin(string $url): string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        foreach ([$host . ':' . (parse_url($url, PHP_URL_PORT) ?: 443), '127.0.0.1:' . (int) ($_SERVER['SERVER_PORT'] ?? 8443)] as $ziel) {
            $s = @stream_socket_client('ssl://' . (substr_count($ziel, ':') > 1 ? '[' . $host . ']:' . substr((string) strrchr($ziel, ':'), 1) : $ziel), $nr, $text, 4, STREAM_CLIENT_CONNECT,
                stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'peer_name' => $host]]));
            $zertifikat = $s === false ? null : (stream_context_get_params($s)['options']['ssl']['peer_certificate'] ?? null);
            if ($zertifikat !== null && ($wer = ClusterHosting::identify($zertifikat)) !== null) {
                return $wer['pin'];
            }
        }
        throw new RuntimeException(t('cluster_join.no_certificate', ['address' => $url]));
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    public static function helper(array $auftrag): array
    {
        // Beim ersten Mal installiert er WireGuard, deshalb so viel Geduld
        return RootHelper::call(self::HELPER, $auftrag, 'cluster_join', self::ERRORS, 240);
    }
}
