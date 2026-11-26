<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Einmalcodes nach RFC 6238 (TOTP, SHA-1, sechs Stellen, 30 Sekunden), wie
 * Authenticator-Apps sie erzeugen. Eigene Umsetzung ohne Bibliothek.
 * Geprüft gegen die Testvektoren des RFC.
 */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const PERIOD = 30;

    /** Ein Schritt davor und danach, für Uhren, die ein wenig abweichen. */
    private const WINDOW = 1;

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $zeichen) {
            $bits .= str_pad(decbin(ord($zeichen)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $gruppe) {
            $out .= self::ALPHABET[bindec(str_pad($gruppe, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = strtoupper((string) preg_replace('/[\s=]/', '', $text));

        $bits = '';
        foreach (str_split($text) as $zeichen) {
            $wert = strpos(self::ALPHABET, $zeichen);
            if ($wert === false) {
                return '';
            }
            $bits .= str_pad(decbin($wert), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }

    /** Der sechsstellige Code für einen Zeitschritt. */
    public static function codeAt(string $key, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $zahl = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($zahl % 1000000), 6, '0', STR_PAD_LEFT);
    }

    /**
     * Prüft einen Code. Liefert den Zeitschritt, der passt, sonst null.
     * Schritte bis einschließlich $letzterSchritt sind verbraucht und werden abgelehnt.
     */
    public static function match(string $secret, string $code, int $letzterSchritt, ?int $jetzt = null): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }

        $key = self::base32Decode($secret);
        if ($key === '') {
            return null;
        }

        $aktuell = intdiv($jetzt ?? time(), self::PERIOD);
        for ($schritt = $aktuell - self::WINDOW; $schritt <= $aktuell + self::WINDOW; $schritt++) {
            if ($schritt <= $letzterSchritt) {
                continue;
            }
            if (hash_equals(self::codeAt($key, $schritt), $code)) {
                return $schritt;
            }
        }

        return null;
    }

    /** Die Adresse, die Authenticator-Apps aus einem QR-Code oder Link einlesen. */
    public static function uri(string $issuer, string $konto, string $secret): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $konto)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer);
    }
}
