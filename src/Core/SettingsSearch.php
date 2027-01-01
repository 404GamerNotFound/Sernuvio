<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Die Seiten der Einstellungen und die Suche darin. Gefunden werden Seiten, jeder einzelne Wert unter „Betrieb“ und die Karten des
 * eigenen Kontos. Neue Seiten gehören in PAGES; weitere Suchwörter stehen je Sprache unter `settings.words.<adresse mit Punkten>`.
 */
final class SettingsSearch
{
    /** Überschrift → Adresse, Symbol, Titel, Beschreibung */
    public const PAGES = [
        'settings.hub_panel' => [
            ['/settings/license', 'ok', 'license.title', 'license.hub'],
            ['/settings/licenses', 'file', 'licenses.title', 'licenses.intro'],
            ['/settings/options', 'settings', 'options.title', 'settings.hub_options'],
            ['/settings/system/security', 'security', 'security.title', 'settings.hub_security'],
            ['/settings/system/notifications', 'info', 'notifications.title', 'notifications.subtitle'],
            ['/settings/themes', 'theme-light', 'themes.title', 'themes.hub'],
            ['/settings/system/plugins', 'package', 'plugins.title', 'plugins.intro'],
            ['/settings/system/extras', 'link', 'extras.title', 'extras.intro'],
            ['/settings/system/analytics', 'activity', 'analytics.title', 'settings.hub_analytics'],
        ],
        'settings.hub_protection' => [
            ['/settings/protection', 'shield', 'protect.title', 'protect.intro'],
            ['/settings/system/ssh', 'ssh', 'ssh.title', 'settings.hub_ssh'],
            ['/settings/system/vpn', 'link', 'vpn.title', 'settings.hub_vpn'],
            ['/settings/system/firewall', 'protected', 'firewall.title', 'settings.hub_firewall'],
            ['/settings/system/ports', 'external', 'ports.title', 'ports.intro'],
        ],
        'settings.hub_server' => [
            ['/settings/system', 'ok', 'settings.system_title', 'settings.hub_system'],
            ['/settings/server-backup', 'disk', 'server_backup.title', 'server_backup.hub'],
            ['/settings/php', 'php', 'settings.php_title', 'settings.hub_php'],
            ['/settings/update', 'refresh', 'update.title', 'update.subtitle'],
            ['/settings/system/docker', 'stack', 'docker.title', 'docker.server_intro'],
            ['/settings/system/sync', 'copy', 'website_sync.server_setup', 'settings.hub_sync'],
            ['/settings/system/cluster', 'stack', 'cluster_setup.title', 'settings.hub_cluster'],
            ['/vms', 'server', 'nav.vms', 'vms.hub'],
            ['/games', 'stack', 'nav.games', 'settings.hub_games'],
            ['/steam', 'play', 'steam.title', 'steam.hub'],
            ['/import/plesk', 'upload', 'plesk.title', 'plesk.subtitle'],
        ],
    ];

    /** Karten auf „Mein Konto“, die viele in den Einstellungen suchen. */
    private const ACCOUNT = [
        ['/account#sv-2fa', 'shield', 'account.twofa_card', 'account.title'],
        ['/account#sv-password', 'key', 'account.password', 'account.title'],
        ['/account#sv-sessions', 'user', 'account.sessions', 'account.title'],
        ['/account#sv-api', 'key', 'api.title', 'account.title'],
    ];

    /** Alles, was sich finden lässt. @return list<array{url: string, icon: string, title: string, text: string, words: string}> */
    public static function all(): array
    {
        $aus = [];
        foreach ([...array_merge(...array_values(self::PAGES)), ...self::ACCOUNT] as [$url, $symbol, $titel, $text]) {
            $mehr = 'settings.words.' . trim(strtr($url, ['/' => '.', '#' => '.', '-' => '_']), '.');
            $worte = t($mehr);
            $aus[] = self::entry($url, $symbol, t($titel), t($text), $worte === $mehr ? '' : $worte);
        }
        foreach (PanelOptions::GROUPS as $bereich => $werte) {
            foreach ($werte as $key => $form) {
                $aus[] = self::entry('/settings/options?group=' . $bereich . '#' . PanelOptions::anchor($key), 'settings', t('options.' . $key),
                    t('options.title') . ' · ' . t('options.group.' . $bereich), (($form['hint'] ?? false) ? t('options.' . $key . '_hint') : '') . ' ' . $key);
            }
        }

        return $aus;
    }

    /** Alle Wörter müssen vorkommen, Treffer im Titel stehen oben. @param list<array{url: string, icon: string, title: string, text: string, words: string}> $eintraege */
    public static function find(array $eintraege, string $suche): array
    {
        $worte = preg_split('/\s+/', self::plain($suche), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $vorn = $hinten = [];
        foreach ($worte === [] ? [] : $eintraege as $e) {
            $titel = self::plain($e['title']);
            $imTitel = true;
            foreach ($worte as $wort) {
                if (!str_contains($e['words'], $wort)) {
                    continue 2;
                }
                $imTitel = $imTitel && str_contains($titel, $wort);
            }
            $imTitel ? $vorn[] = $e : $hinten[] = $e;
        }

        return [...$vorn, ...$hinten];
    }

    /** Klein und ohne Akzente; app.js macht dasselbe. */
    public static function plain(string $text): string
    {
        return strtr(mb_strtolower($text), ['ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'á' => 'a', 'à' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e',
            'ë' => 'e', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c', 'œ' => 'oe', '-' => '', '’' => '\'']);
    }

    /** @return array{url: string, icon: string, title: string, text: string, words: string} */
    private static function entry(string $url, string $symbol, string $titel, string $text, string $mehr): array
    {
        return ['url' => $url, 'icon' => $symbol, 'title' => $titel, 'text' => $text, 'words' => self::plain($titel . ' ' . $text . ' ' . $mehr)];
    }
}
