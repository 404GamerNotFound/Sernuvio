<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteSyncRepository;

final class ClusterHosting
{
    public const PATH = '/_sernuvio/hosting-node';
    public const CONFIG = '/etc/sernuvio/cluster-hosting.json';
    public const MAX_FILE = 8 * 1024 * 1024;
    public const MAX_MESSAGE = 12 * 1024 * 1024;

    private const SIGNATURE = 'Sernuvio hosting request v1 ';

    public static function isWorker(): bool
    {
        $role = ClusterLogin::settings()['mode'] ?? null;

        return $role === 'target' || ($role !== 'issuer' && SyncStatus::receiver() !== null);
    }

    public static function primaryOrigin(): ?string
    {
        $settings = ClusterLogin::settings();

        return ($settings['mode'] ?? null) === 'target' ? $settings['issuer'] : null;
    }

    /**
     * Die Einträge aus cluster-hosting.json, wie sie dort stehen. Ob ein Knoten
     * benutzbar ist, entscheidet nodes(); ClusterOverview zeigt auch die übrigen.
     *
     * @return array<string, array<string, mixed>> private Adresse => Eintrag
     */
    public static function configured(): array
    {
        $stat = @lstat(self::CONFIG);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== 0
            || ($stat['mode'] & 0027) !== 0 || $stat['size'] > 65536) {
            return [];
        }
        $configuration = json_decode((string) @file_get_contents(self::CONFIG), true);

        return array_filter(is_array($configuration['nodes'] ?? null) ? $configuration['nodes'] : [], is_array(...));
    }

    /** @return array<int, array{name: string, address: string, public_ip: string, origin: string, pin: string, port: int}> */
    public static function nodes(): array
    {
        $issuer = ClusterLogin::settings();
        if (($issuer['mode'] ?? null) !== 'issuer') {
            return [];
        }
        $configured = self::configured();

        $nodes = [];
        foreach ((new WebsiteSyncRepository())->servers() as $server) {
            $id = (int) $server['id'];
            $address = WebsiteSync::privateAddress((string) $server['address']);
            $node = $configured[$address ?? ''] ?? null;
            if (!is_array($node) || $address === null) {
                continue;
            }
            $origin = ClusterLogin::origin((string) ($node['origin'] ?? ''));
            $publicIp = filter_var($node['public_ip'] ?? '', FILTER_VALIDATE_IP);
            $pin = $node['pin'] ?? '';
            $port = $node['port'] ?? 8443;
            if ($origin === null || !in_array($origin, $issuer['targets'], true)
                || $publicIp === false || !is_string($pin) || !preg_match('~^sha256//[A-Za-z0-9+/]{43}=$~D', $pin)
                || !is_int($port) || $port < 1 || $port > 65535) {
                continue;
            }
            $nodes[$id] = ['name' => (string) $server['name'], 'address' => $address,
                'origin' => $origin, 'public_ip' => $publicIp, 'pin' => $pin, 'port' => $port];
        }

        return $nodes;
    }

    /** @return resource */
    /**
     * Ein Knoten als Ziel, ohne dass es um eine Webseite ginge.
     *
     * Die Leitung verlangt einen Schlüssel im richtigen Format; bei
     * serverweiten Aufträgen schlägt der Knoten ihn gar nicht erst nach, also
     * ist er bedeutungslos und wird je Anfrage neu gewürfelt. Dasselbe
     * Verfahren benutzt ClusterUpdates für die Paketpflege.
     *
     * @return array<string, mixed>
     */
    public static function serverTarget(int $serverId): array
    {
        return ['hosting_server_id' => $serverId, 'hosting_key' => bin2hex(random_bytes(32))];
    }

    public static function lock()
    {
        ClusterRuntime::requirePanelVolume();
        $lock = fopen(App::root() . '/storage/hosting.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException(t('hosting.unavailable'));
        }

        return $lock;
    }

    public static function sign(array $issuer, string $audience, string $body, int $now, string $nonce): string
    {
        $seed = base64_decode(strtr($issuer['signing_seed'], '-_', '+/'), true);
        $key = sodium_crypto_sign_seed_keypair($seed);
        $signed = self::message($issuer['origin'], $audience, $body, $now, $nonce);

        return $now . '.' . $nonce . '.' . ClusterLogin::encode(
            sodium_crypto_sign_detached($signed, sodium_crypto_sign_secretkey($key))
        );
    }

    public static function verify(array $worker, string $token, string $body, int $now): ?string
    {
        if (!preg_match('/^(\d{10})\.([a-f0-9]{64})\.([A-Za-z0-9_-]{86})$/D', $token, $matches)) {
            return null;
        }
        $issued = (int) $matches[1];
        $nonce = $matches[2];
        if ($issued < $now - 60 || $issued > $now + 15) {
            return null;
        }
        $signature = base64_decode(strtr($matches[3], '-_', '+/'), true);
        $key = base64_decode(strtr($worker['public_key'], '-_', '+/'), true);
        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || $key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !sodium_crypto_sign_verify_detached($signature,
                self::message($worker['issuer'], $worker['origin'], $body, $issued, $nonce), $key)) {
            return null;
        }

        return $nonce;
    }

    private static function message(string $issuer, string $audience, string $body, int $issued, string $nonce): string
    {
        return implode("\n", [self::SIGNATURE, $issuer, $audience, (string) $issued, $nonce, hash('sha256', $body)]);
    }

    /** Mark a verified nonce as consumed before applying the operation. */
    public static function consume(string $nonce, int $now): bool
    {
        $db = Database::connection();
        $db->prepare('DELETE FROM hosting_request_nonces WHERE expires_at < ?')->execute([$now]);
        $insert = $db->prepare(
            'INSERT INTO hosting_request_nonces (nonce, expires_at) VALUES (?, ?) ON CONFLICT (nonce) DO NOTHING'
        );
        $insert->execute([$nonce, $now + 90]);

        return $insert->rowCount() === 1;
    }

    /**
     * Einen Auftrag an einen Knoten geben.
     *
     * $connect und $timeout sind die Geduld in Sekunden. Die Vorgaben passen
     * für Aufträge, die etwas tun — ein Provisionieren darf dauern. Wer nur
     * einen Stand abfragt, setzt sie kurz: sonst hält ein abgeschalteter
     * Knoten die Seite auf, die ihn anzeigen soll.
     */
    public static function request(array $website, string $operation, array $arguments = [],
        int $connect = 4, int $timeout = 35): array
    {
        $node = self::nodes()[(int) ($website['hosting_server_id'] ?? 0)] ?? null;
        $issuer = ClusterLogin::settings();
        if ($node === null || $issuer === null || !extension_loaded('curl')) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        $body = json_encode(['operation' => $operation, 'key' => $website['hosting_key'],
            'arguments' => $arguments], JSON_THROW_ON_ERROR);
        if (strlen($body) > self::MAX_MESSAGE) {
            throw new RuntimeException(t('hosting.file_too_large'));
        }
        $auth = self::sign($issuer, $node['origin'], $body, time(), bin2hex(random_bytes(32)));
        $address = str_contains($node['address'], ':') ? '[' . $node['address'] . ']' : $node['address'];
        $connection = curl_init('https://' . $address . ':' . $node['port'] . self::PATH);
        if ($connection === false) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        $response = '';
        $configured = curl_setopt_array($connection, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Sernuvio-Hosting: ' . $auth],
            CURLOPT_CONNECTTIMEOUT => max(1, $connect), CURLOPT_TIMEOUT => max(2, $timeout),
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '',
            // The exact key is trusted out-of-band, also for the self-signed panel certificate.
            CURLOPT_PINNEDPUBLICKEY => $node['pin'], CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response): int {
                if (strlen($response) + strlen($chunk) > self::MAX_MESSAGE) {
                    return 0;
                }
                $response .= $chunk;

                return strlen($chunk);
            },
        ]);
        $sent = $configured && curl_exec($connection);
        $status = curl_getinfo($connection, CURLINFO_RESPONSE_CODE);
        curl_close($connection);
        $decoded = json_decode($response, true);
        if ($sent === false || !is_array($decoded) || !isset($decoded['ok'])) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        if ($decoded['ok'] !== true || $status !== 200 || !is_array($decoded['data'] ?? null)) {
            $message = $decoded['message'] ?? null;
            throw new RuntimeException(is_string($message) && $message !== '' ? $message : t('hosting.unavailable'));
        }

        return $decoded['data'];
    }
}
