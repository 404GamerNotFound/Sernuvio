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
    private const OPTIONAL_EXTENSIONS = ['curl' => 'Abrufe geplanter Aufgaben', 'gd' => 'Verkleinern der Vorschaubilder'];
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
                $this->checkHelpers(),
                $this->checkSudo(),
                $this->checkScheduler(),
                $this->checkBrowser(),
                $this->checkBackups(),
                $this->checkProgram('git', 'git', 'Git-Anbindung'),
                $this->checkProgram('certbot', 'certbot', 'Zertifikate von Let\'s Encrypt'),
                $this->checkWebrootBases(),
                $this->checkComposer(),
                $this->checkPython(),
                $this->checkTerminal(),
                $this->checkMysql(),
                $this->checkDns(),
                $this->checkMail(),
                $this->checkWebmail(),
                $this->checkAnalytics(),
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
            'PHP-Version',
            $ok ? self::OK : self::FAIL,
            PHP_VERSION,
            $ok ? '' : 'Sernuvio braucht PHP 8.2 oder neuer.'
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
                $optional[] = $ext . ' (' . $wofuer . ')';
            }
        }

        if ($fehlt !== []) {
            return $this->result('extensions', 'PHP-Erweiterungen', self::FAIL,
                'fehlt: ' . implode(', ', $fehlt),
                'Nachinstallieren, etwa mit apt install php-' . $fehlt[0] . '.');
        }

        if ($optional !== []) {
            return $this->result('extensions', 'PHP-Erweiterungen', self::WARN,
                'fehlt: ' . implode(', ', $optional),
                'Nicht zwingend, aber einzelne Bereiche arbeiten ohne sie eingeschränkt.');
        }

        return $this->result('extensions', 'PHP-Erweiterungen', self::OK, 'alle vorhanden', '');
    }

    private function checkSecret(): array
    {
        $secret = (string) App::config('secret', '');

        if ($secret === '') {
            return $this->result('secret', 'Schlüssel', self::FAIL, 'nicht gesetzt',
                'Das Installationsskript legt ihn unter /etc/sernuvio/secret an.');
        }

        if (strlen($secret) < 32) {
            return $this->result('secret', 'Schlüssel', self::FAIL, 'zu kurz',
                'Mindestens 32 Zeichen. Achtung: ein neuer Schlüssel macht gespeicherte Zugangsdaten unlesbar.');
        }

        return $this->result('secret', 'Schlüssel', self::OK, strlen($secret) . ' Zeichen', '');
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
            return $this->result('storage', 'Ablageordner', self::FAIL,
                'nicht beschreibbar: ' . implode(', ', array_slice($fehlt, 0, 6)),
                'Dem Webserver-Benutzer übereignen, etwa chown -R www-data storage/.');
        }

        return $this->result('storage', 'Ablageordner', self::OK, count($ordner) . ' Ordner beschreibbar', '');
    }

    private function checkMigrations(): array
    {
        try {
            $offen = Migrator::pendingForApp();
        } catch (PDOException $exception) {
            return $this->result('database', 'Datenbank', self::FAIL, $exception->getMessage(),
                'Erreichbar? Bei SQLite muss der Ordner storage/ beschreibbar sein.');
        }

        if ($offen !== []) {
            return $this->result('database', 'Datenbank', self::FAIL,
                count($offen) . ' Migration(en) offen',
                'php bin/migrate.php ausführen.');
        }

        return $this->result('database', 'Datenbank', self::OK, 'auf dem neuesten Stand', '');
    }

    private function checkWebserver(): array
    {
        $gewaehlt = (string) App::config('hosting.webserver', 'nginx');
        $programm = $gewaehlt === 'apache' ? ['apache2', 'httpd'] : ['nginx'];

        foreach ($programm as $name) {
            $pfad = $this->which($name);
            if ($pfad !== null) {
                return $this->result('webserver', 'Webserver', self::OK, $pfad, '');
            }
        }

        return $this->result('webserver', 'Webserver', self::WARN,
            implode(' / ', $programm) . ' nicht gefunden',
            'Ohne ihn lassen sich die erzeugten Konfigurationen nicht anwenden.');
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
                'kein Socket gefunden',
                'Erwartet wird ' . self::tidyPath(Hosting::fpmSocket('')) . '. '
                    . 'Ohne FPM beantwortet der Webserver jede PHP-Datei mit 502.'
            );
        }

        $liste = implode(', ', $vorhanden);

        if ($vorgabe !== '' && !in_array($vorgabe, $vorhanden, true)) {
            return $this->result(
                'fpm',
                'PHP-FPM',
                self::WARN,
                'Vorgabe ' . $vorgabe . ' fehlt, es greift ' . $benutzt,
                'Vorhanden: ' . $liste . '. Entweder PHP ' . $vorgabe . ' nachinstallieren '
                    . 'oder hosting.default_php_version auf ' . $benutzt . ' setzen.'
            );
        }

        $auswahl = $vorgabe === '' ? 'automatisch: ' : 'Vorgabe: ';

        return $this->result('fpm', 'PHP-FPM', self::OK, $liste . ' (' . $auswahl . $benutzt . ')', '');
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
            return $this->result('helpers', 'Helfer', self::FAIL,
                'gehören nicht root: ' . implode(', ', $fremd),
                'chown root:root /usr/local/sbin/sernuvio-* und chmod 755.');
        }

        if ($fehlt !== []) {
            return $this->result('helpers', 'Helfer', self::WARN,
                'fehlt: ' . implode(', ', $fehlt),
                'Ohne sie lassen sich vHosts, PHP-Pakete und Zertifikate nicht verwalten.');
        }

        return $this->result('helpers', 'Helfer', self::OK, 'alle vorhanden', '');
    }

    private function checkSudo(): array
    {
        $sudo = $this->which('sudo');
        if ($sudo === null) {
            return $this->result('sudo', 'sudo-Regel', self::WARN, 'sudo nicht gefunden', '');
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
            return $this->result('sudo', 'sudo-Regel', self::WARN,
                'nicht erlaubt: ' . implode(', ', $fehlt),
                'install.sh richtet die Regel für den Panel-Benutzer ein.');
        }

        return $this->result('sudo', 'sudo-Regel', self::OK, 'alle Helfer erlaubt', '');
    }

    private function checkScheduler(): array
    {
        if (!CronManager::isEnabled()) {
            return $this->result('scheduler', 'Planer', self::WARN, 'abgeschaltet', '');
        }

        $cron = new CronManager();

        if ($cron->schedulerAlive()) {
            $letzter = $cron->lastBeat();

            return $this->result('scheduler', 'Planer', self::OK,
                'zuletzt ' . ($letzter?->format('d.m.Y H:i') ?? 'gerade eben'), '');
        }

        return $this->result('scheduler', 'Planer', self::WARN, 'läuft nicht',
            'Diese Zeile gehört in die Crontab: ' . CronManager::crontabLine());
    }

    private function checkBrowser(): array
    {
        if (!ScreenshotManager::isEnabled()) {
            return $this->result('browser', 'Browser für Vorschaubilder', self::WARN, 'abgeschaltet', '');
        }

        $shots = new ScreenshotManager();
        $browser = $shots->binary();

        return $browser === null
            ? $this->result('browser', 'Browser für Vorschaubilder', self::WARN, 'nicht gefunden',
                ScreenshotManager::installHint())
            : $this->result('browser', 'Browser für Vorschaubilder', self::OK, $browser, '');
    }

    private function checkBackups(): array
    {
        if (!BackupManager::isEnabled()) {
            return $this->result('backups', 'Sicherungen', self::WARN, 'abgeschaltet', '');
        }

        $manager = new BackupManager();
        $problem = $manager->problem();

        if ($problem !== '') {
            return $this->result('backups', 'Sicherungen', self::WARN, 'Werkzeug fehlt', $problem);
        }

        try {
            $ablage = self::tidyPath($manager->dir());
        } catch (RuntimeException $fehler) {
            return $this->result('backups', 'Sicherungen', self::FAIL, 'kein Ablageort', $fehler->getMessage());
        }

        if (!is_dir($ablage)) {
            // Der Ordner entsteht bei der ersten Sicherung; prüfen lässt sich
            // nur, ob das übergeordnete Verzeichnis beschreibbar ist.
            return is_writable(dirname($ablage))
                ? $this->result('backups', 'Sicherungen', self::OK, 'bereit, noch nichts gesichert', '')
                : $this->result('backups', 'Sicherungen', self::FAIL, 'Ablage nicht beschreibbar',
                    'Verzeichnis anlegen und dem Webserver-Benutzer geben: ' . $ablage);
        }

        if (!is_writable($ablage)) {
            return $this->result('backups', 'Sicherungen', self::FAIL, 'Ablage nicht beschreibbar',
                'Dem Webserver-Benutzer geben: ' . $ablage);
        }

        $frei = $manager->freeBytes();

        return $this->result('backups', 'Sicherungen', self::OK,
            $frei === null ? $ablage : $ablage . ' (frei: ' . $this->bytes($frei) . ')', '');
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
            ? $this->result($id, $name, self::WARN, 'nicht gefunden', 'Wird gebraucht für: ' . $wofuer . '.')
            : $this->result($id, $name, self::OK, $pfad, '');
    }

    private function checkMysql(): array
    {
        if (!(bool) App::config('mysql.enabled', false)) {
            return $this->result('mysql', 'MySQL / MariaDB', self::WARN, 'abgeschaltet', '');
        }

        try {
            (new MysqlManager())->connection();

            return $this->result('mysql', 'MySQL / MariaDB', self::OK, 'erreichbar', '');
        } catch (Throwable $exception) {
            return $this->result('mysql', 'MySQL / MariaDB', self::WARN,
                mb_substr($exception->getMessage(), 0, 160),
                'Zugangsdaten stehen im Abschnitt mysql der Konfiguration.');
        }
    }

    /** PowerDNS: Schlüssel lesbar und die API antwortet. */
    private function checkDns(): array
    {
        $api = PowerDns::fromConfig();
        if ($api === null) {
            return $this->result('dns', 'DNS-Server', self::WARN, 'nicht eingerichtet',
                'install.sh richtet PowerDNS ein (abschaltbar mit --without-dns).');
        }

        try {
            $zonen = count($api->zones());

            return $this->result('dns', 'DNS-Server', self::OK, 'PowerDNS antwortet, ' . $zonen . ' Zone(n)', '');
        } catch (Throwable $exception) {
            return $this->result('dns', 'DNS-Server', self::WARN, mb_substr($exception->getMessage(), 0, 160),
                'Prüfen: systemctl status pdns und journalctl -u pdns');
        }
    }

    /** Mail: Helfer da, Postfix, Dovecot und OpenDKIM laufen. */
    private function checkMail(): array
    {
        if ($this->which('postconf') === null) {
            return $this->result('mail', 'Mail', self::WARN, 'nicht eingerichtet',
                'install.sh richtet Postfix, Dovecot und OpenDKIM ein (abschaltbar mit --without-mail).');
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
            return $this->result('mail', 'Mail', self::WARN, 'läuft nicht: ' . implode(', ', $aus),
                'Prüfen: systemctl status postfix dovecot opendkim');
        }

        // Selbst ausgestellt nehmen andere Mailserver hin, Mailprogramme meist nicht
        $zertifikat = trim($this->run(['postconf', '-h', 'smtpd_tls_cert_file'], 5)['output']);
        if ($zertifikat === '' || str_contains($zertifikat, 'snakeoil')) {
            return $this->result('mail', 'Mail', self::WARN, implode(', ', $namen) . ' laufen, TLS selbst ausgestellt',
                'Sobald es ein Let\'s-Encrypt-Zertifikat für den Mailnamen gibt (etwa eine Webseite mit diesem Namen und SSL), '
                . 'stellt sernuvio-mail-tls Postfix und Dovecot um. Sofort: sudo /usr/local/sbin/sernuvio-mail-tls');
        }

        return $this->result('mail', 'Mail', self::OK, implode(', ', $namen) . ' laufen, TLS mit ' . basename(dirname($zertifikat)), '');
    }

    /** Statistik: Matomo auf dem Hauptserver erreichbar, oder auf einem Knoten mit dem Hauptserver verbunden. */
    private function checkAnalytics(): array
    {
        $config = Analytics::config();
        if ($config === null) {
            return $this->result('analytics', 'Statistik', self::WARN, 'nicht eingerichtet',
                'install.sh richtet Matomo auf dem Hauptserver ein (abschaltbar mit --without-analytics). '
                . 'Andere Server verbindet der Hauptserver selbst oder: php bin/analytics.php connect URL TOKEN');
        }
        if ($config['role'] !== 'primary') {
            return $this->result('analytics', 'Statistik', self::OK, 'schickt an ' . $config['import_url'], '');
        }
        try {
            $version = (new Analytics())->api('API.getMatomoVersion', [], 5);
            $text = 'Matomo ' . (string) ($version['value'] ?? '?') . ' unter ' . $config['public_path'];
            // Automatische Aktualisierung: Fehler oder seit Tagen nicht gelaufen
            $update = Analytics::updateStatus();
            if ($update === null || $update['checked_at'] < time() - 3 * 86400) {
                return $this->result('analytics', 'Statistik', self::WARN, $text . ', Aktualisierung läuft nicht',
                    'Täglich per /etc/cron.d/sernuvio-analytics. Von Hand: sudo sernuvio-analytics-update; Protokoll: /var/log/sernuvio-analytics-update.log');
            }
            if ($update['result'] !== 'ok') {
                return $this->result('analytics', 'Statistik', self::WARN, $text . ', Aktualisierung fehlgeschlagen', $update['message']);
            }

            return $this->result('analytics', 'Statistik', self::OK, $text, '');
        } catch (\Throwable $fehler) {
            return $this->result('analytics', 'Statistik', self::WARN, 'Matomo antwortet nicht', $fehler->getMessage());
        }
    }

    /** Webmail: Roundcube installiert, Pool-Socket da. */
    private function checkWebmail(): array
    {
        if (!is_file('/opt/sernuvio-webmail/current/public_html/index.php')) {
            return $this->result('webmail', 'Webmail', self::WARN, 'nicht eingerichtet',
                'install.sh richtet Roundcube unter /webmail/ ein (abschaltbar mit --without-webmail).');
        }
        $version = basename((string) realpath('/opt/sernuvio-webmail/current'));
        if (!file_exists('/run/php/sernuvio-webmail.sock')) {
            return $this->result('webmail', 'Webmail', self::WARN, 'Roundcube ' . $version . ', PHP-FPM-Pool läuft nicht',
                'Prüfen: systemctl status php*-fpm und /etc/php/*/fpm/pool.d/sernuvio-webmail.conf');
        }

        return $this->result('webmail', 'Webmail', self::OK, 'Roundcube ' . $version . ' unter /webmail/', '');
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
        $label = 'Verzeichnis der Webseiten';
        $wurzel = rtrim((string) App::config('hosting.vhost_root', '/var/www/vhosts'), '/');

        if ($wurzel === '') {
            return $this->result('vhost_root', $label, self::WARN, 'hosting.vhost_root ist leer.',
                'Ohne Basisverzeichnis lassen sich keine Webseiten anlegen.');
        }

        if (!is_dir($wurzel)) {
            // Entweder gibt es das Verzeichnis nicht — oder ein übergeordnetes
            // lässt uns nicht hinein. Das sieht von hier gleich aus, verlangt
            // aber Gegenteiliges.
            $darueber = dirname($wurzel);

            if (!is_readable($darueber)) {
                return $this->result('vhost_root', $label, self::FAIL,
                    'nicht erreichbar: ' . $wurzel,
                    $darueber . ' lässt den Benutzer der Oberfläche nicht hinein. Das Basisverzeichnis '
                    . 'gehört an eine Stelle wie /var/www/vhosts, nicht unter ein Verzeichnis, '
                    . 'das nur root betreten darf.');
            }

            return $this->result('vhost_root', $label, self::WARN, 'fehlt: ' . $wurzel,
                'Anlegen mit: sudo install -d -o ' . (string) App::config('hosting.web_user', 'www-data')
                . ' -g ' . Hosting::webGroup() . ' -m 2775 ' . $wurzel);
        }

        if (!is_readable($wurzel)) {
            return $this->result('vhost_root', $label, self::FAIL, 'nicht lesbar: ' . $wurzel,
                'Ein übergeordnetes Verzeichnis lässt den Benutzer der Oberfläche nicht hinein. '
                . 'Das Basisverzeichnis gehört an eine Stelle wie /var/www/vhosts, nicht unter /root.');
        }

        if (!is_writable($wurzel)) {
            return $this->result('vhost_root', $label, self::WARN, 'nicht beschreibbar: ' . $wurzel,
                'Die Gruppe braucht Schreibrecht: sudo chgrp ' . Hosting::webGroup() . ' ' . $wurzel
                . ' && sudo chmod 2775 ' . $wurzel . ' — danach sudo php ' . App::root()
                . '/bin/share-files.php für die vorhandenen Webseiten.');
        }

        $rechte = @fileperms($wurzel);
        $setgid = $rechte !== false && ($rechte & 02000) !== 0;

        return $this->result('vhost_root', $label, self::OK,
            self::tidyPath($wurzel) . ($setgid ? ' (2775)' : ' (ohne setgid)'),
            $setgid ? '' : 'Ohne setgid erben neue Verzeichnisse die Gruppe nicht: sudo chmod 2775 ' . $wurzel);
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
        $label = 'Eigener Benutzer';
        $webBenutzer = (string) App::config('hosting.web_user', 'www-data');
        $webGruppe = Hosting::webGroup();

        if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
            return $this->result('panel_user', $label, self::WARN, 'posix-Funktionen fehlen.',
                'Ohne php-posix lässt sich der eigene Benutzer nicht feststellen.');
        }

        $eigen = @posix_getpwuid(posix_geteuid());
        $name = is_array($eigen) ? (string) $eigen['name'] : '?';

        if ($name === $webBenutzer) {
            return $this->result('panel_user', $label, self::WARN,
                'Oberfläche und Webseiten laufen beide als ' . $name . '.',
                'Der Code einer gehosteten Webseite kann damit den Schlüssel und die Datenbank lesen. '
                . 'Umstellen mit: sudo ./install.sh (legt einen eigenen Benutzer und FPM-Pool an).');
        }

        // Kommt die Oberfläche an die Dateien der Webseiten?
        $gruppen = function_exists('posix_getgroups') ? posix_getgroups() : [];
        $webGid = function_exists('posix_getgrnam') ? @posix_getgrnam($webGruppe) : false;
        $drin = is_array($webGid) && in_array((int) $webGid['gid'], $gruppen, true);

        if ($webGruppe !== '' && !$drin) {
            return $this->result('panel_user', $label, self::WARN,
                $name . ', aber nicht in der Gruppe ' . $webGruppe . '.',
                'Ohne diese Gruppe kann die Oberfläche Dateien der Webseiten nur lesen. '
                . 'Nachholen mit: sudo usermod -aG ' . $webGruppe . ' ' . $name
                . ' und danach den FPM-Pool neu starten.');
        }

        // Der Schlüssel darf dem Webserver gerade nicht mehr gehören
        $hinweis = '';
        $schluessel = (string) (getenv('SERNUVIO_SECRET_FILE') ?: '/etc/sernuvio/secret');

        if (is_file($schluessel) && function_exists('posix_getgrgid')) {
            $stat = @stat($schluessel);
            $gruppe = $stat === false ? false : @posix_getgrgid($stat['gid']);

            if (is_array($gruppe) && (string) $gruppe['name'] === $webGruppe) {
                $hinweis = 'Der Schlüssel gehört noch der Gruppe ' . $webGruppe
                    . ' — eine gehostete Webseite kann ihn lesen. sudo ./install.sh holt das nach.';
            }
        }

        return $this->result('panel_user', $label,
            $hinweis === '' ? self::OK : self::WARN,
            $name . ($webGruppe === '' ? '' : ', in der Gruppe ' . $webGruppe)
                . ' — getrennt von den Webseiten (' . $webBenutzer . ').',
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
        $label = 'Basis für Zertifikate';
        $basen = AcmeCheck::bases();

        if ($basen === []) {
            return $this->result('webroot_base', $label, self::WARN, 'webroot_base ist leer',
                'In /etc/sernuvio/cert.conf eintragen, mehrere Pfade durch Komma getrennt.');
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
            count($draussen) . ' Verzeichnis(se) außerhalb: ' . implode(', ', $fehlend),
            'Für diese Webseiten lässt sich kein Zertifikat anfordern. In /etc/sernuvio/cert.conf '
            . 'bei webroot_base ergänzen, mehrere Pfade durch Komma getrennt — derzeit: '
            . implode(', ', $basen));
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
            return $this->result('python', $label, self::WARN, $pfad . ' — venv fehlt',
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
