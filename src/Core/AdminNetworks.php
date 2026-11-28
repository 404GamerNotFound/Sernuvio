<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Netze, aus denen Administratoren die Oberfläche benutzen dürfen.
 *
 * Eingabe ist eine Liste aus Adressen oder Netzen in CIDR-Schreibweise,
 * getrennt durch Zeilenumbrüche, Kommas oder Leerzeichen. IPv4 und IPv6
 * werden nur innerhalb derselben Familie verglichen: ein Netz 10.0.0.0/8
 * erlaubt keine IPv6-Adresse, auch keine IPv4-gemappte.
 */
final class AdminNetworks
{
    /** Mehr Einträge braucht niemand; die Grenze hält die Prüfung je Anfrage billig. */
    public const MAX = 50;

    /**
     * @return array{networks: list<string>, invalid: list<string>} bereinigte Netze und unlesbare Einträge
     */
    public static function parse(string $text): array
    {
        $netze = [];
        $ungueltig = [];

        foreach (preg_split('/[\s,;]+/', trim($text)) ?: [] as $eintrag) {
            if ($eintrag === '') {
                continue;
            }
            $netz = self::normalize($eintrag);
            if ($netz === null) {
                $ungueltig[] = mb_substr($eintrag, 0, 60);
                continue;
            }
            if (!in_array($netz, $netze, true)) {
                $netze[] = $netz;
            }
        }

        if (count($netze) > self::MAX) {
            $ungueltig[] = '…';
            $netze = array_slice($netze, 0, self::MAX);
        }

        return ['networks' => $netze, 'invalid' => $ungueltig];
    }

    /** Einheitliche Schreibweise "adresse/präfix", Hostbits auf null. Null bei ungültiger Eingabe. */
    public static function normalize(string $eintrag): ?string
    {
        $teile = explode('/', $eintrag);
        if (count($teile) > 2) {
            return null;
        }
        $binaer = @inet_pton($teile[0]);
        if ($binaer === false) {
            return null;
        }
        $bits = strlen($binaer) * 8;
        if (isset($teile[1])) {
            if (preg_match('/^\d{1,3}$/', $teile[1]) !== 1 || (int) $teile[1] > $bits) {
                return null;
            }
            $praefix = (int) $teile[1];
        } else {
            $praefix = $bits;
        }

        $adresse = inet_ntop(self::mask($binaer, $praefix));

        return $adresse === false ? null : $adresse . '/' . $praefix;
    }

    /** @param list<string> $networks */
    public static function contains(string $ip, array $networks): bool
    {
        foreach ($networks as $netz) {
            if (self::matches($ip, $netz)) {
                return true;
            }
        }

        return false;
    }

    public static function matches(string $ip, string $network): bool
    {
        $adresse = @inet_pton($ip);
        [$basis, $praefix] = array_pad(explode('/', $network, 2), 2, null);
        $netz = @inet_pton((string) $basis);
        if ($adresse === false || $netz === false || strlen($adresse) !== strlen($netz)) {
            return false;
        }
        $praefix = $praefix === null ? strlen($netz) * 8 : (int) $praefix;

        return self::mask($adresse, $praefix) === self::mask($netz, $praefix);
    }

    /** Loopback ist immer erlaubt: ein SSH-Tunnel bleibt der Weg zurück, wenn man sich ausgesperrt hat. */
    public static function isLoopback(string $ip): bool
    {
        return self::matches($ip, '127.0.0.0/8') || self::matches($ip, '::1/128');
    }

    private static function mask(string $binaer, int $praefix): string
    {
        $ergebnis = '';
        $laenge = strlen($binaer);
        for ($i = 0; $i < $laenge; $i++) {
            $rest = max(0, min(8, $praefix - $i * 8));
            $maske = $rest === 0 ? 0 : (0xFF << (8 - $rest)) & 0xFF;
            $ergebnis .= chr(ord($binaer[$i]) & $maske);
        }

        return $ergebnis;
    }
}
