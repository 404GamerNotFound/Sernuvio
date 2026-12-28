<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * DNSSEC einer Zone. PowerDNS erzeugt den Schlüssel und unterschreibt selbst; gültig wird es erst, wenn der Registrar den
 * DS-Eintrag (oder bei .de den DNSKEY) in die Zone darüber einträgt. Umgekehrt muss er dort weg sein, bevor man es
 * ausschaltet: Sonst löst kein prüfender Resolver die Domain mehr auf.
 */
final class Dnssec
{
    /** @return array{enabled: bool, ds: list<string>, dnskey: list<string>} */
    public static function status(PowerDns $api, string $zone): array
    {
        $ds = $schluessel = [];
        foreach ($api->cryptoKeys($zone) as $k) {
            if (($k['active'] ?? false) !== true) {
                continue;
            }
            $schluessel[] = (string) ($k['dnskey'] ?? '');
            foreach ((array) ($k['ds'] ?? []) as $eintrag) {
                // Verfahren 1 (SHA-1) nehmen Registrare nicht mehr an
                if (is_string($eintrag) && (explode(' ', $eintrag)[2] ?? '') !== '1') {
                    $ds[] = $eintrag;
                }
            }
        }

        return ['enabled' => $schluessel !== [], 'ds' => $ds, 'dnskey' => array_values(array_filter($schluessel))];
    }

    /**
     * Passt, was in der Zone darüber steht? Rein.
     *
     * @param list<string>|null $oben DS-Einträge der Elternzone, null wenn nicht abfragbar
     * @param list<string> $hier
     * @return string off · pending (hier an, oben fehlt es) · ok · broken (oben steht ein DS, zu dem hier nichts passt) · unknown
     */
    public static function state(?array $oben, array $hier): string
    {
        if ($oben === null) {
            return $hier === [] ? 'off' : 'unknown';
        }
        // dig trennt lange Prüfsummen mit Leerzeichen, PowerDNS nicht
        $rein = static function (string $ds): string {
            $teile = preg_split('/\s+/', strtolower(trim($ds))) ?: [];

            return implode(' ', array_slice($teile, 0, 3)) . ' ' . implode('', array_slice($teile, 3));
        };
        $oben = array_map($rein, $oben);

        return match (true) {
            $oben === [] => $hier === [] ? 'off' : 'pending',
            array_intersect($oben, array_map($rein, $hier)) !== [] => 'ok',
            default => 'broken',
        };
    }
}
