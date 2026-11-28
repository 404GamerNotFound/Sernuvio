<?php

declare(strict_types=1);

namespace Sernuvio\Core;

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
