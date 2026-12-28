<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use PDOException;
use Throwable;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Prüft, ob der Server für Sernuvio eingerichtet ist.
 *
 * Dieselben Punkte, die install.sh herstellt, werden hier nachgesehen — einmal
 * für die Kommandozeile (bin/doctor.php) und einmal für die Oberfläche. So gibt
 * es keine zwei Wahrheiten darüber, was „fertig eingerichtet" heißt.
 *
 * Jeder Punkt hat einen Zustand:
 *   ok    passt
 *   warn  fehlt, aber nur ein Teil von Sernuvio braucht es
 *   fail  ohne das geht es nicht
 */
final class SystemCheck
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    /** Marke, die das Installationsskript hinterlässt. */
    public const MARKER = '/etc/sernuvio/installed';

    /** PHP-Erweiterungen, ohne die nichts läuft. */
    private const REQUIRED_EXTENSIONS = ['pdo', 'pdo_sqlite', 'sodium', 'mbstring', 'json', 'fileinfo'];

    /** Erweiterungen, die nur einzelne Bereiche brauchen. */
    private const OPTIONAL_EXTENSIONS = ['curl' => 'msg.ext_curl', 'gd' => 'msg.ext_gd'];
    private const HELPERS = ['sernuvio-apply', 'sernuvio-php', 'sernuvio-cert', 'sernuvio-discover', 'sernuvio-update', 'sernuvio-site-isolation', 'sernuvio-mail', 'sernuvio-fpm-pool'];

    /** Ist das Installationsskript gelaufen? */
    public static function installed(): bool
    {
        return is_file(self::MARKER);
    }

    public static function installedAt(): ?string
    {
        if (!is_file(self::MARKER)) {
            return null;
        }

        $text = trim((string) @file_get_contents(self::MARKER));

        return $text === '' ? null : mb_substr($text, 0, 200);
    }

    /**
     * Die schnellen Punkte, die auf jeder Seite geprüft werden dürfen.
     * Kein Prozessstart, kein Netz.
     *
     * @return list<array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}>
     */
    public function quick(): array
    {
        return [
            $this->checkSecret(),
            $this->checkStorage(),
            $this->checkMigrations(),
        ];
    }

    /**
     * Alles, auch was einen Prozess startet.
     *
     * @return list<array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}>
     */
    public function all(): array
    {
        return array_merge(
            [
                $this->checkPhp(),
                $this->checkExtensions(),
            ],
            $this->quick(),
            [
                $this->checkPanelUser(),
                $this->checkVhostRoot(),
                $this->checkWebserver(),
                $this->checkFpmSockets(),
                ...$this->checkFpmSandbox(),
                $this->checkHelpers(),
                $this->checkSudo(),
                $this->checkScheduler(),
                $this->checkBrowser(),
                $this->checkBackups(),
                $this->checkProgram('git', 'git', 'Git-Anbindung'),
                $this->checkProgram('certbot', 'certbot', t('msg.zertifikate_von_let_s_encrypt')),
                $this->checkWebrootBases(),
                $this->checkComposer(),
                $this->checkPython(),
                $this->checkTerminal(),
                $this->checkMysql(),
                $this->checkDns(),
                $this->checkMail(),
                $this->checkWebmail(),
                ...(Postgres::enabled() ? [$this->checkPostgres()] : []),
                $this->checkUrl(),
                $this->checkAnalytics(),
                ...Plugins::checks(),
            ]
        );
    }

    /** Wie viele Punkte je Zustand. @return array{ok: int, warn: int, fail: int} */
    public function summary(?array $checks = null): array
    {
        $checks = $checks ?? $this->all();
        $zahl = [self::OK => 0, self::WARN => 0, self::FAIL => 0];

        foreach ($checks as $check) {
            $zahl[$check['state']] = ($zahl[$check['state']] ?? 0) + 1;
        }

        return $zahl;
    }

    // --- Einzelne Punkte ---------------------------------------------------

    private function checkPhp(): array
    {
        $ok = version_compare(PHP_VERSION, '8.2.0', '>=');

        return $this->result(
            'php',
            t('website.php_version'),
            $ok ? self::OK : self::FAIL,
            PHP_VERSION,
            $ok ? '' : t('msg.braucht_php')
        );
    }

    private function checkExtensions(): array
    {
        $fehlt = [];
        foreach (self::REQUIRED_EXTENSIONS as $ext) {
            if (!extension_loaded($ext)) {
                $fehlt[] = $ext;
            }
        }

        $optional = [];
        foreach (self::OPTIONAL_EXTENSIONS as $ext => $wofuer) {
            if (!extension_loaded($ext)) {
                $optional[] = $ext . ' (' . t($wofuer) . ')';
            }
        }

        if ($fehlt !== []) {
            return $this->result('extensions', t('msg.php_erweiterungen'), self::FAIL,
                t('msg.fehlt', ['v1' => implode(', ', $fehlt)]),
                t('msg.nachinstallieren_etwa_mit_apt_install_php', ['v1' => $fehlt[0]]));
        }

        if ($optional !== []) {
            return $this->result('extensions', t('msg.php_erweiterungen'), self::WARN,
                t('msg.fehlt', ['v1' => implode(', ', $optional)]),
                t('msg.nicht_zwingend_aber_einzelne_bereiche_arbe'));
        }

        return $this->result('extensions', t('msg.php_erweiterungen'), self::OK, t('msg.alle_vorhanden'), '');
    }

    private function checkSecret(): array
    {
        $secret = (string) App::config('secret', '');

        if ($secret === '') {
            return $this->result('secret', t('msg.schluessel'), self::FAIL, t('msg.nicht_gesetzt'),
                t('msg.das_installationsskript_legt_ihn_unter_etc'));
        }

        if (strlen($secret) < 32) {
            return $this->result('secret', t('msg.schluessel'), self::FAIL, t('msg.zu_kurz'),
                t('msg.mindestens_32_zeichen_achtung_ein_neuer_sc'));
        }

        return $this->result('secret', t('msg.schluessel'), self::OK, t('msg.zeichen', ['v1' => strlen($secret)]), '');
    }

    private function checkStorage(): array
    {
        $ordner = array_filter([
            App::root() . '/storage',
            (string) App::config('hosting.staging_dir', ''),
            (string) App::config('php.jobs_dir', ''),
            (string) App::config('ssl.jobs_dir', ''),
            (string) App::config('ssl.status_dir', ''),
            (string) App::config('git.jobs_dir', ''),
            (string) App::config('git.run_dir', ''),
            (string) App::config('cron.run_dir', ''),
            (string) App::config('screenshots.dir', ''),
            (string) App::config('backups.dir', ''),
            (string) App::config('backups.run_dir', ''),
            (string) App::config('monitor.run_dir', ''),
        ], static fn (string $p): bool => $p !== '');

        $fehlt = [];
        foreach ($ordner as $pfad) {
            if (!is_dir($pfad) || !is_writable($pfad)) {
                $fehlt[] = str_replace(App::root() . '/', '', self::tidyPath($pfad));
            }
        }

        if ($fehlt !== []) {
            return $this->result('storage', t('msg.ablageordner'), self::FAIL,
                t('msg.nicht_beschreibbar', ['v1' => implode(', ', array_slice($fehlt, 0, 6))]),
                t('msg.dem_webserver_benutzer_uebereignen_etwa_ch'));
        }

        return $this->result('storage', t('msg.ablageordner'), self::OK, t('msg.ordner_beschreibbar', ['v1' => count($ordner)]), '');
    }

    private function checkMigrations(): array
    {
        try {
            $offen = Migrator::pendingForApp();
        } catch (PDOException $exception) {
            return $this->result('database', t('msg.datenbank'), self::FAIL, $exception->getMessage(),
                t('msg.erreichbar_bei_sqlite_muss_der_ordner_stor'));
        }

        if ($offen !== []) {
            return $this->result('database', t('msg.datenbank'), self::FAIL,
                count($offen) . ' Migration(en) offen',
                t('msg.php_bin_migrate_php_ausfuehren'));
        }

        return $this->result('database', t('msg.datenbank'), self::OK, t('msg.auf_dem_neuesten_stand'), '');
    }

    private function checkWebserver(): array
    {
        $gewaehlt = (string) App::config('hosting.webserver', 'nginx');
        $programm = $gewaehlt === 'apache' ? ['apache2', 'httpd'] : ['nginx'];

        foreach ($programm as $name) {
            $pfad = $this->which($name);
            if ($pfad !== null) {
                return $this->result('webserver', t('msg.webserver'), self::OK, $pfad, '');
            }
        }

        return $this->result('webserver', t('msg.webserver'), self::WARN,
            t('msg.nicht_gefunden', ['v1' => implode(' / ', $programm)]),
            t('msg.ohne_ihn_lassen_sich_die_erzeugten_konfigu'));
    }

    /**
     * Zeigt die Vorgabe für die PHP-Version auf einen Socket, den es gibt?
     *
     * Das ist die Falle, die auf einem frischen Server zuschlägt: die
     * Konfiguration sagt 8.3, installiert ist 8.4. Der Webserver nimmt jede
     * neue Webseite an und beantwortet dann jede PHP-Datei mit 502 — und zwar
     * ohne dass irgendwo „falsch" steht.
     */
    private function checkFpmSockets(): array
    {
        $vorhanden = Hosting::installedFpmVersions();
        $vorgabe = Hosting::shortVersion((string) App::config('hosting.default_php_version', ''));
        $benutzt = Hosting::phpVersion('');

        if ($vorhanden === []) {
            return $this->result(
                'fpm',
                'PHP-FPM',
                self::WARN,
                t('msg.kein_socket_gefunden'),
                t('msg.erwartet_wird_ohne_fpm_beantwortet_der_web', ['v1' => self::tidyPath(Hosting::fpmSocket(''))])
            );
        }

        $liste = implode(', ', $vorhanden);

        if ($vorgabe !== '' && !in_array($vorgabe, $vorhanden, true)) {
            return $this->result(
                'fpm',
                'PHP-FPM',
                self::WARN,
                t('msg.vorgabe_fehlt_es_greift', ['v1' => $vorgabe, 'v2' => $benutzt]),
                t('msg.vorhanden_entweder_php_nachinstallieren_od', ['v1' => $liste, 'v2' => $vorgabe, 'v3' => $benutzt])
            );
        }

        $auswahl = $vorgabe === '' ? 'automatisch: ' : 'Vorgabe: ';

        return $this->result('fpm', 'PHP-FPM', self::OK, $liste . ' (' . $auswahl . $benutzt . ')', '');
    }

    /** Abgeschotteter PHP-Dienst (Debian 13): Die root-Helfer erben ein schreibgeschütztes /etc. Siehe deploy/fpm-sandbox.sh. */
    private function checkFpmSandbox(): array
    {
        $systemctl = $this->which('systemctl');
        $pools = glob('/etc/php/*/fpm/pool.d/sernuvio-panel.conf') ?: [];
        if ($systemctl === null || $pools === []) {
            return [];
        }
        $dienst = 'php' . basename(dirname((string) end($pools), 3)) . '-fpm.service';
        $lauf = ProcessRunner::run([$systemctl, 'show', $dienst, '-p', 'ProtectSystem', '-p', 'RestrictNamespaces'], null, ['LC_ALL' => 'C'], 5, 4096, '');

        return $lauf['code'] !== 0 || preg_match('/=(?!no$|$)/m', trim($lauf['output'])) !== 1 ? []
            : [$this->result('fpm_sandbox', t('syscheck.fpm_sandbox'), self::FAIL, $dienst, t('syscheck.fpm_sandbox_hint'))];
    }

    private function checkHelpers(): array
    {
        $fehlt = [];
        $fremd = [];

        foreach (self::HELPERS as $helfer) {
            $pfad = '/usr/local/sbin/' . $helfer;

            if (!is_file($pfad)) {
                $fehlt[] = $helfer;

                continue;
            }

            // Der Helfer muss root gehören, sonst wäre er über sudo ein Freibrief
            if (function_exists('fileowner') && @fileowner($pfad) !== 0) {
                $fremd[] = $helfer;
            }
        }

        if ($fremd !== []) {
            return $this->result('helpers', t('msg.helfer'), self::FAIL,
                t('msg.gehoeren_nicht_root', ['v1' => implode(', ', $fremd)]),
                t('msg.chown_root_root_usr_local_sbin_sernuvio_un'));
        }

        if ($fehlt !== []) {
            return $this->result('helpers', t('msg.helfer'), self::WARN,
                t('msg.fehlt', ['v1' => implode(', ', $fehlt)]),
                t('msg.ohne_sie_lassen_sich_vhosts_php_pakete_und'));
        }

        return $this->result('helpers', t('msg.helfer'), self::OK, t('msg.alle_vorhanden'), '');
    }

    private function checkSudo(): array
    {
        $sudo = $this->which('sudo');
        if ($sudo === null) {
            return $this->result('sudo', t('msg.sudo_regel'), self::WARN, t('msg.sudo_nicht_gefunden'), '');
        }

        // -l prüft die Berechtigung für genau dieses Kommando, ohne es zu starten. Alle
        // zugleich: nacheinander summierte sich das auf die längste Prüfung der Seite.
        $laeufe = [];
        foreach (self::HELPERS as $helfer) {
            $leitungen = [];
            $laeufe[$helfer] = @proc_open([$sudo, '-n', '-l', '--', '/usr/local/sbin/' . $helfer],
                [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $leitungen, null,
                ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C']);
        }
        $fehlt = [];
        $ende = microtime(true) + 3;
        foreach ($laeufe as $helfer => $lauf) {
            $code = -1;
            while (is_resource($lauf)) {
                $stand = proc_get_status($lauf);
                if (!$stand['running'] || microtime(true) > $ende) {
                    $code = $stand['running'] ? -1 : $stand['exitcode'];
                    if ($stand['running']) {
                        proc_terminate($lauf, 9);
                    }
                    proc_close($lauf);
                    break;
                }
                usleep(2000);
            }
            if ($code !== 0) {
                $fehlt[] = $helfer;
            }
        }

        if ($fehlt !== []) {
            // Ist auf einem eingerichteten Server kein einziger erlaubt, kann das Panel fast nichts
            return $this->result('sudo', t('msg.sudo_regel'), count($fehlt) === count(self::HELPERS) && self::installed() ? self::FAIL : self::WARN,
                t('msg.nicht_erlaubt', ['v1' => implode(', ', $fehlt)]),
                t('msg.install_sh_richtet_die_regel_fuer_den_pane'));
        }

        return $this->result('sudo', t('msg.sudo_regel'), self::OK, t('msg.alle_helfer_erlaubt'), '');
    }

    private function checkScheduler(): array
    {
        if (!CronManager::isEnabled()) {
            return $this->result('scheduler', t('msg.planer'), self::WARN, t('msg.abgeschaltet'), '');
        }

        $cron = new CronManager();

        if ($cron->schedulerAlive()) {
            $letzter = $cron->lastBeat();

            return $this->result('scheduler', t('msg.planer'), self::OK,
                t('msg.zuletzt', ['v1' => $letzter?->format('d.m.Y H:i') ?? t('msg.gerade_eben')]), '');
        }

        return $this->result('scheduler', t('msg.planer'), self::WARN, t('msg.laeuft_nicht'),
            t('msg.diese_zeile_gehoert_in_die_crontab', ['v1' => CronManager::crontabLine()]));
    }

    private function checkBrowser(): array
    {
        if (!ScreenshotManager::isEnabled()) {
            return $this->result('browser', t('msg.browser_fuer_vorschaubilder'), self::WARN, t('msg.abgeschaltet'), '');
        }

        $shots = new ScreenshotManager();
        $browser = $shots->binary();

        return $browser === null
            ? $this->result('browser', t('msg.browser_fuer_vorschaubilder'), self::WARN, t('msg.nicht_gefunden_2'),
                ScreenshotManager::installHint())
            : $this->result('browser', t('msg.browser_fuer_vorschaubilder'), self::OK, $browser, '');
    }

    private function checkBackups(): array
    {
        if (!BackupManager::isEnabled()) {
            return $this->result('backups', t('msg.sicherungen'), self::WARN, t('msg.abgeschaltet'), '');
        }

        $manager = new BackupManager();
        $problem = $manager->problem();

        if ($problem !== '') {
            return $this->result('backups', t('msg.sicherungen'), self::WARN, t('msg.werkzeug_fehlt'), $problem);
        }

        try {
            $ablage = self::tidyPath($manager->dir());
        } catch (RuntimeException $fehler) {
            return $this->result('backups', t('msg.sicherungen'), self::FAIL, t('msg.kein_ablageort'), $fehler->getMessage());
        }

        if (!is_dir($ablage)) {
            // Der Ordner entsteht bei der ersten Sicherung; prüfen lässt sich
            // nur, ob das übergeordnete Verzeichnis beschreibbar ist.
            return is_writable(dirname($ablage))
                ? $this->result('backups', t('msg.sicherungen'), self::OK, t('msg.bereit_noch_nichts_gesichert'), '')
                : $this->result('backups', t('msg.sicherungen'), self::FAIL, t('msg.ablage_nicht_beschreibbar'),
                    t('msg.verzeichnis_anlegen_und_dem_webserver_benu', ['v1' => $ablage]));
        }

        if (!is_writable($ablage)) {
            return $this->result('backups', t('msg.sicherungen'), self::FAIL, t('msg.ablage_nicht_beschreibbar'),
                t('msg.dem_webserver_benutzer_geben', ['v1' => $ablage]));
        }

        $frei = $manager->freeBytes();

        return $this->result('backups', t('msg.sicherungen'), self::OK,
            $frei === null ? $ablage : t('msg.frei', ['v1' => $ablage, 'v2' => $this->bytes($frei)]), '');
    }

    private function bytes(int $bytes): string
    {
        $einheiten = ['B', 'KB', 'MB', 'GB', 'TB'];
        $wert = (float) $bytes;
        $i = 0;

        while ($wert >= 1024 && $i < count($einheiten) - 1) {
            $wert /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $wert : number_format($wert, 1, ',', '.')) . ' ' . $einheiten[$i];
    }

    private function checkProgram(string $name, string $id, string $wofuer): array
    {
        $pfad = $this->which($name);

        return $pfad === null
            ? $this->result($id, $name, self::WARN, t('msg.nicht_gefunden_2'), t('msg.wird_gebraucht_fuer', ['v1' => $wofuer]))
            : $this->result($id, $name, self::OK, $pfad, '');
    }

    private function checkMysql(): array
    {
        if (!(bool) App::config('mysql.enabled', false)) {
            return $this->result('mysql', 'MySQL / MariaDB', self::WARN, t('msg.abgeschaltet'), '');
        }

        try {
            (new MysqlManager())->connection();

            return $this->result('mysql', 'MySQL / MariaDB', self::OK, t('msg.erreichbar'), '');
        } catch (Throwable $exception) {
            return $this->result('mysql', 'MySQL / MariaDB', self::WARN,
                mb_substr($exception->getMessage(), 0, 160),
                App::config('mysql.admin_password', '') === ''
                    ? t('msg.mysql_einrichten', ['repair' => t('setup.health_change'), 'local' => t('setup.database_local')])
                    : t('msg.zugangsdaten_stehen_im_abschnitt_mysql_der'));
        }
    }

    /** PowerDNS: Schlüssel lesbar und die API antwortet. */
    private function checkDns(): array
    {
        $api = PowerDns::fromConfig();
        if ($api === null) {
            return $this->result('dns', t('msg.dns_server'), self::WARN, t('msg.nicht_eingerichtet'),
                t('msg.install_sh_richtet_powerdns_ein_abschaltba'));
        }

        try {
            $zonen = count($api->zones());

            return $this->result('dns', t('msg.dns_server'), self::OK, t('msg.powerdns_antwortet', ['v1' => $zonen]), '');
        } catch (Throwable $exception) {
            return $this->result('dns', t('msg.dns_server'), self::WARN, mb_substr($exception->getMessage(), 0, 160),
                t('msg.pruefen_systemctl_status_pdns_und_journalc'));
        }
    }

    /** Ohne eingetragene Adresse gibt es keinen Link zum Zurücksetzen des Passworts (PasswordReset). */
    private function checkUrl(): array
    {
        $url = trim((string) App::config('url', ''));

        return $url === ''
            ? $this->result('url', t('syscheck.url'), self::WARN, t('syscheck.url_missing'), t('syscheck.url_hint'))
            : $this->result('url', t('syscheck.url'), self::OK, $url, '');
    }

    /** Mail: Helfer da, Postfix, Dovecot und OpenDKIM laufen. */
    private function checkMail(): array
    {
        if ($this->which('postconf') === null) {
            return $this->result('mail', 'Mail', self::WARN, t('msg.nicht_eingerichtet'),
                t('msg.install_sh_richtet_postfix_dovecot_und_ope'));
        }

        $dienste = ['postfix', 'dovecot', 'opendkim'];
        $namen = ['Postfix', 'Dovecot', 'OpenDKIM'];
        if ($this->which('rspamd') !== null) {
            $dienste[] = 'rspamd';
            $namen[] = 'Rspamd';
        }
        $ergebnis = $this->run(array_merge(['systemctl', 'is-active'], $dienste), 5);
        $zustaende = preg_split('/\s+/', trim($ergebnis['output'])) ?: [];
        $aus = [];
        foreach ($namen as $i => $name) {
            if (($zustaende[$i] ?? '') !== 'active') {
                $aus[] = $name;
            }
        }

        if ($aus !== []) {
            return $this->result('mail', 'Mail', self::WARN, t('msg.laeuft_nicht_2', ['v1' => implode(', ', $aus)]),
                t('msg.pruefen_systemctl_status_postfix_dovecot_o'));
        }

        // Selbst ausgestellt nehmen andere Mailserver hin, Mailprogramme meist nicht
        $zertifikat = trim($this->run(['postconf', '-h', 'smtpd_tls_cert_file'], 5)['output']);
        if ($zertifikat === '' || str_contains($zertifikat, 'snakeoil')) {
            return $this->result('mail', 'Mail', self::WARN, t('msg.laufen_tls_selbst', ['v1' => implode(', ', $namen)]),
                t('msg.sobald_es_ein_let_s_encrypt_zertifikat_fue'));
        }

        return $this->result('mail', 'Mail', self::OK, t('msg.laufen_tls_mit', ['v1' => implode(', ', $namen), 'v2' => basename(dirname($zertifikat))]), '');
    }

    /** Statistik: Matomo auf dem Hauptserver erreichbar, oder auf einem Knoten mit dem Hauptserver verbunden. */
    private function checkAnalytics(): array
    {
        $config = Analytics::config();
        if ($config === null) {
            return $this->result('analytics', t('msg.statistik'), self::WARN, t('msg.nicht_eingerichtet'),
                t('msg.install_sh_richtet_matomo_auf_dem_hauptser'));
        }
        if ($config['role'] !== 'primary') {
            return $this->result('analytics', t('msg.statistik'), self::OK, t('msg.schickt_an', ['v1' => $config['import_url']]), '');
        }
        try {
            $version = (new Analytics())->api('API.getMatomoVersion', [], 5);
            $text = t('msg.matomo_unter', ['v1' => (string) ($version['value'] ?? '?'), 'v2' => $config['public_path']]);
            // Automatische Aktualisierung: Fehler oder seit Tagen nicht gelaufen
            $update = Analytics::updateStatus();
            if ($update === null || $update['checked_at'] < time() - 3 * 86400) {
                return $this->result('analytics', t('msg.statistik'), self::WARN, t('msg.aktualisierung_laeuft_nicht', ['v1' => $text]),
                    t('msg.taeglich_per_etc_cron_d_sernuvio_analytics'));
            }
            if ($update['result'] !== 'ok') {
                return $this->result('analytics', t('msg.statistik'), self::WARN, t('msg.aktualisierung_fehlgeschlagen', ['v1' => $text]), $update['message']);
            }

            return $this->result('analytics', t('msg.statistik'), self::OK, $text, '');
        } catch (\Throwable $fehler) {
            return $this->result('analytics', t('msg.statistik'), self::WARN, t('msg.matomo_antwortet_nicht'), $fehler->getMessage());
        }
    }

    private function checkPostgres(): array
    {
        $grund = Postgres::problem();

        return $this->result('postgres', 'PostgreSQL', $grund === null ? self::OK : self::FAIL, $grund ?? Postgres::server()['host'] . ':' . Postgres::server()['port'], '');
    }

    /** Webmail: Roundcube installiert, Pool-Socket da. */
    private function checkWebmail(): array
    {
        if (!is_file('/opt/sernuvio-webmail/current/public_html/index.php')) {
            return $this->result('webmail', 'Webmail', self::WARN, t('msg.nicht_eingerichtet'),
                t('msg.install_sh_richtet_roundcube_unter_webmail'));
        }
        $version = basename((string) realpath('/opt/sernuvio-webmail/current'));
        if (!file_exists('/run/php/sernuvio-webmail.sock')) {
            return $this->result('webmail', 'Webmail', self::WARN, t('msg.roundcube_php_fpm_pool_laeuft_nicht', ['v1' => $version]),
                t('msg.pruefen_systemctl_status_php_fpm_und_etc_p'));
        }

        return $this->result('webmail', 'Webmail', self::OK, t('msg.roundcube_unter', ['v1' => $version]), '');
    }

    // --- Werkzeug ----------------------------------------------------------

    /**
     * Macht aus "/pfad/config/../storage" wieder "/pfad/storage". realpath
     * hilft hier nicht: der Ordner muss dafür schon existieren.
     */
    public static function tidyPath(string $path): string
    {
        $teile = [];

        foreach (explode('/', $path) as $teil) {
            if ($teil === '' || $teil === '.') {
                continue;
            }

            if ($teil === '..') {
                array_pop($teile);

                continue;
            }

            $teile[] = $teil;
        }

        return (str_starts_with($path, '/') ? '/' : '') . implode('/', $teile);
    }

    private function which(string $name): ?string
    {
        if (preg_match('#^[A-Za-z0-9._-]+$#', $name) !== 1) {
            return null;
        }

        foreach (explode(':', (string) (getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin')) as $verzeichnis) {
            if ($verzeichnis === '') {
                continue;
            }

            $pfad = rtrim($verzeichnis, '/') . '/' . $name;
            if (is_executable($pfad)) {
                return $pfad;
            }
        }

        return null;
    }

    /**
     * @param list<string> $args
     * @return array{code: int, output: string}
     */
    private function run(array $args, int $timeout): array
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($args, $descriptors, $pipes, null, [
            'PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
            'LC_ALL' => 'C',
        ]);

        if (!is_resource($process)) {
            return ['code' => -1, 'output' => ''];
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $ende = microtime(true) + max(2, $timeout);

        while (true) {
            $status = proc_get_status($process);
            $output .= (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

            if (!$status['running']) {
                break;
            }

            if (microtime(true) > $ende) {
                proc_terminate($process, 9);
                break;
            }

            usleep(20000);
        }

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                $output .= (string) stream_get_contents($pipe);
                fclose($pipe);
            }
        }

        $code = proc_close($process);

        return ['code' => $code === -1 ? $status['exitcode'] : $code, 'output' => $output];
    }

    /** @return array{id: string, label: string, state: string, detail: string, hint: string} */
    /**
     * Kommt die Oberfläche an die Dateien der Webseiten?
     *
     * Seit Oberfläche und Webserver verschiedene Benutzer sind, hängt der
     * Dateimanager daran, dass das Basisverzeichnis für sie betretbar und
     * beschreibbar ist. Liegt es an einer Stelle, die nur root betreten darf
     * (etwa unter /root), scheitert jeder Schreibvorgang — und zwar mit einer
     * Meldung über fehlende Rechte, deren Ursache man lange sucht.
     */
    private function checkVhostRoot(): array
    {
        $label = t('msg.verzeichnis_der_webseiten');
        $wurzel = rtrim((string) App::config('hosting.vhost_root', '/var/www/vhosts'), '/');

        if ($wurzel === '') {
            return $this->result('vhost_root', $label, self::WARN, t('msg.hosting_vhost_root_ist_leer'),
                t('msg.ohne_basisverzeichnis_lassen_sich_keine_we'));
        }

        if (!is_dir($wurzel)) {
            // Entweder gibt es das Verzeichnis nicht — oder ein übergeordnetes
            // lässt uns nicht hinein. Das sieht von hier gleich aus, verlangt
            // aber Gegenteiliges.
            $darueber = dirname($wurzel);

            if (!is_readable($darueber)) {
                return $this->result('vhost_root', $label, self::FAIL,
                    t('msg.nicht_erreichbar', ['v1' => $wurzel]),
                    t('msg.laesst_den_benutzer_der_oberflaeche_nicht', ['v1' => $darueber]));
            }

            return $this->result('vhost_root', $label, self::WARN, t('msg.fehlt', ['v1' => $wurzel]),
                t('msg.anlegen_mit_sudo_install_d_o_g_m_2775', ['v1' => (string) App::config('hosting.web_user', 'www-data'), 'v2' => Hosting::webGroup(), 'v3' => $wurzel]));
        }

        if (!is_readable($wurzel)) {
            return $this->result('vhost_root', $label, self::FAIL, t('msg.nicht_lesbar', ['v1' => $wurzel]),
                t('msg.ein_uebergeordnetes_verzeichnis_laesst_den'));
        }

        if (!is_writable($wurzel)) {
            return $this->result('vhost_root', $label, self::WARN, t('msg.nicht_beschreibbar', ['v1' => $wurzel]),
                t('msg.die_gruppe_braucht_schreibrecht_sudo_chgrp', ['v1' => Hosting::webGroup(), 'v2' => $wurzel, 'v3' => $wurzel, 'v4' => App::root()]));
        }

        $rechte = @fileperms($wurzel);
        $setgid = $rechte !== false && ($rechte & 02000) !== 0;

        return $this->result('vhost_root', $label, self::OK,
            self::tidyPath($wurzel) . ($setgid ? ' (2775)' : t('msg.ohne_setgid')),
            $setgid ? '' : t('msg.ohne_setgid_erben_neue_verzeichnisse_die_g', ['v1' => $wurzel]));
    }

    /**
     * Läuft die Oberfläche unter einem eigenen Benutzer?
     *
     * Bis Version 0.12 war sie derselbe Benutzer wie die Webseiten. Damit kam
     * der Code jeder gehosteten Webseite an den Schlüssel, an die Datenbank
     * mit allen Hashes und verschlüsselten Zugängen und an den Ablageordner,
     * aus dem der privilegierte Helfer die Webserver-Konfiguration übernimmt.
     * Eine verwundbare Webseite genügte dann für alles.
     *
     * Geprüft wird außerdem die Gegenrichtung: ohne Mitgliedschaft in der
     * Gruppe des Webservers käme die Oberfläche an die Dateien der Webseiten
     * nicht heran, und der Dateimanager wäre nur noch lesend.
     */
    private function checkPanelUser(): array
    {
        $label = t('msg.eigener_benutzer');
        $webBenutzer = (string) App::config('hosting.web_user', 'www-data');
        $webGruppe = Hosting::webGroup();

        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            return $this->result('panel_user', $label, self::WARN, t('msg.posix_funktionen_fehlen'),
                t('msg.ohne_php_posix_laesst_sich_der_eigene_benu'));
        }

        $eigen = @posix_getpwuid(posix_geteuid());
        $name = is_array($eigen) ? (string) $eigen['name'] : '?';

        if ($name === $webBenutzer) {
            return $this->result('panel_user', $label, self::WARN,
                t('msg.oberflaeche_und_webseiten_laufen_beide_als', ['v1' => $name]),
                t('msg.der_code_einer_gehosteten_webseite_kann_da'));
        }

        // Kommt die Oberfläche an die Dateien der Webseiten?
        $gruppen = function_exists('posix_getgroups') ? posix_getgroups() : [];
        $webGid = function_exists('posix_getgrnam') ? @posix_getgrnam($webGruppe) : false;
        $drin = is_array($webGid) && in_array((int) $webGid['gid'], $gruppen, true);

        if ($webGruppe !== '' && !$drin) {
            return $this->result('panel_user', $label, self::WARN,
                t('msg.aber_nicht_in_der_gruppe', ['v1' => $name, 'v2' => $webGruppe]),
                t('msg.ohne_diese_gruppe_kann_die_oberflaeche_dat', ['v1' => $webGruppe, 'v2' => $name]));
        }

        // Der Schlüssel darf dem Webserver gerade nicht mehr gehören
        $hinweis = '';
        $schluessel = (string) (getenv('SERNUVIO_SECRET_FILE') ?: '/etc/sernuvio/secret');

        if (is_file($schluessel) && function_exists('posix_getgrgid')) {
            $stat = @stat($schluessel);
            $gruppe = $stat === false ? false : @posix_getgrgid($stat['gid']);

            if (is_array($gruppe) && (string) $gruppe['name'] === $webGruppe) {
                $hinweis = t('msg.der_schluessel_gehoert_noch_der_gruppe_ein', ['v1' => $webGruppe]);
            }
        }

        return $this->result('panel_user', $label,
            $hinweis === '' ? self::OK : self::WARN,
            t('msg.getrennt_von_den_webseiten', [
                'v1' => $name . ($webGruppe === '' ? '' : t('msg.in_der_gruppe', ['v1' => $webGruppe])),
                'v2' => $webBenutzer,
            ]),
            $hinweis);
    }

    /**
     * Liegen die Dokumentenverzeichnisse der Webseiten unterhalb der
     * Verzeichnisse, die certbot freigegeben sind?
     *
     * Diese Prüfung gibt es, weil der Fehler sonst erst beim Anfordern eines
     * Zertifikats auffällt, und zwar an einer Webseite — nicht am Server, wo
     * er hingehört. Ein Panel, das eine gewachsene Installation übernimmt,
     * findet seine Webseiten regelmäßig außerhalb des eigenen
     * Basisverzeichnisses.
     *
     * @return array{id: string, label: string, state: string, detail: string, hint: string}
     */
    private function checkWebrootBases(): array
    {
        $label = t('msg.basis_fuer_zertifikate');
        $basen = AcmeCheck::bases();

        if ($basen === []) {
            return $this->result('webroot_base', $label, self::WARN, t('msg.webroot_base_ist_leer'),
                t('msg.in_cert_conf_eintragen'));
        }

        try {
            $webseiten = (new WebsiteRepository())->all();
        } catch (Throwable) {
            // Ohne Datenbank gibt es nichts zu vergleichen. Dass sie fehlt,
            // meldet bereits der Punkt darüber.
            return $this->result('webroot_base', $label, self::OK, implode(', ', $basen), '');
        }

        $draussen = [];
        foreach ($webseiten as $webseite) {
            // Webseiten auf einem Knoten bleiben außen vor: ihr Verzeichnis
            // liegt auf dem anderen Server, und von hier aufgelöst wäre es
            // eine Aussage über den falschen Rechner. Extern verwaltete
            // vHosts bleiben dagegen drin — auch für sie wird der ACME-Pfad
            // geprüft.
            if ((int) ($webseite['hosting_server_id'] ?? 0) > 0) {
                continue;
            }

            // Gefragt wird dieselbe Stelle, die später beim Anfordern
            // entscheidet — nicht `document_root` von Hand: bei einer
            // isolierten Webseite ist der ACME-Pfad ein anderer, und zwar
            // einer, der absichtlich außerhalb der Basisverzeichnisse liegt.
            $pfad = AcmeCheck::webroot($webseite);
            $ziel = $pfad === '' ? false : realpath($pfad);

            if ($ziel === false || !is_dir($ziel)) {
                continue;
            }

            if (!AcmeCheck::rootAllowed($pfad)) {
                $draussen[dirname(rtrim($ziel, '/'))] = true;
            }
        }

        if ($draussen === []) {
            return $this->result('webroot_base', $label, self::OK, implode(', ', $basen), '');
        }

        $fehlend = array_slice(array_keys($draussen), 0, 3);

        return $this->result('webroot_base', $label, self::WARN,
            t('msg.verzeichnis_se_ausserhalb', ['v1' => count($draussen), 'v2' => implode(', ', $fehlend)]),
            t('msg.fuer_diese_webseiten_laesst_sich_kein_zert', ['v1' => implode(', ', $basen)]));
    }

    /**
     * Ist Composer da, und wenn nicht: was fehlt?
     *
     * Zwei verschiedene Zustände mit zwei verschiedenen Antworten. Fehlt der
     * Helfer, muss install.sh laufen — das kann die Oberfläche nicht. Fehlt
     * nur Composer selbst, kann sie es: dann hängt an diesem Punkt ein Knopf.
     *
     * @return array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}
     */
    private function checkComposer(): array
    {
        $label = t('check.composer');

        if (!ComposerManager::installed()) {
            return $this->result('composer', $label, self::WARN, t('composer.not_installed'),
                'sudo ./install.sh');
        }

        $pfad = ComposerManager::binary();

        if ($pfad === null) {
            return $this->result('composer', $label, self::WARN, t('composer.binary_missing'),
                t('composer.provision_hint'),
                ['url' => '/settings/system/composer', 'label' => t('composer.provision')]);
        }

        return $this->result('composer', $label, self::OK, $pfad, '');
    }

    /**
     * Ist Python da — und zwar mit dem venv-Modul?
     *
     * Der Interpreter allein genügt nicht. Debian und Ubuntu liefern `venv`
     * und `ensurepip` in einem eigenen Paket aus, und ohne das scheitert der
     * erste Lauf mit einer Meldung, die nach einem Fehler des Projekts
     * aussieht statt nach einem fehlenden Paket. Also wird hier gefragt, was
     * später gebraucht wird, und nicht nur, ob eine Datei existiert.
     *
     * @return array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}
     */
    private function checkPython(): array
    {
        $label = t('check.python');

        if (!PythonManager::installed()) {
            return $this->result('python', $label, self::WARN, t('python.not_installed'), 'sudo ./install.sh');
        }

        $pfad = PythonManager::binary();

        if ($pfad === null) {
            return $this->result('python', $label, self::WARN, t('python.binary_missing'),
                'apt-get install python3');
        }

        $ergebnis = $this->run([$pfad, '-c', 'import venv, ensurepip; print(1)'], 10);

        if ($ergebnis['code'] !== 0) {
            return $this->result('python', $label, self::WARN, t('msg.venv_fehlt', ['v1' => $pfad]),
                'apt-get install python3-venv');
        }

        $version = $this->run([$pfad, '--version'], 10);

        return $this->result('python', $label, self::OK,
            trim($version['output']) === '' ? $pfad : trim($version['output']) . ' (' . $pfad . ')', '');
    }

    /**
     * Steht das Terminal einer isolierten Webseite?
     *
     * Der Punkt, der einen bestimmten Abend erspart: das Jail bekommt eine
     * Kopie von busybox, und ist die dynamisch gebunden, braucht sie dort
     * auch ihren Lader. Fehlt der, meldet der Kernel „No such file or
     * directory" für eine Datei, die sichtbar im Jail liegt. Der Helfer legt
     * die Bibliotheken inzwischen mit hinein; hier steht, welcher der beiden
     * Fälle vorliegt, damit niemand raten muss.
     *
     * @return array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}
     */
    private function checkTerminal(): array
    {
        $label = t('check.terminal');

        if (!Terminal::available()) {
            return $this->result('terminal', $label, self::WARN, t('terminal.not_installed'),
                'sudo ./install.sh');
        }

        $busybox = Terminal::busybox();

        if ($busybox === null) {
            return $this->result('terminal', $label, self::WARN, t('terminal.busybox_missing'),
                'apt-get install busybox-static');
        }

        if (!$busybox['static']) {
            return $this->result('terminal', $label, self::OK,
                $busybox['path'] . ' — ' . t('terminal.busybox_dynamic'),
                t('terminal.busybox_dynamic_hint'));
        }

        return $this->result('terminal', $label, self::OK, $busybox['path'], '');
    }

    /**
     * @param ?array{url: string, label: string} $aktion
     * @return array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}
     */
    private function result(string $id, string $label, string $state, string $detail, string $hint,
        ?array $aktion = null): array
    {
        return ['id' => $id, 'label' => $label, 'state' => $state, 'detail' => $detail,
            'hint' => $hint, 'action' => $aktion];
    }
}
