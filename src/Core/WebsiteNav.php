<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Die Bereiche einer Webseite in der Hauptleiste, aufgeklappt unter „Webseiten“.
 *
 * Gebaut wird die Liste auf der Detailseite (`templates/websites/show.php`),
 * denn nur dort ist bekannt, welche Bereiche es gibt und was die Zähler sagen.
 * View::render() erfasst den Inhalt vor dem Layout; die Detailseite legt die
 * Liste deshalb hier ab (publish()), und die Leiste im Layout holt sie ab.
 *
 * Für die Unterseiten einer Webseite (Dateimanager, Protokolle, Composer,
 * Terminal, Statistik …) merkt sich die Sitzung eine schlanke Fassung: nur
 * Verweise, ohne Zähler und ohne Umschalten im Browser. So steht dieselbe
 * Gliederung auf jeder Seite der Webseite, ohne dass jede Unterseite alles
 * noch einmal abfragt. Die Verweise führen wie jede Adresse durch die
 * Rechteprüfung der Routen; eine veraltete Fassung zeigt höchstens einen
 * Eintrag zu viel, öffnet aber nichts.
 */
final class WebsiteNav
{
    private const SESSION_KEY = 'website_nav';

    /** Wie viele Webseiten sich die Sitzung merkt. */
    private const REMEMBER = 10;

    /** @var ?array{id: int, name: string, groups: array<string, list<array<string, mixed>>>, live: bool} */
    private static ?array $current = null;

    /**
     * Von der Detailseite: die vollständige Liste, mit Reitern zum Umschalten
     * ohne Neuladen und mit Zählern.
     *
     * @param array<string, list<array<string, mixed>>> $groups
     */
    public static function publish(array $website, array $groups): void
    {
        $id = (int) $website['id'];
        self::$current = ['id' => $id, 'name' => (string) $website['name'], 'groups' => $groups, 'live' => true];

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $slim = [];
        foreach ($groups as $group => $items) {
            foreach ($items as $item) {
                $slim[$group][] = ['key' => $item['key'] ?? null, 'label' => (string) $item['label'], 'icon' => (string) $item['icon'],
                    'href' => $item['href'] ?? null, 'locked' => $item['locked'] ?? null];
            }
        }
        $stored = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
        unset($stored[$id]);
        $stored[$id] = ['name' => (string) $website['name'], 'groups' => $slim];
        $_SESSION[self::SESSION_KEY] = array_slice($stored, -self::REMEMBER, null, true);
    }

    /**
     * Was die Leiste für diese Adresse zeigen soll, oder null.
     *
     * @return ?array{id: int, name: string, groups: array<string, list<array<string, mixed>>>, live: bool}
     */
    public static function forPath(string $path): ?array
    {
        if (self::$current !== null) {
            return self::$current;
        }
        if (preg_match('#^/websites/(\d+)(?:/|$)#', $path, $match) !== 1) {
            return null;
        }
        $id = (int) $match[1];
        $stored = $_SESSION[self::SESSION_KEY][$id] ?? null;
        if (!is_array($stored) || !is_array($stored['groups'] ?? null)) {
            return self::minimal($id);
        }
        $groups = [];
        foreach ($stored['groups'] as $group => $items) {
            foreach ((array) $items as $item) {
                $href = is_string($item['href'] ?? null) ? $item['href'] : null;
                if (is_string($item['key'] ?? null)) {
                    // Die Sprache kann seit dem Merken gewechselt haben
                    $item['label'] = t($item['key']);
                }
                // Unterseiten: aktiv ist der Eintrag, dessen Adresse (ohne Anfrage) diese Seite ist
                $groups[(string) $group][] = $item + ['target' => null, 'badge' => null,
                    'active' => $href !== null && !str_contains($href, '?') && self::pathOf($href) === $path];
            }
        }

        return ['id' => $id, 'name' => (string) ($stored['name'] ?? ''), 'groups' => $groups, 'live' => false];
    }

    /**
     * Unterseite, ohne dass die Detailseite in dieser Sitzung schon offen war
     * (etwa ein Lesezeichen auf den Dateimanager): nur Name und Übersicht.
     * Eine Abfrage, mit derselben Sichtbarkeit wie die Detailseite.
     *
     * @return ?array{id: int, name: string, groups: array<string, list<array<string, mixed>>>, live: bool}
     */
    private static function minimal(int $id): ?array
    {
        $user = Auth::user();
        if ($user === null) {
            return null;
        }
        $repository = new \Sernuvio\Repositories\WebsiteRepository();
        $website = Auth::isAdmin() ? $repository->find($id) : $repository->findForUser($id, (int) $user['id']);
        if ($website === null) {
            return null;
        }

        return ['id' => $id, 'name' => (string) $website['name'], 'live' => false, 'groups' => ['main' => [[
            'label' => t('website.tab_overview'), 'icon' => 'dashboard', 'href' => '/websites/' . $id,
            'target' => null, 'badge' => null, 'locked' => null, 'active' => false,
        ]]]];
    }

    /**
     * Abschnitte für die Leiste: Inhalte offen, Entwicklung, Sicherheit und Verwaltung zum Aufklappen.
     *
     * Gesperrte Einträge fehlen hier; die Übersicht der Webseite zeigt sie weiterhin mit ihrem Grund.
     *
     * @param array<string, list<array<string, mixed>>> $groups
     * @return list<array{title: ?string, open: bool, alert: ?string, items: list<array<string, mixed>>}>
     */
    public static function sections(array $groups): array
    {
        $aus = [];
        foreach (['main' => null, 'data' => null, 'dev' => 'website.group_dev', 'security' => 'website.group_security', 'server' => 'website.group_server'] as $key => $titel) {
            $items = array_values(array_filter($groups[$key] ?? [], static fn (array $i): bool
                => ($i['locked'] ?? null) === null && (($i['target'] ?? null) !== null || ($i['href'] ?? null) !== null)));
            if ($items === []) {
                continue;
            }
            $toene = array_map(static fn (array $i): string => (string) ($i['badge'][1] ?? ''), $items);
            $aus[] = ['title' => $titel === null || count($items) === 1 ? null : t($titel),
                'open' => in_array(true, array_column($items, 'active'), true),
                'alert' => in_array('danger', $toene, true) ? 'danger' : (in_array('warning', $toene, true) ? 'warning' : null), 'items' => $items];
        }

        return $aus;
    }

    /** Der Pfad einer Adresse ohne Anfrage und Anker. */
    public static function pathOf(string $href): string
    {
        return '/' . trim((string) parse_url($href, PHP_URL_PATH), '/');
    }

    /** Für Tests. */
    public static function reset(): void
    {
        self::$current = null;
    }
}
