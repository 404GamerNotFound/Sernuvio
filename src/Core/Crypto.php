<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** Verschlüsselt Zugangsdaten symmetrisch (libsodium secretbox). */
final class Crypto
{
    public static function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, self::key());

        return base64_encode($nonce . $cipher);
    }

    public static function decrypt(string $payload): string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Verschlüsselte Daten sind ungültig.');
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plaintext = sodium_crypto_secretbox_open($cipher, $nonce, self::key());
        if ($plaintext === false) {
            throw new RuntimeException('Entschlüsselung fehlgeschlagen. Stimmt SERNUVIO_SECRET?');
        }

        return $plaintext;
    }

    private static function key(): string
    {
        $secret = (string) App::config('secret', '');
        if (strlen($secret) < 32) {
            throw new RuntimeException('SERNUVIO_SECRET fehlt oder ist kürzer als 32 Zeichen.');
        }

        return sodium_crypto_generichash($secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }
}
