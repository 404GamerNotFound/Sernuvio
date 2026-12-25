<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\WebsiteRepository;

/**
 * Unterdomains: eigene Webseiten mit eigenem Verzeichnis unter der Domain
 * einer anderen.
 *
 * **Keine eigene Tabelle.** Ob shop.example.de zu example.de gehört, steht in
 * den Namen; dazu kommt, dass beide demselben Konto gehören. Eine Spalte
 * `parent_id` müsste bei jedem Umbenennen, Löschen, Umzug und Import
 * mitgepflegt werden und wäre beim ersten vergessenen Fall falsch — die
 * Namen sind es nie.
 *
 * Aliase (weitere Namen für **dasselbe** Verzeichnis) bleiben, was sie sind;
 * eine Unterdomain hat ein eigenes Verzeichnis, eigenes PHP, eigene
 * Zertifikate, eigene Sicherungen — sie ist eine Webseite.
 */
final class Subdomains
{
    /** @var list<array<string, mixed>>|null */
    private static ?array $alle = null;

    /** Der Teil vor der Domain: ein oder mehrere Labels, kein www. */
    public static function validLabel(string $label): bool
    {
        if ($label === '' || strlen($label) > 120 || $label === 'www' || str_starts_with($label, 'www.')) {
            return false;
        }

        foreach (explode('.', $label) as $teil) {
            if (preg_match('/^(?!-)[a-z0-9-]{1,63}(?<!-)$/D', $teil) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Die nächste übergeordnete Domain aus einer Liste.
     *
     * @param list<string> $namen
     */
    public static function closestParent(string $domain, array $namen): ?string
    {
        $bester = null;

        foreach ($namen as $name) {
            if ($name !== $domain && str_ends_with($domain, '.' . $name)
                && ($bester === null || strlen($name) > strlen($bester))) {
                $bester = $name;
            }
        }

        return $bester;
    }

    /**
     * Jede Unterdomain direkt hinter ihre Hauptdomain stellen; die
     * Reihenfolge der übrigen bleibt, wie sie war. Kinder derselben
     * Hauptdomain alphabetisch.
     *
     * @param list<array<string, mixed>> $liste
     * @return list<array<string, mixed>>
     */
    public static function underParents(array $liste, string $name, string $eltern, string $gruppe = ''): array
    {
        $schluessel = static fn (array $e, string $feld): string
            => ($gruppe === '' ? '' : (string) ($e[$gruppe] ?? '')) . '|' . (string) ($e[$feld] ?? '');
        $vorhanden = [];
        foreach ($liste as $e) {
            $vorhanden[$schluessel($e, $name)] = true;
        }

        $oben = [];
        $kinder = [];
        foreach ($liste as $e) {
            $k = $schluessel($e, $eltern);
            if ((string) ($e[$eltern] ?? '') !== '' && isset($vorhanden[$k])) {
                $kinder[$k][] = $e;
            } else {
                $oben[] = $e;
            }
        }

        $aus = [];
        $anhaengen = static function (array $e) use (&$anhaengen, &$aus, $kinder, $schluessel, $name): void {
            $aus[] = $e;
            $liste = $kinder[$schluessel($e, $name)] ?? [];
            usort($liste, static fn (array $a, array $b): int => strcmp((string) $a[$name], (string) $b[$name]));
            foreach ($liste as $kind) {
                $anhaengen($kind);
            }
        };
        foreach ($oben as $e) {
            $anhaengen($e);
        }

        return $aus;
    }

    /** @return list<array<string, mixed>> */
    private static function all(): array
    {
        return self::$alle ??= (new WebsiteRepository())->all();
    }

    /** Nach dem Anlegen neu lesen. */
    public static function forget(): void
    {
        self::$alle = null;
    }

    /**
     * Die Hauptdomain einer Webseite, wenn sie demselben Konto gehört.
     *
     * @param array<string, mixed> $website
     * @return array<string, mixed>|null
     */
    public static function parentOf(array $website): ?array
    {
        $eigentuemer = (int) ($website['owner_id'] ?? 0);
        // Eine Webseite ohne Kundenkonto (von Administratoren angelegt) darf
        // unter jeder Hauptdomain hängen; sehen kann sie ohnehin nur ein Administrator.
        $kandidaten = array_values(array_filter(self::all(),
            static fn (array $w): bool => $eigentuemer === 0 || (int) ($w['owner_id'] ?? 0) === $eigentuemer));
        $name = self::closestParent((string) $website['domain'], array_map(
            static fn (array $w): string => (string) $w['domain'], $kandidaten));

        foreach ($kandidaten as $kandidat) {
            if ($kandidat['domain'] === $name) {
                return $kandidat;
            }
        }

        return null;
    }

    /**
     * Unterdomains einer Webseite. Administratoren sehen alle, Kunden nur die
     * eigenen — eine fremde Webseite unter der eigenen Domain wäre sonst ein
     * Hinweis darauf, wem sie gehört.
     *
     * @param array<string, mixed> $website
     * @return list<array<string, mixed>>
     */
    public static function childrenOf(array $website, bool $alle = false): array
    {
        $eigentuemer = (int) ($website['owner_id'] ?? 0);
        $endung = '.' . $website['domain'];

        return array_values(array_filter(self::all(), static fn (array $w): bool
            => str_ends_with((string) $w['domain'], $endung)
            && ($alle || (int) ($w['owner_id'] ?? 0) === $eigentuemer)));
    }

    /**
     * Darf der Betrachter hier eine Unterdomain anlegen? Gilt für
     * Administratoren und für den Besitzer selbst; die Grenzen des Pakets
     * prüft das Anlegen.
     *
     * @param array<string, mixed> $website
     */
    public static function canAdd(array $website): bool
    {
        if (Auth::isAdmin()) {
            return true;
        }

        return (int) ($website['owner_id'] ?? 0) > 0 && (int) $website['owner_id'] === (int) Auth::id();
    }

    /**
     * Zu jeder Webseite die Hauptdomain aus derselben Liste: gleicher
     * Besitzer, oder — für Webseiten ohne Kundenkonto — jede.
     *
     * @param list<array<string, mixed>> $webseiten
     * @return list<array<string, mixed>> jede mit 'parent_domain' ('' = keine) und 'parent_key'
     */
    public static function nest(array $webseiten): array
    {
        $nachBesitzer = [];
        $alle = [];
        foreach ($webseiten as $w) {
            $nachBesitzer[(int) ($w['owner_id'] ?? 0)][] = (string) $w['domain'];
            $alle[(string) $w['domain']] = (int) ($w['owner_id'] ?? 0);
        }

        foreach ($webseiten as $i => $w) {
            $besitzer = (int) ($w['owner_id'] ?? 0);
            $eltern = self::closestParent((string) $w['domain'],
                $besitzer === 0 ? array_keys($alle) : ($nachBesitzer[$besitzer] ?? [])) ?? '';
            $webseiten[$i]['parent_domain'] = $eltern;
            $webseiten[$i]['parent_key'] = $eltern === '' ? '' : $alle[$eltern] . '|' . $eltern;
            $webseiten[$i]['self_key'] = $besitzer . '|' . $w['domain'];
        }

        return $webseiten;
    }

    /**
     * Unterdomains direkt hinter ihre Hauptdomain stellen.
     *
     * @param list<array<string, mixed>> $webseiten
     * @return list<array<string, mixed>>
     */
    public static function order(array $webseiten): array
    {
        return self::underParents(self::nest($webseiten), 'self_key', 'parent_key');
    }
}
