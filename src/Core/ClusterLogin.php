<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/** Browser sign-in from one trusted Sernuvio panel to another. */
final class ClusterLogin
{
    public const CONFIG_PATH = '/etc/sernuvio/cluster-login.json';
    public const REQUEST_SECONDS = 600;
    public const ASSERTION_SECONDS = 60;
    public const SESSION_SECONDS = 900;
    private const SIGNATURE_CONTEXT = 'Sernuvio cluster login v1 ';

    public static function settings(): ?array
    {
        $settings = App::config('auth.cluster_login');

        return self::validate(is_array($settings) ? $settings : self::readFile());
    }

    private static function readFile(): array
    {
        $stat = @lstat(self::CONFIG_PATH);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || $stat['uid'] !== 0
            || ($stat['mode'] & 0027) !== 0 || $stat['size'] > 32768) {
            return [];
        }

        $json = @file_get_contents(self::CONFIG_PATH, false, null, 0, 32769);
        $settings = is_string($json) ? json_decode($json, true, 8) : null;

        return is_array($settings) ? $settings : [];
    }

    public static function canIssue(): bool
    {
        return (self::settings()['mode'] ?? null) === 'issuer';
    }

    public static function canReceive(): bool
    {
        return Security::isHttps() && Security::cookieSecure() && (self::settings()['mode'] ?? null) === 'target';
    }

    public static function origin(string $origin): ?string
    {
        if (preg_match('~^https://([a-z0-9.-]+|\[[a-f0-9:]+\])(?::([0-9]{1,5}))?$~iD', $origin, $parts) !== 1) {
            return null;
        }
        $hostname = strtolower($parts[1]);
        $port = (int) ($parts[2] ?? 443);
        if ($port < 1 || $port > 65535
            || (filter_var(trim($hostname, '[]'), FILTER_VALIDATE_IP) === false && !Hosting::isValidHostname($hostname))) {
            return null;
        }

        return 'https://' . $hostname . ($port === 443 ? '' : ':' . $port);
    }

    public static function nonceIsValid(string $nonce): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', $nonce) === 1;
    }

    public static function validate(array $config): ?array
    {
        $origin = self::origin(is_string($config['origin'] ?? null) ? $config['origin'] : '');
        if ($origin === null) {
            return null;
        }
        if (($config['mode'] ?? '') === 'target') {
            $issuer = self::origin(is_string($config['issuer'] ?? null) ? $config['issuer'] : '');
            $key = self::decode($config['public_key'] ?? null);
            if ($issuer === null || $issuer === $origin || $key === null || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                return null;
            }

            return ['mode' => 'target', 'origin' => $origin, 'issuer' => $issuer, 'public_key' => $config['public_key']];
        }
        $seed = self::decode($config['signing_seed'] ?? null);
        $targets = $config['targets'] ?? null;
        if (($config['mode'] ?? '') !== 'issuer' || $seed === null || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES
            || !is_array($targets) || !array_is_list($targets)) {
            return null;
        }
        $allowed = [];
        foreach ($targets as $value) {
            $target = is_string($value) ? self::origin($value) : null;
            if ($target === null || $target === $origin) {
                return null;
            }
            $allowed[] = $target;
        }

        return ['mode' => 'issuer', 'origin' => $origin, 'signing_seed' => $config['signing_seed'],
            'targets' => array_values(array_unique($allowed))];
    }

    /** @param array{signing_seed: string} $issuer */
    public static function publicKey(array $issuer): string
    {
        $pair = sodium_crypto_sign_seed_keypair(self::decode($issuer['signing_seed']));

        return self::encode(sodium_crypto_sign_publickey($pair));
    }

    public static function issue(array $issuer, string $audience, string $nonce, array $user, int $now): ?string
    {
        if ($issuer['mode'] !== 'issuer' || !in_array($audience, $issuer['targets'], true) || !self::nonceIsValid($nonce)
            || ($user['role'] ?? null) !== Role::CLUSTER_ADMIN || !isset($user['id'])
            || !self::validIdentity($user['email'] ?? null, $user['name'] ?? null)) {
            return null;
        }
        $claims = self::encode(json_encode([
            'issuer' => $issuer['origin'], 'audience' => $audience, 'nonce' => $nonce,
            'email' => $user['email'], 'name' => $user['name'], 'issued_at' => $now,
        ], JSON_THROW_ON_ERROR));
        $pair = sodium_crypto_sign_seed_keypair(self::decode($issuer['signing_seed']));
        $signature = sodium_crypto_sign_detached(self::SIGNATURE_CONTEXT . $claims, sodium_crypto_sign_secretkey($pair));

        return $claims . '.' . self::encode($signature);
    }

    /**
     * The callback supplies its one-time session challenge. Subsequent requests
     * verify the original assertion again and use the short cluster session lifetime.
     */
    public static function verify(array $target, string $token, int $now, ?string $nonce = null): ?array
    {
        if ($target['mode'] !== 'target' || strlen($token) > 2048 || substr_count($token, '.') !== 1) {
            return null;
        }
        [$encoded, $signed] = explode('.', $token, 2);
        $signature = self::decode($signed);
        $key = self::decode($target['public_key']);
        if ($signature === null || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, self::SIGNATURE_CONTEXT . $encoded, $key)) {
            return null;
        }
        $decoded = self::decode($encoded);
        $claims = $decoded === null ? null : json_decode($decoded, true, 8);
        if (!is_array($claims) || ($claims['issuer'] ?? null) !== $target['issuer']
            || ($claims['audience'] ?? null) !== $target['origin']
            || !is_int($claims['issued_at'] ?? null) || $claims['issued_at'] > $now + 15
            || $claims['issued_at'] + ($nonce === null ? self::SESSION_SECONDS : self::ASSERTION_SECONDS) <= $now
            || ($nonce !== null && (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])))
            || !self::validIdentity($claims['email'] ?? null, $claims['name'] ?? null)) {
            return null;
        }

        return ['id' => null, 'email' => $claims['email'], 'name' => $claims['name'], 'role' => Role::CLUSTER_ADMIN];
    }

    private static function validIdentity(mixed $email, mixed $name): bool
    {
        return is_string($email) && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && is_string($name) && preg_match('/^[^\p{Cc}]{1,80}$/uD', $name) === 1;
    }

    public static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function decode(mixed $data): ?string
    {
        if (!is_string($data) || preg_match('/^[a-zA-Z0-9_-]+$/D', $data) !== 1) {
            return null;
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);

        return $decoded !== false && self::encode($decoded) === $data ? $decoded : null;
    }
}
