<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\GameServerRepository;
use Sernuvio\Repositories\VmRepository;

/**
 * Hauptnavigation: wenige Bereiche in der Seitenleiste, zusammengehörige Seiten als Reiter oben auf der Seite.
 *
 * pages() nennt alle Seiten, die das Konto sieht. `area` sagt, zu welchem Bereich eine Seite gehört. Der erste Eintrag
 * eines Bereichs ist sein Ziel in der Seitenleiste. Was seltener gebraucht wird, gehört in die Einstellungen.
 */
final class MainNav
{
    /** Bereiche in ihrer Reihenfolge: Gruppe, Symbol, Beschriftung */
    private const AREAS = [
        'dashboard' => ['hosting', 'dashboard', 'nav.dashboard'],
        'websites' => ['hosting', 'websites', 'nav.websites'],
        'dns' => ['hosting', 'link', 'nav.dns'],
        'mail' => ['hosting', 'key', 'nav.mail'],
        'games' => ['hosting', 'stack', 'nav.games'],
        'vms' => ['hosting', 'server', 'nav.vms'],
        'customers' => ['hosting', 'users', 'nav.customers'],
        'billing' => ['hosting', 'billing', 'nav.billing'],
        'servers' => ['admin', 'database', 'nav.servers'],
        'security' => ['admin', 'shield', 'nav.security'],
        'users' => ['admin', 'users', 'nav.users'],
        'settings' => ['admin', 'settings', 'nav.settings'],
    ];

    /** @var ?list<array<string, mixed>> */
    private static ?array $pages = null;

    /** @return list<array<string, mixed>> alle Seiten, mit den Einträgen der Plugins */
    public static function pages(): array
    {
        return self::$pages ??= array_values(Plugins::filter('menu', [...self::own(), ...Plugins::menu()]));
    }

    /**
     * Seiten zu Bereichen zusammengefasst. Rein, für Tests.
     *
     * @param list<array<string, mixed>> $pages
     * @return array<string, list<array<string, mixed>>> Gruppe → Bereiche mit `pages` und `active`
     */
    public static function group(array $pages, string $path): array
    {
        $aktiv = self::activeUrl($pages, $path);
        $bereiche = array_fill_keys(array_keys(self::AREAS), null);
        foreach ($pages as $page) {
            // Einträge ohne Bereich kommen von Plugins und stehen für sich
            $area = isset(self::AREAS[$page['area'] ?? '']) ? $page['area'] : 'plugin:' . $page['url'];
            [$gruppe, $symbol, $label] = self::AREAS[$area] ?? ['plugins', $page['icon'], null];
            $page['active'] = $page['url'] === $aktiv;
            $bereiche[$area] ??= ['url' => $page['url'], 'icon' => $symbol, 'label' => $label === null ? $page['label'] : t($label),
                'group' => $gruppe, 'active' => false, 'pages' => []];
            $bereiche[$area]['pages'][] = $page;
            $bereiche[$area]['active'] = $bereiche[$area]['active'] || $page['active'];
        }
        $aus = [];
        foreach (array_filter($bereiche) as $bereich) {
            $aus[$bereich['group']][] = $bereich;
        }

        return $aus;
    }

    /**
     * Reiter über dem Inhalt: nur auf den Seiten des Bereichs selbst, nicht auf ihren Unterseiten.
     *
     * @param list<array<string, mixed>> $pages
     * @return list<array<string, mixed>>
     */
    public static function tabs(array $pages, string $path): array
    {
        foreach (array_merge(...array_values(self::group($pages, $path)) ?: [[]]) as $bereich) {
            if (count($bereich['pages']) > 1 && in_array($path, array_column($bereich['pages'], 'url'), true)) {
                return $bereich['pages'];
            }
        }

        return [];
    }

    /** Die Seite mit der längsten passenden Adresse gewinnt: /settings/system ist nicht /settings. @param list<array<string, mixed>> $pages */
    private static function activeUrl(array $pages, string $path): string
    {
        $beste = ['', 0];
        foreach ($pages as $page) {
            foreach ([$page['url'], ...(array) ($page['also'] ?? [])] as $url) {
                $passt = $path === $url || (($page['match'] ?? 'prefix') !== 'exact' && str_starts_with($path, $url . '/'));
                if ($passt && strlen($url) > $beste[1]) {
                    $beste = [$page['url'], strlen($url)];
                }
            }
        }

        return $beste[0];
    }

    /** @return list<array<string, mixed>> */
    private static function own(): array
    {
        $konto = Auth::user();
        $admin = Auth::isAdmin();
        $darf = static fn (string $funktion): bool => $admin || ($konto !== null && FeatureAccess::allows($konto, $funktion));
        $seite = static fn (string $area, string $url, string $label, string $icon, array $mehr = []): array
            => $mehr + ['area' => $area, 'url' => $url, 'label' => t($label), 'icon' => $icon, 'match' => 'prefix'];

        $seiten = [
            $seite('dashboard', '/', 'nav.dashboard', 'dashboard', ['match' => 'exact']),
            $seite('websites', '/websites', 'nav.websites', 'websites'),
        ];
        if (WordPress::available() && $darf('wordpress')) {
            $seiten[] = $seite('websites', '/wordpress', 'nav.wordpress', 'wordpress');
        }
        $seiten[] = $seite('websites', '/credentials', 'nav.credentials', 'credentials');
        $seiten[] = $seite('websites', '/cron', 'nav.cron', 'cron');

        // Kunden sehen DNS und Mail nur, wenn ihr Konto die Funktion hat und der Dienst hier eingerichtet ist;
        // sonst führte der Eintrag auf eine Seite »nicht eingerichtet«.
        if ($admin || (CustomerAccess::may('dns') && PowerDns::fromConfig() !== null)) {
            $seiten[] = $seite('dns', '/dns', 'nav.dns', 'link');
        }
        if ($admin || (CustomerAccess::may('mail') && is_file('/usr/local/sbin/' . MailManager::HELPER))) {
            $seiten[] = $seite('mail', '/mail', 'nav.mail', 'key');
        }
        // Administratoren richten Spieleserver über die Einstellungen ein; in die Leiste kommen sie erst danach
        $spiele = $admin && (new GameServerManager())->settings()['enabled'];
        if ($admin ? $spiele
            : ($konto !== null && ($darf('games') || (new GameServerRepository())->hasOwned((int) $konto['id'])))) {
            $seiten[] = $seite('games', '/games', 'nav.games', 'stack');
        }
        // Neben Pterodactyl immer sichtbar: Dort wird SteamCMD auch eingerichtet
        $steam = $admin && ($spiele || SteamManager::ready());
        if ($steam) {
            $seiten[] = $seite('games', '/steam', 'nav.steam', 'play');
        }
        // „setup“: Technik dahinter, steht in der Reiterleiste abgesetzt rechts
        if ($spiele) {
            $seiten[] = $seite('games', '/games/eggs', 'nav.eggs', 'package', ['setup' => true]);
            $seiten[] = $seite('games', '/games/connection', 'games.connection', 'settings', ['setup' => true]);
        }
        $maschinen = $admin && VmManager::ready();
        if ($maschinen || (!$admin && $konto !== null && VmManager::ready() && ($darf('vms') || (new VmRepository())->hasOwned((int) $konto['id'])))) {
            $seiten[] = $seite('vms', '/vms', 'nav.vms', 'server');
        }
        if (!$admin) {
            $fremd = Auth::acting();
            $selbst = $fremd === null || $fremd['level'] === 'admin';
            if ($selbst && (int) ($konto['reseller'] ?? 0) === 1) {
                $seiten[] = $seite('customers', '/customers', 'nav.customers', 'users');
            }
            // Rechnungen sieht nur ein Kunde: Ein Administrator hat keinen Vertrag mit sich selbst
            if ($selbst && App::config('billing.enabled', false) === true) {
                $seiten[] = $seite('billing', '/billing', 'nav.billing', 'billing');
            }

            return $seiten;
        }

        $seiten[] = $seite('servers', '/servers', 'nav.servers', 'database');
        $seiten[] = $seite('servers', '/monitor', 'nav.monitor', 'activity');
        $seiten[] = $seite('servers', '/settings/system', 'settings.system_title', 'ok', ['match' => 'exact']);
        $seiten[] = $seite('servers', '/containers', 'docker.title', 'package', ['also' => ['/settings/system/docker']]);
        // Die Servershell gehört keiner Webseite und läuft ohne Jail
        if (Terminal::available() || Terminal::adminAccount() === '') {
            $seiten[] = $seite('servers', '/terminal', 'nav.terminal', 'ssh');
        }
        $seiten[] = $seite('security', '/security-audit', 'nav.security_audit', 'security');
        $seiten[] = $seite('security', '/ereignisse', 'nav.audit', 'clock');
        $seiten[] = $seite('users', '/users', 'nav.users', 'users');
        $seiten[] = $seite('users', '/plans', 'nav.plans', 'package');
        $seiten[] = $seite('settings', '/settings', 'nav.settings', 'settings', ['also' => ['/import/plesk', ...($spiele ? [] : ['/games']), ...($steam ? [] : ['/steam']), ...($maschinen ? [] : ['/vms'])]]);

        return $seiten;
    }
}
