<?php

declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Hosting;
use Sernuvio\Core\Repository;

/** Wem gehören DNS-Zonen, und welche Domains hat ein Kunde über seine Webseiten. */
final class OwnershipRepository extends Repository
{
    /** Wie domainsOf(), bei einem Wiederverkäufer samt seinen Kunden. Für Kontingente, nie für Rechte. @return list<string> */
    public function domainsOfGroup(int $userId): array
    {
        $namen = $this->domainsOf($userId);
        foreach ($this->fetchAll('SELECT id FROM users WHERE reseller_id = ?', [$userId]) as $kunde) {
            array_push($namen, ...$this->domainsOf((int) $kunde['id']));
        }

        return array_values(array_unique($namen));
    }

    /** @return list<string> Domains und Aliasnamen aller Webseiten dieses Kontos, klein geschrieben */
    public function domainsOf(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        $namen = [];
        foreach ($this->fetchAll('SELECT domain, aliases FROM websites WHERE owner_id = ?', [$userId]) as $zeile) {
            $namen[] = strtolower((string) $zeile['domain']);
            // Wie überall: Leerzeichen und Komma trennen (Hosting::parseAliases)
            foreach (Hosting::parseAliases((string) $zeile['aliases'], strtolower((string) $zeile['domain'])) as $alias) {
                $namen[] = $alias;
            }
        }

        return array_values(array_unique($namen));
    }

    /**
     * Wem zählt eine Domain? Dem Besitzer der Webseite, die sie als Domain oder Alias trägt.
     * Null, wenn keine Webseite mit Besitzer so heißt.
     */
    public function ownerOfDomain(string $domain): ?int
    {
        $name = strtolower(rtrim(trim($domain), '.'));
        if ($name === '') {
            return null;
        }
        foreach ($this->fetchAll('SELECT domain, aliases, owner_id FROM websites WHERE owner_id IS NOT NULL ORDER BY id') as $zeile) {
            $haupt = strtolower((string) $zeile['domain']);
            if ($haupt === $name || in_array($name, Hosting::parseAliases((string) $zeile['aliases'], $haupt), true)) {
                return (int) $zeile['owner_id'];
            }
        }

        return null;
    }

    /**
     * Domains und weitere Hostnamen von Webseiten: eines Kontos, oder aller (null, für den Administrator).
     *
     * @return list<string>
     */
    public function websiteNames(?int $userId): array
    {
        if ($userId !== null) {
            return $this->domainsOf($userId);
        }
        $namen = [];
        foreach ($this->fetchAll('SELECT domain, aliases FROM websites') as $zeile) {
            $domain = strtolower((string) $zeile['domain']);
            $namen[] = $domain;
            foreach (Hosting::parseAliases((string) $zeile['aliases'], $domain) as $alias) {
                $namen[] = $alias;
            }
        }

        return array_values(array_unique($namen));
    }

    /** Eigentümer einer Zone: die Kontonummer, 0 für den Administrator, null wenn es sie hier nicht gibt. */
    public function zoneOwner(string $zone): ?int
    {
        $zeile = $this->fetchOne('SELECT owner_id FROM dns_zones WHERE zone = ?', [$zone]);

        return $zeile === null ? null : (int) $zeile['owner_id'];
    }

    public function setZoneOwner(string $zone, int $ownerId): void
    {
        $this->execute('INSERT OR REPLACE INTO dns_zones (zone, owner_id) VALUES (?, ?)', [$zone, $ownerId]);
    }

    /** Mail-Domain dieses Namens: null, wenn es keine gibt, sonst ihr letzter Besitzer (0 = unbekannt). */
    public function mailOwner(string $domain): ?int
    {
        $zeile = $this->fetchOne('SELECT owner_id FROM mail_domains WHERE domain = ?', [$domain]);

        return $zeile === null ? null : (int) $zeile['owner_id'];
    }

    /**
     * Die Webseite verschwindet oder heißt künftig anders, ihre E-Mail und DNS-Zone bleiben. Merken, wem sie gehören: Sonst
     * bekäme sie, wer als Nächster eine Webseite dieses Namens anlegt.
     *
     * @param array<string, mixed> $site
     */
    public function keepNames(array $site): void
    {
        $besitzer = (int) ($site['owner_id'] ?? 0);
        $domain = strtolower((string) $site['domain']);
        foreach ([$domain, ...Hosting::parseAliases((string) ($site['aliases'] ?? ''), $domain)] as $name) {
            $this->execute('UPDATE mail_domains SET owner_id = ? WHERE domain = ?', [$besitzer ?: null, $name]);
            $besitzer > 0 && $this->execute('UPDATE dns_zones SET owner_id = ? WHERE zone = ? AND owner_id = 0', [$besitzer, $name . '.']);
        }
    }

    public function deleteZoneOwner(string $zone): void
    {
        $this->execute('DELETE FROM dns_zones WHERE zone = ?', [$zone]);
    }

    /** @return list<string> Zonen (mit Punkt am Ende) eines Kontos */
    public function zonesOf(int $userId): array
    {
        $zeilen = $this->fetchAll('SELECT zone FROM dns_zones WHERE owner_id = ?', [$userId]);

        return array_values(array_map(static fn (array $z): string => (string) $z['zone'], $zeilen));
    }
}
