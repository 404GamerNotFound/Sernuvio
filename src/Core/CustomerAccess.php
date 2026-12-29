<?php

declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\OwnershipRepository;

/**
 * Rechte für DNS und Mail. Der Administrator darf alles. Ein Kunde darf eine Funktion
 * nur bedienen, wenn sie für sein Konto freigeschaltet ist UND die Zone bzw. Mail-Domain
 * zu einer seiner Webseiten gehört. Die Freischaltung allein reicht nicht.
 */
final class CustomerAccess
{
    public static function userId(): int
    {
        return (int) (Auth::user()['id'] ?? 0);
    }

    public static function may(string $feature): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }
        $user = Auth::user();

        return $user !== null && FeatureAccess::allows($user, $feature);
    }

    /** Gehört dem Konto eine Webseite mit diesem Namen? Ohne Namen keine Zone, keine Domain. */
    public static function ownsDomain(string $domain): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }
        $name = strtolower(rtrim(trim($domain), '.'));

        return $name !== '' && in_array($name, (new OwnershipRepository())->domainsOf(self::userId()), true);
    }

    /**
     * Darf dieses Konto eine Webseite so nennen? Mit dem Namen kämen die Postfächer und die DNS-Zone, die es dazu hier schon
     * gibt: vom Administrator angelegt oder übrig von der Webseite eines anderen Kunden. Auch eine Unterdomain in einer
     * fremden Zone geht nicht, ihre eigene Zone hätte Vorrang vor den Einträgen des Besitzers.
     */
    public static function nameProblem(string $domain, int $ownerId): ?string
    {
        $namen = new OwnershipRepository();
        $eigene = $namen->domainsOf($ownerId);
        $post = $namen->mailOwner($domain);
        if ($post !== null && $post !== $ownerId && !in_array($domain, $eigene, true)) {
            return t('hosting.name_taken', ['domain' => $domain]);
        }
        try {
            $zonen = PowerDns::fromConfig()?->zones() ?? [];
        } catch (RuntimeException $fehler) {
            // Zonen, die dieses Panel angelegt hat, stehen auch in der eigenen Tabelle
            error_log('Sernuvio: Zonen nicht prüfbar: ' . $fehler->getMessage());
            $zonen = [];
        }
        for ($name = $domain; str_contains($name, '.'); $name = substr($name, strpos($name, '.') + 1)) {
            $besitzer = $namen->zoneOwner($name . '.');
            if ($besitzer === null && !in_array($name . '.', $zonen, true)) {
                continue;
            }
            if ((int) $besitzer > 0 ? $besitzer !== $ownerId : !in_array($name, $eigene, true)) {
                return t('hosting.name_taken', ['domain' => $name]);
            }
        }

        return null;
    }

    /**
     * Darf das Konto diese DNS-Zone bedienen? Der Administrator darf jede. Ein Kunde seine eigenen
     * und die vom Administrator angelegten Zonen seiner Webseiten-Domains.
     */
    public static function ownsZone(string $zone): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }
        $besitzer = (new OwnershipRepository())->zoneOwner($zone);
        if ($besitzer !== null && $besitzer > 0) {
            return $besitzer === self::userId();
        }

        // Vom Administrator angelegt oder älter als die Zuordnung: gehört dem Kunden,
        // dessen Webseite genau diesen Namen trägt.
        return self::ownsDomain($zone);
    }
}
