<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WordPressRepository;

/**
 * WordPress-Verwaltung nach dem Vorbild des WP Toolkit.
 *
 * **Die Mechanik steht in PackageJobs**, ausgeführt wird über
 * deploy/sernuvio-sitetool — als Konto der Webseite, weil WP-CLI die
 * wp-config.php lädt, und die ist Code des Kunden. Hier steht, was
 * WordPress eigen ist:
 *
 *  - Erkennen, ohne etwas auszuführen: wp-includes/version.php wird gelesen,
 *    nicht geladen. So kostet die Übersicht über alle Webseiten keinen
 *    einzigen WP-CLI-Lauf.
 *  - Der genaue Stand (Plugins, Themes, offene Aktualisierungen) kommt aus
 *    dem letzten Lauf des Helfers. Er hängt jeden Stand als JSON-Zeile hinter
 *    einer Marke an das Protokoll; `afterRun()` nimmt sie heraus.
 *  - Härtung auf zwei Ebenen: Konstanten in wp-config.php (über den Helfer)
 *    und Regeln im Webserver (über VhostManager, `forVhost()`).
 *  - wp-cron übernimmt eine geplante Aufgabe des Panels; DISABLE_WP_CRON
 *    sorgt dafür, dass Besucher ihn nicht mehr auslösen.
 *  - Automatische Aktualisierungen legt der Planer einmal am Tag in die
 *    Warteschlange, intelligent mit Stand und Probe (siehe Helfer).
 *
 * Webseiten auf Hosting-Knoten bleiben vorerst draußen: der Helfer und die
 * Ablage laufen auf dem Server, der die Dateien hat.
 */
final class WordPress extends PackageJobs
{
    protected const HELPER = '/usr/local/sbin/sernuvio-sitetool';
    protected const SETTINGS = '/etc/sernuvio/sitetool.ini';
    protected const REQUEST_VAR = 'SERNUVIO_SITETOOL';
    protected const NAME = 'wordpress';
    protected const BINARY_KEY = 'wp';
    protected const JOBS = 'wordpress-jobs';
    protected const LOCAL_ONLY = false;
    protected const TIMEOUT = 1800;

    public const AUTO_MODES = ['off', 'minor', 'all'];


    /** @return list<string> */
    public static function actions(): array
    {
        return ['wp-scan', 'wp-update', 'wp-plugin-activate', 'wp-plugin-deactivate', 'wp-verify',
            'wp-maintenance-on', 'wp-maintenance-off', 'wp-harden', 'wp-cron-off', 'wp-cron-on',
            'wp-search-replace', 'wp-rollback', 'wp-plugin-install', 'wp-plugin-delete', 'wp-theme-install',
            'wp-theme-activate', 'wp-theme-delete', 'wp-debug-off', 'wp-index-on', 'wp-index-off', 'wp-login', 'wp-fix'];
    }

    /**
     * Die Anmeldung gibt es nur sofort, nie über die Warteschlange: der Link
     * landete sonst im abgelegten Ergebnis, und bis jemand ihn abholt, wäre
     * er abgelaufen.
     */
    public static function queue(array $website, string $action, array $packages = [], array $extra = []): void
    {
        if ($action === 'wp-login' || ($action === 'wp-fix' && ($extra['fixes'] ?? []) === [])) {
            throw new RuntimeException(t('wordpress.unknown_action'));
        }

        parent::queue($website, $action, $packages, $extra);
    }

    /**
     * Einmal-Link ins WordPress-Backend (60 Sekunden, ein Aufruf).
     *
     * @param array<string, mixed> $website
     * @return array{url: string, user: string}
     */
    public static function loginLink(array $website, string $user = ''): array
    {
        if (static::isRemote($website)) {
            // Der Knoten legt den Link an; er hat die Dateien und WP-CLI
            $antwort = ClusterHosting::request($website, 'wordpress-login', ['user' => $user]);
            $adresse = (string) ($antwort['url'] ?? '');
            if ($adresse === '') {
                throw new RuntimeException(t('wordpress.login_failed'));
            }

            return ['url' => $adresse, 'user' => (string) ($antwort['user'] ?? '')];
        }

        $lauf = static::runNow($website, 'wp-login', ['user' => $user], 60);
        $adresse = (string) ($lauf['result']['login_url'] ?? '');

        if ($lauf['code'] !== 0 || $adresse === '') {
            throw new RuntimeException(trim(t('wordpress.login_failed') . ' ' . mb_substr($lauf['output'], 0, 300)));
        }

        return ['url' => $adresse, 'user' => (string) ($lauf['result']['login_user'] ?? '')];
    }

    /**
     * Namen, unter denen die Webseite erreichbar ist — nur dorthin darf die
     * Anmeldung weiterleiten.
     *
     * @param array<string, mixed> $website
     * @return list<string>
     */
    public static function loginHosts(array $website): array
    {
        $domain = (string) $website['domain'];
        $namen = array_merge([$domain, 'www.' . $domain], Hosting::parseAliases((string) ($website['aliases'] ?? ''), $domain));
        $vorschau = SitePreview::host($website);
        if ($vorschau !== null) {
            $namen[] = $vorschau;
        }

        return array_values(array_unique($namen));
    }

    protected static function needPackages(): array
    {
        return ['wp-plugin-activate', 'wp-plugin-deactivate', 'wp-plugin-install', 'wp-plugin-delete',
            'wp-theme-install', 'wp-theme-activate', 'wp-theme-delete'];
    }

    public static function validPackage(string $name): bool
    {
        return !str_starts_with($name, '-') && preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/D', $name) === 1;
    }


    protected static function payload(array $website, array $job): array
    {
        $teile = array_values(array_intersect((array) ($job['parts'] ?? []), ['core', 'plugins', 'themes']));

        return [
            'parts' => $teile,
            'fixes' => array_values(array_intersect(self::FIX_STEPS, (array) ($job['fixes'] ?? []))),
            'smart' => ($job['smart'] ?? false) === true,
            'minor' => ($job['minor'] ?? false) === true,
            'salts' => ($job['salts'] ?? false) === true,
            'from' => (string) ($job['from'] ?? ''),
            'to' => (string) ($job['to'] ?? ''),
            'snapshot' => (string) ($job['snapshot'] ?? ''),
            'activate' => ($job['activate'] ?? false) === true,
            'user' => (string) ($job['user'] ?? ''),
            'https' => (int) ($website['ssl_enabled'] ?? 0) === 1,
        ];
    }

    /**
     * Das Ergebnis des Helfers aus dem Protokoll nehmen und ablegen.
     *
     * Die Zeile wird aus dem Protokoll entfernt: sie ist für das Panel, nicht
     * für den Leser.
     */
    protected static function afterRun(int $id): void
    {
        $ergebnis = static::takeResult($id);

        if ($ergebnis === null) {
            return;
        }

        if (is_array($ergebnis['scan'] ?? null)) {
            static::store($id, 'scan', $ergebnis['scan']);
        }

        static::store($id, 'result', $ergebnis);

        // Melden, wenn eine Aktualisierung zurückgerollt werden musste oder
        // fehlschlug; ein gelungener Lauf beendet die Meldung still.
        if (($ergebnis['action'] ?? '') === 'wp-update') {
            $website = (new WebsiteRepository())->find($id);
            if ($website !== null) {
                (new NotificationManager())->wordpressUpdate((string) $website['domain'], $id,
                    (int) ($ergebnis['exit'] ?? 0), ($ergebnis['rolled_back'] ?? null) === true);
            }
        }

        // Die Stände liegen im Verzeichnis der Webseite, das das Panel nicht
        // lesen muss. Gemerkt werden nur ihre Namen; der Helfer behält drei.
        $stand = (string) ($ergebnis['snapshot'] ?? '');
        if (preg_match('/^\d{8}-\d{6}$/D', $stand) === 1) {
            $liste = array_values(array_filter((array) (static::stored($id, 'snapshots') ?? []), 'is_string'));
            $liste[] = $stand;
            static::store($id, 'snapshots', array_slice(array_values(array_unique($liste)), -3));
        }
    }

    /** @return list<string> Stände zum Zurückrollen, neuester zuletzt */
    public static function snapshots(int $id): array
    {
        // Auf einem Knoten merkt sich der Knoten die Stände; hier liegt sein Spiegel
        $liste = static::stored($id, 'snapshots') ?? (array) ((static::stored($id, 'remote') ?? [])['snapshots'] ?? []);

        return array_values(array_filter($liste,
            static fn ($n): bool => is_string($n) && preg_match('/^\d{8}-\d{6}$/D', $n) === 1));
    }

    /**
     * Die WordPress-Version aus den Dateien, ohne etwas auszuführen.
     *
     * @param array<string, mixed> $website
     */
    public static function detect(array $website): ?string
    {
        if (static::isRemote($website)) {
            $spiegel = static::stored((int) $website['id'], 'remote') ?? [];

            return ($spiegel['installed'] ?? false) === true && is_string($spiegel['version'] ?? null)
                && preg_match('/^[0-9][0-9a-z.-]{0,30}$/D', $spiegel['version']) === 1 ? $spiegel['version'] : null;
        }

        $wurzel = static::root($website);

        if ($wurzel === null) {
            return null;
        }

        $kopf = @file_get_contents($wurzel . '/wp-includes/version.php', false, null, 0, 8192);

        if (!is_string($kopf) || preg_match('/\$wp_version\s*=\s*[\'"]([0-9][0-9a-z.-]{0,30})[\'"]/', $kopf, $t) !== 1) {
            return null;
        }

        return $t[1];
    }

    /**
     * @param array<string, mixed> $website
     * @return array<string, mixed>
     */
    public static function info(array $website): array
    {
        $id = (int) $website['id'];
        if (static::isRemote($website)) {
            // Der letzte Stand vom Knoten; die Einstellungen gehören dem Hauptserver
            $spiegel = static::stored($id, 'remote') ?? [];

            return [
                'installed' => static::detect($website) !== null,
                'version' => static::detect($website) ?? '',
                'scan' => is_array($spiegel['scan'] ?? null) ? $spiegel['scan'] : [],
                'scanned' => (int) ($spiegel['scanned'] ?? 0),
                'stale' => ($spiegel['stale'] ?? false) === true,
                'result' => is_array($spiegel['result'] ?? null) ? $spiegel['result'] : [],
                'settings' => (new WordPressRepository())->forWebsite($id),
                'snapshots' => static::snapshots($id),
            ];
        }
        $scan = static::stored($id, 'scan') ?? [];
        $version = static::detect($website);

        return [
            'installed' => $version !== null,
            'https' => (bool) ($website['ssl_enabled'] ?? false),
            'version' => $version ?? '',
            'scan' => $scan,
            'scanned' => (int) ($scan['scanned'] ?? 0),
            // Der gelesene Stand ist aktueller, falls jemand von Hand aktualisiert hat
            'stale' => $version !== null && ($scan['version'] ?? '') !== '' && $scan['version'] !== $version,
            'result' => static::stored($id, 'result') ?? [],
            'settings' => (new WordPressRepository())->forWebsite($id),
            'snapshots' => static::snapshots($id),
        ];
    }

    /**
     * Zusammenfassung für Kachel, Übersicht und Prüfung.
     *
     * @param array<string, mixed> $info
     * @return array{plugins: int, themes: int, core: string, updates: int, inactive: int}
     */
    public static function summary(array $info): array
    {
        $scan = (array) ($info['scan'] ?? []);
        $plugins = (array) ($scan['plugins'] ?? []);
        $themes = (array) ($scan['themes'] ?? []);
        $offen = count(array_filter($plugins, static fn ($p): bool => ($p['update'] ?? false) === true))
            + count(array_filter($themes, static fn ($p): bool => ($p['update'] ?? false) === true));
        $core = (string) ($scan['core_update'] ?? '');

        return [
            'plugins' => count($plugins),
            'themes' => count($themes),
            'core' => $core,
            'updates' => $offen + ($core !== '' ? 1 : 0),
            'inactive' => count(array_filter($plugins, static fn ($p): bool => ($p['status'] ?? '') === 'inactive')),
        ];
    }

    /**
     * Was an einer Installation nach Sicherheit aussieht — und was nicht.
     *
     * Dieselben Stufen wie WebsiteSecurity::advise(): high, medium, low.
     *
     * @param array<string, mixed> $info
     * @return list<array{key: string, level: string}>
     */
    public static function checks(array $info): array
    {
        if (!($info['installed'] ?? false)) {
            return [];
        }

        $scan = (array) ($info['scan'] ?? []);
        $einstellungen = (array) ($info['settings'] ?? []);
        $konstanten = (array) ($scan['constants'] ?? []);
        $wahr = static fn (string $name): bool => in_array(strtolower((string) ($konstanten[$name] ?? '')), ['1', 'true'], true);
        $punkte = [];

        if ($scan === []) {
            return [['key' => 'wp_not_scanned', 'level' => 'low']];
        }
        if (VulnDb::findings($info) !== []) {
            $punkte[] = ['key' => 'wp_vulnerable', 'level' => 'high'];
        }
        if (($scan['core_update'] ?? '') !== '') {
            $punkte[] = ['key' => 'wp_core_outdated', 'level' => 'high'];
        }
        $summe = static::summary($info);
        if ($summe['updates'] - ($summe['core'] !== '' ? 1 : 0) > 0) {
            $punkte[] = ['key' => 'wp_extensions_outdated', 'level' => 'medium'];
        }
        if (($info['https'] ?? false) === true && str_starts_with((string) ($scan['siteurl'] ?? ''), 'http://')) {
            $punkte[] = ['key' => 'wp_http', 'level' => 'medium'];
        }
        if ($summe['inactive'] > 0) {
            $punkte[] = ['key' => 'wp_inactive_plugins', 'level' => 'low'];
        }
        if (!$wahr('DISALLOW_FILE_EDIT')) {
            $punkte[] = ['key' => 'wp_file_edit', 'level' => 'medium'];
        }
        if ($wahr('WP_DEBUG') && !in_array(strtolower((string) ($konstanten['WP_DEBUG_DISPLAY'] ?? '')), ['0', 'false'], true)) {
            $punkte[] = ['key' => 'wp_debug', 'level' => 'medium'];
        }
        if ((int) ($einstellungen['harden'] ?? 0) !== 1) {
            $punkte[] = ['key' => 'wp_web_rules', 'level' => 'medium'];
        }
        if (($scan['admin_named_admin'] ?? false) === true) {
            $punkte[] = ['key' => 'wp_admin_user', 'level' => 'medium'];
        }
        if ((int) ($einstellungen['xmlrpc'] ?? 0) !== 1) {
            $punkte[] = ['key' => 'wp_xmlrpc', 'level' => 'low'];
        }
        if (($scan['maintenance'] ?? false) === true) {
            $punkte[] = ['key' => 'wp_maintenance', 'level' => 'medium'];
        }

        return $punkte;
    }

    /**
     * Nach dem Einschalten von HTTPS: WordPress kennt seine eigene Adresse und lüde Bilder und Stile sonst weiter über
     * http, was der Browser sperrt. Scheitert das, bleibt ein Prüfpunkt (wp_http) mit einem Knopf stehen.
     */
    public static function useHttps(array $website): void
    {
        try {
            if (static::available() && static::detect($website) !== null) {
                static::queueAsSystem(array_replace($website, ['ssl_enabled' => 1]), 'wp-fix', [], ['fixes' => ['https']]);
            }
        } catch (\Throwable $fehler) {
            error_log('WordPress auf https umstellen: ' . $fehler->getMessage());
        }
    }

    /** Schritte, die der Helfer in einem Lauf (wp-fix) erledigt. */
    public const FIX_STEPS = ['update', 'file-edit', 'debug', 'maintenance', 'plugins', 'https'];

    /**
     * Welche der gemeldeten Punkte sich ohne Rückfrage beheben lassen, und womit. „harden“ und „xmlrpc“ sind Einstellungen des
     * Webservers, „scan“ ist eine Prüfung, alles andere FIX_STEPS. Das Konto „admin“ fehlt mit Absicht: Ein neuer Anmeldename
     * sperrte den Betreiber aus.
     *
     * @param array<string, mixed> $info
     * @return array<string, string> Prüfpunkt => Schritt
     */
    public static function fixable(array $info): array
    {
        $schritte = ['wp_not_scanned' => 'scan', 'wp_vulnerable' => 'update', 'wp_core_outdated' => 'update',
            'wp_extensions_outdated' => 'update', 'wp_inactive_plugins' => 'plugins', 'wp_file_edit' => 'file-edit',
            'wp_debug' => 'debug', 'wp_web_rules' => 'harden', 'wp_xmlrpc' => 'xmlrpc', 'wp_maintenance' => 'maintenance', 'wp_http' => 'https'];
        $da = array_intersect_key($schritte, array_flip(array_column(static::checks($info), 'key')));
        // Eine Lücke ohne neue Version kann niemand mit einem Klick schließen
        return static::summary($info)['updates'] > 0 ? $da : array_diff($da, ['update']);
    }

    /** Was vor dem Beheben gesagt werden muss; leer, wenn nichts verloren geht. @param array<string, string> $schritte */
    public static function fixWarning(array $schritte): string
    {
        $text = '';
        foreach (['plugins' => 'wordpress.fix_confirm_plugins', 'xmlrpc' => 'wordpress.fix_confirm_xmlrpc'] as $schritt => $schluessel) {
            if (in_array($schritt, $schritte, true)) {
                $text .= t($schluessel) . ' ';
            }
        }

        return $text === '' ? '' : $text . t('wordpress.fix_confirm');
    }

    /**
     * Gemeldete Punkte beheben.
     *
     * @param list<string> $keys leer = alle, die gehen
     * @return array{webserver: bool, queued: bool}
     */
    public static function fix(array $website, array $keys = []): array
    {
        if (!static::allowedOnWebsite($website)) {
            throw new RuntimeException(t('wordpress.not_allowed'));
        }
        $info = static::info($website);
        $schritte = static::fixable($info);
        if ($keys !== []) {
            $schritte = array_intersect_key($schritte, array_flip($keys));
        }
        if ($schritte === []) {
            throw new RuntimeException(t('wordpress.fix_nothing'));
        }
        if (static::busy((int) $website['id'])) {
            throw new RuntimeException(t('wordpress.busy'));
        }

        // Erst der Auftrag: Lehnt er ab, ist auch keine Einstellung geändert
        $lauf = array_values(array_unique(array_intersect($schritte, self::FIX_STEPS)));
        if ($lauf !== []) {
            $inaktiv = in_array('plugins', $lauf, true) ? array_column(array_filter((array) ($info['scan']['plugins'] ?? []),
                static fn ($p): bool => ($p['status'] ?? '') === 'inactive' && static::validPackage((string) ($p['name'] ?? ''))), 'name') : [];
            static::queue($website, 'wp-fix', array_slice($inaktiv, 0, 40), ['fixes' => $lauf]);
        } elseif (in_array('scan', $schritte, true)) {
            static::queue($website, 'wp-scan');
        }

        $e = (array) ($info['settings'] ?? []);
        $harden = in_array('harden', $schritte, true);
        $xmlrpc = in_array('xmlrpc', $schritte, true);
        $webserver = ($harden || $xmlrpc) && static::saveSettings($website, $harden || (int) ($e['harden'] ?? 0) === 1,
            $xmlrpc || (int) ($e['xmlrpc'] ?? 0) === 1, (string) ($e['auto_update'] ?? 'off'), (int) ($e['smart'] ?? 1) === 1);

        return ['webserver' => $webserver, 'queued' => $lauf !== [] || in_array('scan', $schritte, true)];
    }

    /**
     * Regeln für den Webserver.
     *
     * @param array<string, mixed> $website
     * @return array{harden: bool, xmlrpc: bool}
     */
    public static function forVhost(array $website): array
    {
        $id = (int) ($website['id'] ?? 0);

        if ($id <= 0) {
            return ['harden' => false, 'xmlrpc' => false];
        }

        try {
            $werte = (new WordPressRepository())->forWebsite($id);
        } catch (\Throwable) {
            // Vor der Migration gibt es die Tabelle nicht; dann eben ohne.
            return ['harden' => false, 'xmlrpc' => false];
        }

        return ['harden' => (int) $werte['harden'] === 1, 'xmlrpc' => (int) $werte['xmlrpc'] === 1];
    }

    /**
     * Einstellungen speichern.
     *
     * @param array<string, mixed> $website
     * @return bool ob sich etwas am Webserver ändert — dann schreibt und
     *              wendet der Aufrufer die Konfiguration an
     */
    public static function saveSettings(array $website, bool $harden, bool $xmlrpc, string $auto, bool $smart): bool
    {
        if (!in_array($auto, self::AUTO_MODES, true)) {
            throw new RuntimeException(t('wordpress.invalid_mode'));
        }

        $repo = new WordPressRepository();
        $vorher = $repo->forWebsite((int) $website['id']);
        $repo->save((int) $website['id'], ['harden' => (int) $harden, 'xmlrpc' => (int) $xmlrpc,
            'auto_update' => $auto, 'smart' => (int) $smart]);

        if (static::isRemote($website)) {
            // Härtung und XML-RPC wirken im Server-Block des Knotens; der schreibt ihn selbst
            ClusterHosting::request($website, 'wordpress-settings', ['harden' => $harden, 'xmlrpc' => $xmlrpc,
                'auto_update' => $auto, 'smart' => $smart]);

            return false;
        }

        return (int) $vorher['harden'] !== (int) $harden || (int) $vorher['xmlrpc'] !== (int) $xmlrpc;
    }

    /**
     * wp-cron übernehmen oder zurückgeben.
     *
     * Die Aufgabe ruft wp-cron.php alle fünf Minuten über die Adresse der
     * Webseite auf — genau das, was ein Besucher sonst nebenbei auslöst, nur
     * pünktlich und ohne dessen Wartezeit.
     *
     * @param array<string, mixed> $website
     */
    public static function cronTakeover(array $website, bool $an): void
    {
        if (static::isRemote($website)) {
            throw new RuntimeException(t('wordpress.cron_remote'));
        }
        $id = (int) $website['id'];
        $repo = new WordPressRepository();
        $aufgaben = new CronRepository();
        $einstellungen = $repo->forWebsite($id);
        $vorhanden = $einstellungen['cron_task_id'] === null ? null : $aufgaben->find((int) $einstellungen['cron_task_id']);

        // Zuerst wp-config.php — scheitert das Einreihen, bleibt alles, wie es war.
        static::queue($website, $an ? 'wp-cron-off' : 'wp-cron-on');

        if ($an) {
            if ($vorhanden === null || (int) $vorhanden['website_id'] !== $id) {
                $aufgabe = $aufgaben->create($id, 'WordPress-Cron', 'url', '/wp-cron.php?doing_wp_cron', '',
                    '*/5 * * * *', true);
                $repo->save($id, ['cron_task_id' => $aufgabe]);
            } else {
                $aufgaben->setEnabled((int) $vorhanden['id'], true);
            }

            return;
        }

        if ($vorhanden !== null && (int) $vorhanden['website_id'] === $id) {
            $aufgaben->delete((int) $vorhanden['id']);
        }
        $repo->save($id, ['cron_task_id' => null]);
    }

    /** @param array<string, mixed> $website */
    public static function cronActive(array $website): bool
    {
        $einstellungen = (new WordPressRepository())->forWebsite((int) $website['id']);

        return $einstellungen['cron_task_id'] !== null
            && (new CronRepository())->find((int) $einstellungen['cron_task_id']) !== null;
    }

    /**
     * Alle Webseiten mit WordPress, die dieses Konto sehen darf.
     *
     * @param list<array<string, mixed>> $webseiten
     * @return list<array{website: array<string, mixed>, info: array<string, mixed>, summary: array<string, mixed>, job: ?array<string, mixed>}>
     */
    public static function overview(array $webseiten): array
    {
        $liste = [];

        foreach ($webseiten as $website) {
            if (static::detect($website) === null) {
                continue;
            }

            $info = static::info($website);
            $liste[] = ['website' => $website, 'info' => $info, 'summary' => static::summary($info),
                'job' => static::read((int) $website['id']), 'allowed' => static::allowedOnWebsite($website)];
        }

        return $liste;
    }

    /**
     * Viele Webseiten auf einmal: einreihen, was geht, und sagen, was nicht.
     *
     * @param list<array<string, mixed>> $webseiten
     * @param array<string, mixed> $extra
     * @return array{queued: int, skipped: int}
     */
    public static function bulk(array $webseiten, string $aktion, array $extra = []): array
    {
        $ja = 0;
        $nein = 0;

        foreach ($webseiten as $website) {
            try {
                static::queue($website, $aktion, [], $extra);
                $ja++;
            } catch (RuntimeException) {
                $nein++;
            }
        }

        return ['queued' => $ja, 'skipped' => $nein];
    }

    /**
     * Automatische Aktualisierungen, einmal am Tag je Webseite.
     *
     * Läuft im Planer, ohne angemeldeten Benutzer. Geprüft wird deshalb hier:
     * gehört die Webseite einem Kunden, muss dessen Paket WordPress erlauben.
     *
     * @return int eingereihte Läufe
     */
    public static function autoUpdate(\DateTimeImmutable $jetzt): int
    {
        if (!static::available()) {
            return 0;
        }

        $repo = new WordPressRepository();
        $webseiten = new WebsiteRepository();
        $stunde = (int) App::config('wordpress.auto_update_hour', 3);
        $gezaehlt = 0;

        if ((int) $jetzt->format('G') !== $stunde) {
            return 0;
        }

        foreach ($repo->all() as $zeile) {
            $modus = (string) $zeile['auto_update'];
            if ($modus === 'off' || substr((string) ($zeile['last_auto'] ?? ''), 0, 10) === $jetzt->format('Y-m-d')) {
                continue;
            }

            $website = $webseiten->find((int) $zeile['website_id']);
            if ($website === null || $website['status'] !== 'active' || static::detect($website) === null) {
                continue;
            }
            if (!FeatureAccess::ownerAllows($website, 'wordpress')) {
                continue;
            }

            try {
                static::queueAsSystem($website, 'wp-update', [], [
                    'parts' => $modus === 'minor' ? ['core'] : ['core', 'plugins', 'themes'],
                    'minor' => $modus === 'minor',
                    'smart' => (int) $zeile['smart'] === 1,
                    'auto' => true,
                ]);
                $repo->save((int) $website['id'], ['last_auto' => $jetzt->format('Y-m-d H:i:s')]);
                $gezaehlt++;
            } catch (RuntimeException) {
                // Läuft gerade etwas — morgen wieder.
            }
        }

        return $gezaehlt;
    }
}
