<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\TwoFactorRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Sicherheitsprüfung über den ganzen Server, als Ampel.
 *
 * **Nichts Neues messen, Vorhandenes zusammentragen.** Je Webseite dieselben
 * Empfehlungen wie im Reiter Sicherheit (WebsiteSecurity::advise), dazu die
 * WordPress-Prüfung aus dem letzten Lauf und das Ergebnis der letzten
 * Schadcode-Suche. Für den Server: Zwei-Faktor der Administratoren,
 * Netze für die Verwaltung, die Firewall, Isolation, WP-CLI und ClamAV.
 *
 * Was teuer wäre (Zertifikate lesen, Sicherungen zählen), bleibt hier weg:
 * die Seite soll für hundert Webseiten in einer Sekunde aufgehen. Das steht
 * im Reiter der einzelnen Webseite.
 */
final class SecurityAudit
{
    /**
     * @return array{server: list<array{key: string, level: string, params: array<string, string>, url: string}>,
     *               sites: list<array<string, mixed>>, counts: array{high: int, medium: int, low: int, red: int, yellow: int, green: int}}
     */
    public static function run(bool $firewall = true): array
    {
        $webseiten = (new WebsiteRepository())->all();
        $server = self::server($webseiten, $firewall);
        $seiten = [];
        $zaehler = ['high' => 0, 'medium' => 0, 'low' => 0, 'red' => 0, 'yellow' => 0, 'green' => 0];

        foreach ($server as $punkt) {
            $zaehler[$punkt['level']]++;
        }

        foreach ($webseiten as $website) {
            $punkte = self::site($website);
            foreach ($punkte as $punkt) {
                $zaehler[$punkt['level']]++;
            }
            $ampel = self::light($punkte);
            $zaehler[$ampel]++;
            $seiten[] = ['website' => $website, 'items' => $punkte, 'light' => $ampel];
        }

        // Rot zuerst, dann gelb — die Liste ist eine Arbeitsliste
        $rang = ['red' => 0, 'yellow' => 1, 'green' => 2];
        usort($seiten, static fn (array $a, array $b): int
            => [$rang[$a['light']], (string) $a['website']['domain']] <=> [$rang[$b['light']], (string) $b['website']['domain']]);

        return ['server' => $server, 'sites' => $seiten, 'counts' => $zaehler];
    }

    /** @param list<array{level: string}> $punkte */
    public static function light(array $punkte): string
    {
        $stufen = array_column($punkte, 'level');

        return in_array('high', $stufen, true) ? 'red' : (in_array('medium', $stufen, true) ? 'yellow' : 'green');
    }

    /** Hinweise, die ein Knopf behebt: Schlüssel => Werkzeug in sernuvio-update */
    public const TOOLS = ['clamav_missing' => 'clamav', 'wpcli_missing' => 'wpcli', 'redis_no_password' => 'redis'];
    /** Dazu Docker, angestoßen von der Seite „Docker“. */
    private const EXTRA_TOOLS = ['docker'];

    /** Ein fehlendes Werkzeug nachrüsten. */
    public static function install(string $tool): void
    {
        if (!in_array($tool, [...self::TOOLS, ...self::EXTRA_TOOLS], true)) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }
        $updates = new UpdateManager();
        $updates->startWorker($updates->createJob(UpdateManager::ACTION_TOOLS, ['tool' => $tool]));
        AuditLog::record('tool_installed', $tool);
    }

    /** @return array<string, mixed>|null der letzte Lauf, solange er neu ist */
    public static function toolJob(string $tool = ''): ?array
    {
        foreach ((new UpdateManager())->jobs(10) as $job) {
            $welches = (string) ($job['data']['tool'] ?? '');
            if ($job['action'] === UpdateManager::ACTION_TOOLS && ($tool === '' ? !in_array($welches, self::EXTRA_TOOLS, true) : $welches === $tool)) {
                return time() - (int) strtotime((string) $job['created_at']) < 86400 ? $job : null;
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $webseiten
     * @return list<array{key: string, level: string, params: array<string, string>, url: string}>
     */
    public static function server(array $webseiten, bool $firewall = true): array
    {
        $aus = [];
        $add = static function (string $stufe, string $schluessel, string $url = '', array $werte = []) use (&$aus): void {
            $aus[] = ['key' => $schluessel, 'level' => $stufe, 'params' => array_map('strval', $werte), 'url' => $url];
        };

        // Administratoren ohne zweiten Faktor
        $zweiFaktor = new TwoFactorRepository();
        $ohne = [];
        foreach ((new UserRepository())->all() as $konto) {
            if (Role::isAdmin((string) $konto['role']) && !$zweiFaktor->enabled((int) $konto['id'])) {
                $ohne[] = (string) $konto['name'];
            }
        }
        if ($ohne !== []) {
            $selbst = Auth::real();
            // Das eigene Konto zuerst: Nur dort lässt sich der zweite Faktor einrichten
            $ziel = isset($selbst['id']) && !$zweiFaktor->enabled((int) $selbst['id']) ? '/account#sv-2fa' : '/users';
            $add('high', 'admin_no_2fa', $ziel, ['count' => count($ohne), 'names' => implode(', ', array_slice($ohne, 0, 5))]);
        }
        if (SecuritySettings::get(SecuritySettings::REQUIRE_ADMIN_2FA) !== '1') {
            $add('medium', 'admin_2fa_optional', '/settings/system/security');
        }
        if (SecuritySettings::adminNetworks() === []) {
            $add('low', 'admin_networks_open', '/settings/system/security');
        }

        // Firewall
        if ($firewall) {
            if (!FirewallManager::available()) {
                $add('low', 'firewall_missing', '/settings/system/firewall');
            } else {
                $stand = FirewallManager::status();
                $text = strtolower(implode("\n", $stand['lines']));
                if ($stand['error'] !== '' || $stand['backend'] === null) {
                    $add('medium', 'firewall_unknown', '/settings/system/firewall');
                } elseif (str_contains($text, 'status: inactive') || str_contains($text, 'not running')) {
                    $add('high', 'firewall_inactive', '/settings/system/firewall');
                }
                $offen = FirewallManager::openPorts()['open'] ?? [];
                foreach (['high' => 'ports_dangerous', 'medium' => 'ports_admin'] as $stufe => $schluessel) {
                    $liste = array_filter($offen,
                        static fn (array $p): bool => $p['level'] === $stufe && $p['state'] === 'open');
                    if ($liste !== []) {
                        $add($stufe, $schluessel, '/settings/system/ports', ['ports' => implode(', ', array_map(
                            static fn (array $p): string => trim($p['port'] . '/' . $p['proto'] . ' ' . $p['program']), array_slice($liste, 0, 6)))]);
                    }
                }
            }
        }

        // Werkzeuge für die Prüfung selbst
        if (!WordPress::available()) {
            $add('low', 'wpcli_missing');
        }
        if (MalwareScan::installed() && !MalwareScan::clamAvailable() && MalwareScan::clamFits()) {
            $add('low', 'clamav_missing');
        }

        // Redis ohne Kennwort: jedes Webseitenkonto auf diesem Server könnte
        // lesen und schreiben, was dort liegt (etwa die Lerndaten von rspamd)
        if (self::redisOpen('127.0.0.1', 6379)) {
            $add('medium', 'redis_no_password');
        }

        // Zusammenfassungen über alle Webseiten
        $aktiv = array_values(array_filter($webseiten, static fn (array $w): bool => $w['status'] === 'active'));
        $ohneHttps = count(array_filter($aktiv, static fn (array $w): bool => !(bool) $w['ssl_enabled']));
        if ($ohneHttps > 0) {
            $add('high', 'sites_without_https', '', ['count' => $ohneHttps]);
        }
        if (SiteIsolation::available()) {
            $offen = count(array_filter($aktiv, static fn (array $w): bool
                => !SiteIsolation::enabled($w) && !HostedSite::validKey($w['hosting_key'] ?? null)));
            if ($offen > 0) {
                $add('medium', 'sites_not_isolated', '', ['count' => $offen]);
            }
        }
        $eol = count(array_filter($aktiv, static fn (array $w): bool => self::phpPhase($w) === PhpReleases::EOL));
        if ($eol > 0) {
            $add('high', 'sites_php_eol', '', ['count' => $eol]);
        }

        return $aus;
    }

    /** Antwortet ein Redis ohne Anmeldung auf PING? Kurz, damit die Prüfung nie hängt. */
    public static function redisOpen(string $host, int $port, float $timeout = 0.3): bool
    {
        $verbindung = @fsockopen($host, $port, $nummer, $text, $timeout);
        if ($verbindung === false) {
            return false;
        }
        stream_set_timeout($verbindung, 0, (int) ($timeout * 1000000));
        fwrite($verbindung, "PING\r\n");
        $antwort = (string) fgets($verbindung, 64);
        fclose($verbindung);

        return str_starts_with($antwort, '+PONG');
    }

    private static function phpPhase(array $website): ?string
    {
        $version = (string) ($website['php_version'] ?? '');
        if (!PhpReleases::isEnabled() || preg_match('/^(\d+\.\d+)/', $version, $m) !== 1) {
            return null;
        }

        return PhpReleases::phase($m[1]);
    }

    /**
     * Was an einer Webseite auffällt. `key` ist der Sprachschlüssel der
     * Überschrift: dieselben wie im Reiter Sicherheit (websec.*_title), dazu
     * wordpress.check_*_title und secaudit.malware_*.
     *
     * @param array<string, mixed> $website
     * @return list<array{key: string, level: string, params: array<string, string>, url: string}>
     */
    public static function site(array $website): array
    {
        $id = (int) $website['id'];
        $url = '/websites/' . $id;
        $aus = [];
        $entfernt = HostedSite::validKey($website['hosting_key'] ?? null);
        $isoliert = SiteIsolation::enabled($website);
        $phase = self::phpPhase($website);

        foreach (WebsiteSecurity::advise([
            'status' => (string) $website['status'],
            'ssl_enabled' => (bool) $website['ssl_enabled'],
            'php_version' => preg_match('/^(\d+\.\d+)/', (string) $website['php_version'], $m) === 1 ? $m[1] : '',
            'php_phase' => in_array($phase, [PhpReleases::EOL, PhpReleases::SECURITY, PhpReleases::ACTIVE], true) ? $phase : null,
            'isolated' => $entfernt ? null : $isoliert,
            'isolation_available' => SiteIsolation::available(),
            'fpm_pool' => $isoliert || $entfernt ? null : (int) ($website['fpm_pool'] ?? 0) === 1,
            'waf_available' => (bool) $website['vhost_managed'] && Waf::installed(),
            'waf_mode' => Waf::normalize($website['waf_mode'] ?? null),
        ]) as $punkt) {
            $aus[] = ['key' => 'websec.' . $punkt['key'] . '_title', 'level' => $punkt['level'], 'params' => $punkt['params'],
                'url' => $punkt['tab'] !== '' ? $url . '?tab=' . $punkt['tab'] . '#sv-' . $punkt['tab'] : $url];
        }

        if ($website['status'] !== 'active' || $entfernt) {
            return $aus;
        }

        // WordPress: nur aus den Dateien und dem letzten Lauf, ohne auszuführen
        if (WordPress::detect($website) !== null) {
            foreach (WordPress::checks(WordPress::info($website)) as $punkt) {
                $aus[] = ['key' => 'wordpress.check_' . $punkt['key'] . '_title', 'level' => $punkt['level'],
                    'params' => [], 'url' => $url . '/wordpress#sv-wp-security'];
            }
        }

        // Schadcode-Suche
        $suche = MalwareScan::brief($website);
        if ($suche['scanned'] > 0 && $suche['findings'] > 0) {
            $aus[] = ['key' => 'secaudit.malware_findings', 'level' => $suche['high'] > 0 ? 'high' : 'medium',
                'params' => ['count' => (string) $suche['findings']], 'url' => $url . '/malware'];
        } elseif ($suche['scanned'] === 0 && MalwareScan::installed()) {
            $aus[] = ['key' => 'secaudit.malware_never', 'level' => 'low', 'params' => [], 'url' => $url . '/malware'];
        } elseif ($suche['scanned'] > 0 && $suche['scanned'] < time() - 30 * 86400) {
            $aus[] = ['key' => 'secaudit.malware_old', 'level' => 'low', 'params' => [], 'url' => $url . '/malware'];
        }

        $rang = ['high' => 0, 'medium' => 1, 'low' => 2];
        usort($aus, static fn (array $a, array $b): int => $rang[$a['level']] <=> $rang[$b['level']]);

        return $aus;
    }
}
