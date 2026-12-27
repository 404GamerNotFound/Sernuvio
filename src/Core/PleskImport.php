<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Umzug aus Plesk: Verbindung, Bestandsaufnahme, Aufträge.
 *
 * **Weg.** Sernuvio verbindet sich per SSH mit dem Plesk-Server, so wie der
 * Plesk Migrator auch. Der Schlüssel entsteht hier (Ed25519, privat nur
 * verschlüsselt gespeichert); sein öffentlicher Teil kommt auf dem
 * Plesk-Server nach `/root/.ssh/authorized_keys`. Der Hostschlüssel wird
 * einmal geholt, angezeigt und erst nach Bestätigung vertraut — danach prüft
 * ssh streng (`StrictHostKeyChecking=yes`).
 *
 * **Bestand.** Aus der Plesk-Datenbank `psa` über `plesk db`: Webseiten mit
 * Hosting (`domains`, `hosting`), Aliasse, MySQL-Datenbanken und ihre
 * Benutzer, Postfächer. Die Auswertung (parse*) ist rein und getestet.
 *
 * **Übernahme** je Webseite in einem Auftrag (PleskMigration, Arbeiter
 * `bin/plesk-import.php`): Webseite anlegen, Dateien per tar über ssh,
 * Datenbanken mit dem Passwort-Hash der Benutzer (Konfigurationen wie
 * wp-config.php laufen weiter), Mail-Domain, Postfächer und Mails.
 *
 * Alle Teile eines Befehls auf dem Plesk-Server stammen aus geprüften Werten
 * (Hostname, Bezeichner, Pfad unter /var/www/vhosts) und gehen zusätzlich
 * durch escapeshellarg().
 */
final class PleskImport
{
    use JobFiles;

    public const JOB_PENDING = 'pending';
    public const JOB_RUNNING = 'running';
    public const JOB_DONE = 'done';
    public const JOB_FAILED = 'failed';

    public const PARTS = ['files', 'databases', 'mail', 'dns'];

    /** Ein Umzug großer Webseiten darf dauern. */
    private const STALE_AFTER_SECONDS = 6 * 3600;

    /** Wo Plesk Webseiten ablegt; Pfade außerhalb werden nicht übernommen. */
    private const PLESK_VHOSTS = '/var/www/vhosts';

    // --- Ablage -----------------------------------------------------------

    public static function dir(): string
    {
        return App::root() . '/storage/plesk-import';
    }

    protected function jobsDir(): string
    {
        return self::dir() . '/jobs';
    }

    protected function staleAfter(): int
    {
        return self::STALE_AFTER_SECONDS;
    }

    private static function ensureDir(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) {
            throw new RuntimeException(t('msg.ordner_nicht_anlegbar', ['v1' => $path]));
        }
        @chmod($path, 0700);
    }

    /** @return array{host: string, port: int, user: string, key: string, public: string, known_hosts: string, trusted: bool, checked: ?string, plesk: string} */
    public static function source(): array
    {
        $raw = @file_get_contents(self::dir() . '/source.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $data = is_array($data) ? $data : [];

        return [
            'host' => is_string($data['host'] ?? null) ? $data['host'] : '',
            'port' => is_int($data['port'] ?? null) ? $data['port'] : 22,
            'user' => is_string($data['user'] ?? null) ? $data['user'] : 'root',
            'key' => is_string($data['key'] ?? null) ? $data['key'] : '',
            'public' => is_string($data['public'] ?? null) ? $data['public'] : '',
            'known_hosts' => is_string($data['known_hosts'] ?? null) ? $data['known_hosts'] : '',
            'trusted' => ($data['trusted'] ?? false) === true,
            'checked' => is_string($data['checked'] ?? null) ? $data['checked'] : null,
            'plesk' => is_string($data['plesk'] ?? null) ? $data['plesk'] : '',
            'panel' => ($data['panel'] ?? '') === 'cpanel' ? 'cpanel' : 'plesk',
        ];
    }

    private static function saveSource(array $source): void
    {
        self::ensureDir(self::dir());
        $path = self::dir() . '/source.json';
        if (file_put_contents($path, json_encode($source, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new RuntimeException(t('msg.verbindung_liess_sich_nicht_speichern'));
        }
        @chmod($path, 0600);
    }

    public static function validHost(string $host): bool
    {
        return Hosting::isValidHostname($host) || filter_var($host, FILTER_VALIDATE_IP) !== false;
    }

    public static function validUser(string $user): bool
    {
        return preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) === 1;
    }

    /**
     * Ziel festlegen, Schlüssel erzeugen (nur beim ersten Mal oder bei neuem
     * Ziel) und den Hostschlüssel holen. Vertraut wird ihm erst mit trust().
     */
    public static function configure(string $host, int $port, string $user): array
    {
        if (!self::validHost($host) || $port < 1 || $port > 65535 || !self::validUser($user)) {
            throw new RuntimeException(t('plesk.invalid_target'));
        }
        $source = self::source();
        $sameTarget = $source['host'] === $host && $source['port'] === $port;
        if ($source['key'] === '') {
            $pair = (new GitManager())->generateKeyPair('plesk-import');
            $source['key'] = Crypto::encrypt($pair['private']);
            $source['public'] = $pair['public'];
        }
        $source['host'] = $host;
        $source['port'] = $port;
        $source['user'] = $user;
        if (!$sameTarget || $source['known_hosts'] === '') {
            $scan = ProcessRunner::run(['ssh-keyscan', '-T', '10', '-p', (string) $port, '-t', 'ed25519,ecdsa,rsa', $host],
                null, self::env(), 20, 65536);
            $lines = self::parseKeyscan($scan['output'], $host, $port);
            if ($lines === []) {
                throw new RuntimeException(t('plesk.keyscan_failed', ['host' => $host]));
            }
            $source['known_hosts'] = implode("\n", $lines) . "\n";
            $source['trusted'] = false;
            $source['checked'] = null;
        }
        self::saveSource($source);

        return $source;
    }

    /** Dem geholten Hostschlüssel vertrauen, nachdem der Fingerabdruck verglichen wurde. */
    public static function trust(): void
    {
        $source = self::source();
        if ($source['known_hosts'] === '') {
            throw new RuntimeException(t('plesk.not_configured'));
        }
        $source['trusted'] = true;
        self::saveSource($source);
    }

    /** Verbindung prüfen und erkennen, ob dort Plesk oder cPanel läuft. */
    public static function check(): string
    {
        $result = self::remote('if [ -x /usr/local/cpanel/cpanel ]; then echo "cPanel $(/usr/local/cpanel/cpanel -V)"; else plesk version; fi', 30);
        if ($result['code'] === 0 && preg_match('/^cPanel\s+([0-9][0-9.]*)/m', $result['output'], $match) === 1) {
            self::saveSource(['checked' => date('Y-m-d H:i:s'), 'plesk' => 'cPanel ' . $match[1], 'panel' => 'cpanel'] + self::source());

            return 'cPanel ' . $match[1];
        }
        if ($result['code'] !== 0 || preg_match('/Product version:\s*(.+)/i', $result['output'], $match) !== 1) {
            throw new RuntimeException(t('plesk.check_failed', ['output' => mb_substr(trim($result['output']), 0, 400)]));
        }
        $source = self::source();
        $source['checked'] = date('Y-m-d H:i:s');
        $source['plesk'] = 'Plesk ' . preg_replace('/^Plesk\s+/i', '', trim($match[1]));
        $source['panel'] = 'plesk';
        self::saveSource($source);

        return $source['plesk'];
    }

    /** Verbindung und Schlüssel vergessen. */
    public static function forget(): void
    {
        foreach (['source.json', 'inventory.json'] as $file) {
            @unlink(self::dir() . '/' . $file);
        }
    }

    /**
     * Fingerabdrücke der geholten Hostschlüssel, wie ssh sie zeigt.
     *
     * @return list<string>
     */
    public static function fingerprints(string $knownHosts): array
    {
        if ($knownHosts === '') {
            return [];
        }
        $file = self::tempFile('known', $knownHosts);
        try {
            $result = ProcessRunner::run(['ssh-keygen', '-l', '-f', $file], null, self::env(), 10);
        } finally {
            @unlink($file);
        }

        return array_values(array_filter(array_map('trim', explode("\n", $result['code'] === 0 ? $result['output'] : ''))));
    }

    // --- SSH --------------------------------------------------------------

    /**
     * Die Argumente für ssh. Schlüssel und known_hosts liegen nur für die
     * Dauer des Aufrufs als Datei vor (0600, storage/plesk-import/run).
     *
     * @return array{0: list<string>, 1: list<string>} Argumente und aufzuräumende Dateien
     */
    private static function sshArgs(): array
    {
        $source = self::source();
        if ($source['host'] === '' || $source['key'] === '' || !$source['trusted']) {
            throw new RuntimeException(t('plesk.not_configured'));
        }
        $key = self::tempFile('key', Crypto::decrypt($source['key']));
        $known = self::tempFile('known', $source['known_hosts']);

        return [[
            'ssh', '-i', $key, '-p', (string) $source['port'],
            '-o', 'BatchMode=yes', '-o', 'IdentitiesOnly=yes', '-o', 'StrictHostKeyChecking=yes',
            '-o', 'UserKnownHostsFile=' . $known, '-o', 'GlobalKnownHostsFile=/dev/null',
            '-o', 'ConnectTimeout=15', '-o', 'ServerAliveInterval=30', '-o', 'LogLevel=ERROR',
            $source['user'] . '@' . $source['host'], '--',
        ], [$key, $known]];
    }

    /** Umgebung für ssh und Hilfsprogramme: fester PATH, eigenes HOME, keine fremden Variablen. @return array<string, string> */
    private static function env(): array
    {
        $home = self::dir() . '/run';
        self::ensureDir($home);

        return ['PATH' => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C', 'HOME' => $home];
    }

    private static function tempFile(string $kind, string $content): string
    {
        $dir = self::dir() . '/run';
        self::ensureDir($dir);
        $path = $dir . '/' . $kind . '-' . bin2hex(random_bytes(8));
        $old = umask(0077);
        try {
            if (file_put_contents($path, $content) === false) {
                throw new RuntimeException(t('msg.arbeitsdatei_nicht_schreibbar'));
            }
        } finally {
            umask($old);
        }

        return $path;
    }

    /**
     * Einen Befehl auf dem Plesk-Server ausführen.
     *
     * @return array{code: int, output: string}
     */
    public static function remote(string $command, int $timeout = 120, int $limit = 8388608): array
    {
        [$args, $cleanup] = self::sshArgs();
        try {
            return ProcessRunner::run([...$args, $command], null, self::env(), $timeout, $limit);
        } finally {
            foreach ($cleanup as $file) {
                self::shred($file);
            }
        }
    }

    /**
     * Ausgabe eines entfernten Befehls in einen lokalen Befehl leiten
     * (`ssh … | tar -x …`). pipefail, damit ein abgebrochenes ssh als Fehler zählt.
     *
     * @param list<string> $local
     * @return array{code: int, output: string}
     */
    public static function pipe(string $command, array $local, int $timeout): array
    {
        [$args, $cleanup] = self::sshArgs();
        $quote = static fn (array $parts): string => implode(' ', array_map('escapeshellarg', $parts));
        try {
            return ProcessRunner::run(['bash', '-o', 'pipefail', '-c',
                $quote([...$args, $command]) . ' | ' . $quote($local)], null, self::env(), $timeout, 65536);
        } finally {
            foreach ($cleanup as $file) {
                self::shred($file);
            }
        }
    }

    /** Eine SQL-Abfrage auf der psa-Datenbank, Spalten durch Tabulator getrennt. */
    public static function query(string $sql): string
    {
        $result = self::remote((self::source()['panel'] === 'cpanel' ? 'mysql --defaults-file=/root/.my.cnf' : 'plesk db') . ' -N -B -e ' . escapeshellarg($sql), 120);
        if ($result['code'] !== 0) {
            throw new RuntimeException(t('plesk.query_failed', ['output' => mb_substr(trim($result['output']), 0, 400)]));
        }

        return $result['output'];
    }

    private static function shred(string $file): void
    {
        if (is_file($file)) {
            $size = (int) filesize($file);
            @file_put_contents($file, str_repeat("\0", max(1, $size)));
            @unlink($file);
        }
    }

    // --- Bestand ----------------------------------------------------------

    /**
     * Den Bestand vom Plesk-Server lesen und zwischenspeichern.
     *
     * @return list<array<string, mixed>>
     */
    public static function inventory(): array
    {
        if (self::source()['panel'] === 'cpanel') {
            return self::store(CpanelDetails::inventory());
        }
        $sites = self::parseSites(
            self::query("SELECT d.id, d.name, d.status, IFNULL(h.www_root, ''), IFNULL(h.php_handler_id, '') "
                . "FROM domains d JOIN hosting h ON h.dom_id = d.id WHERE d.htype = 'vrt_hst' ORDER BY d.name"),
            self::query('SELECT dom_id, name FROM domain_aliases'),
            self::query("SELECT db.dom_id, db.name, IFNULL(GROUP_CONCAT(u.login SEPARATOR ','), '') FROM data_bases db "
                . "LEFT JOIN db_users u ON u.db_id = db.id WHERE db.type = 'mysql' GROUP BY db.id, db.dom_id, db.name"),
            self::query("SELECT m.dom_id, m.mail_name FROM mail m WHERE m.postbox = 'true'")
        );

        return self::store(self::withDetails($sites));
    }

    /** @param list<array<string, mixed>> $sites @return list<array<string, mixed>> */
    private static function store(array $sites): array
    {
        self::ensureDir(self::dir());
        file_put_contents(self::dir() . '/inventory.json', json_encode(['read_at' => date('Y-m-d H:i:s'), 'sites' => $sites],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod(self::dir() . '/inventory.json', 0600);

        return $sites;
    }

    /**
     * DNS-Zone, Kunde und Paket zu jeder Webseite. Jede Abfrage für sich: kennt
     * eine Plesk-Version eine Tabelle nicht, fehlt nur dieser Teil, mit Hinweis.
     *
     * @param list<array<string, mixed>> $sites
     * @return list<array<string, mixed>>
     */
    private static function withDetails(array $sites): array
    {
        $versuch = static function (string $teil, callable $abfrage) use (&$sites): mixed {
            try {
                return $abfrage();
            } catch (\Throwable $fehler) {
                foreach ($sites as &$site) {
                    $site['skipped'][] = ['plesk.skip_part', ['part' => $teil]];
                }
                unset($site);
                error_log('Sernuvio Plesk import (' . $teil . '): ' . $fehler->getMessage());

                return null;
            }
        };
        $dns = $versuch('dns', static fn (): array => [
            'records' => PleskDetails::parseDns(self::query("SELECT d.id, r.type, r.host, r.val, IFNULL(r.opt, '') "
                . "FROM domains d JOIN dns_recs r ON r.dns_zone_id = d.dns_zone_id WHERE d.htype = 'vrt_hst'")),
            'ips' => PleskDetails::parseIps(self::query('SELECT ip_address FROM IP_Addresses')),
        ]);
        $kunden = $versuch('customers', static fn (): array => PleskDetails::parseCustomers(
            self::query("SELECT d.id, c.login, IFNULL(c.pname, ''), IFNULL(c.email, ''), c.type "
                . "FROM domains d JOIN clients c ON c.id = d.cl_id WHERE d.htype = 'vrt_hst'")));
        $pakete = $versuch('plans', static fn (): array => PleskDetails::parsePlans(
            self::query("SELECT s.object_id, t.id, t.name FROM Subscriptions s "
                . "JOIN PlansSubscriptions ps ON ps.subscription_id = s.id JOIN Templates t ON t.id = ps.plan_id "
                . "WHERE s.object_type = 'domain' AND t.type = 'domain'"),
            self::query("SELECT td.tmpl_id, td.element, td.value FROM TmplData td JOIN Templates t ON t.id = td.tmpl_id "
                . "WHERE t.type = 'domain' AND td.element IN ('" . implode("', '", array_keys(PleskDetails::LIMIT_MAP)) . "')")));

        return self::mergeDetails($sites, $dns, $kunden, $pakete);
    }

    /**
     * Die Einzelteile an die Webseiten hängen. Unterdomains liegen in Plesk in
     * der Zone der übergeordneten Domain und erben deren Kunden und Paket.
     *
     * @param list<array<string, mixed>> $sites
     * @param array{records: array<int, list<array<string, string>>>, ips: list<string>}|null $dns
     * @param array<int, array<string, string>>|null $kunden
     * @param array<int, array<string, mixed>>|null $pakete
     * @return list<array<string, mixed>>
     */
    public static function mergeDetails(array $sites, ?array $dns, ?array $kunden, ?array $pakete): array
    {
        $nachDomain = [];
        foreach ($sites as $site) {
            $nachDomain[(string) $site['domain']] = (int) ($site['plesk_id'] ?? 0);
        }
        foreach ($sites as &$site) {
            $id = (int) ($site['plesk_id'] ?? 0);
            $erbe = ($site['parent'] ?? '') !== '' ? ($nachDomain[(string) $site['parent']] ?? 0) : $id;
            $site['dns'] = ($site['parent'] ?? '') === '' && $dns !== null && ($dns['records'][$id] ?? []) !== []
                ? ['records' => $dns['records'][$id], 'old_ips' => $dns['ips']] : null;
            $site['customer'] = $kunden[$id] ?? $kunden[$erbe] ?? null;
            $site['plan'] = $pakete[$id] ?? $pakete[$erbe] ?? null;
        }
        unset($site);

        return $sites;
    }

    /** @return array{read_at: ?string, sites: list<array<string, mixed>>} */
    public static function cachedInventory(): array
    {
        $raw = @file_get_contents(self::dir() . '/inventory.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;

        return ['read_at' => is_string($data['read_at'] ?? null) ? $data['read_at'] : null,
            'sites' => is_array($data['sites'] ?? null) ? $data['sites'] : []];
    }

    /**
     * Die vier Abfragen zu einer Liste von Webseiten zusammenführen.
     * Was nicht passt, fällt mit Grund in 'skipped' — es wird nicht still übergangen.
     *
     * @return list<array<string, mixed>>
     */
    public static function parseSites(string $domains, string $aliases, string $databases, string $mail): array
    {
        $sites = [];
        foreach (self::rows($domains, 5) as [$id, $name, $status, $root, $handler]) {
            $name = strtolower($name);
            if (!Hosting::isValidHostname($name)) {
                continue;
            }
            $sites[(int) $id] = [
                'plesk_id' => (int) $id,
                'domain' => $name,
                'status' => $status === '0' ? 'active' : 'suspended',
                'root' => self::validRoot($root) ? rtrim($root, '/') : '',
                'php' => self::phpVersion($handler),
                'aliases' => [],
                'databases' => [],
                'mailboxes' => [],
                'skipped' => self::validRoot($root) ? [] : [['plesk.skip_root', ['path' => $root]]],
            ];
        }
        foreach (self::rows($aliases, 2) as [$domId, $alias]) {
            $alias = strtolower($alias);
            if (isset($sites[(int) $domId]) && Hosting::isValidHostname($alias)) {
                $sites[(int) $domId]['aliases'][] = $alias;
            }
        }
        foreach (self::rows($databases, 3) as [$domId, $db, $users]) {
            if (!isset($sites[(int) $domId])) {
                continue;
            }
            $valid = array_values(array_filter(explode(',', $users), [self::class, 'validDbUser']));
            if (!MysqlManager::isValidName($db)) {
                $sites[(int) $domId]['skipped'][] = ['plesk.skip_database', ['name' => $db]];
                continue;
            }
            $sites[(int) $domId]['databases'][] = ['name' => $db, 'users' => $valid];
        }
        foreach (self::rows($mail, 2) as [$domId, $local]) {
            $local = strtolower($local);
            if (isset($sites[(int) $domId]) && preg_match('/^[a-z0-9][a-z0-9._+-]{0,63}$/D', $local) === 1) {
                $sites[(int) $domId]['mailboxes'][] = $local;
            }
        }

        // Unterdomains: in Plesk eigene Domains mit eigenem Verzeichnis, hier
        // eigene Webseiten. Vermerkt wird die nächste übergeordnete Domain aus
        // demselben Bestand, und die Liste ordnet jede direkt unter sie —
        // so sieht der Umzug aus wie in Plesk, und angelegt wird in der
        // Reihenfolge Hauptdomain vor Unterdomain.
        $namen = array_column($sites, 'domain');
        foreach ($sites as $id => $site) {
            $sites[$id]['parent'] = Subdomains::closestParent((string) $site['domain'], $namen) ?? '';
        }

        return Subdomains::underParents(array_values($sites), 'domain', 'parent');
    }

    /** @return list<list<string>> */
    private static function rows(string $output, int $columns): array
    {
        $rows = [];
        foreach (explode("\n", str_replace("\r", '', $output)) as $line) {
            if ($line === '') {
                continue;
            }
            $cells = explode("\t", $line);
            if (count($cells) === $columns) {
                $rows[] = array_map(static fn (string $cell): string => $cell === 'NULL' ? '' : $cell, $cells);
            }
        }

        return $rows;
    }

    /**
     * Hinweis aus dem Bestand als Text, in der Sprache des Aufrufers. Der Bestand
     * speichert Schlüssel und Werte, damit die Oberfläche in jeder Sprache passt.
     */
    public static function note(mixed $note): string
    {
        if (is_array($note) && is_string($note[0] ?? null) && str_starts_with($note[0], 'plesk.')) {
            return t($note[0], is_array($note[1] ?? null) ? $note[1] : []);
        }
        return is_string($note) ? $note : '';
    }

    public static function validRoot(string $path): bool
    {
        return preg_match('#^' . self::PLESK_VHOSTS . '/[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*/?$#D', $path) === 1
            && !str_contains($path, '/..') && !str_contains($path, '/./');
    }

    public static function validDbUser(string $user): bool
    {
        return preg_match('/^[A-Za-z0-9_]{1,32}$/D', $user) === 1;
    }

    /** `plesk-php83-fpm` → `8.3`; unbekannt → '' (Vorgabe des Servers). */
    public static function phpVersion(string $handler): string
    {
        return preg_match('/php(\d)(\d{1,2})/', $handler, $match) === 1 ? $match[1] . '.' . $match[2] : '';
    }

    /**
     * Zeilen von `ssh-keyscan` auf passende known_hosts-Einträge beschränken.
     *
     * @return list<string>
     */
    public static function parseKeyscan(string $output, string $host, int $port): array
    {
        $name = $port === 22 ? $host : '[' . $host . ']:' . $port;
        $lines = [];
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (preg_match('#^(\S+) (ssh-ed25519|ecdsa-sha2-nistp(?:256|384|521)|ssh-rsa) ([A-Za-z0-9+/=]+)$#', $line, $match) === 1
                && $match[1] === $name) {
                $lines[] = $name . ' ' . $match[2] . ' ' . $match[3];
            }
        }

        return array_values(array_unique($lines));
    }

    /**
     * Ausgabe von `mail_auth_view`: Adresse → Klartext-Passwort, soweit Plesk es so hält.
     *
     * @return array<string, string>
     */
    public static function parseMailAuth(string $output): array
    {
        $passwords = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\|\s*(\S+@\S+)\s*\|[^|]*\|\s?(.*?)\s*\|\s*$/', $line, $match) === 1) {
                $address = strtolower($match[1]);
                if ($match[2] !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                    $passwords[$address] = $match[2];
                }
            }
        }

        return $passwords;
    }

    /**
     * Der übertragbare Passwort-Hash eines MySQL-Benutzers aus `SHOW CREATE USER`
     * (MySQL und MariaDB): nur mysql_native_password (`*` und 40 Hexzeichen).
     * caching_sha2_password lässt sich nicht zwischen MySQL und MariaDB tragen.
     */
    public static function nativeHash(string $showCreateUser): ?string
    {
        return preg_match('/\*[0-9A-F]{40}/', $showCreateUser, $match) === 1 ? $match[0] : null;
    }

    // --- Aufträge ---------------------------------------------------------

    /**
     * Einen Umzug einreihen. Im Auftrag steht nur die Domain, die Teile und der
     * Besitzer; was übernommen wird, liest der Arbeiter aus dem Bestand.
     *
     * @param list<string> $parts
     */
    public function createJob(string $domain, array $parts, int $ownerId): string
    {
        $parts = array_values(array_intersect(self::PARTS, $parts));
        if (!Hosting::isValidHostname($domain) || $parts === []) {
            throw new RuntimeException(t('plesk.invalid_selection'));
        }

        return $this->writeJob(['domain' => $domain, 'parts' => $parts, 'owner_id' => max(-1, $ownerId)]);
    }

    /** @return list<array<string, mixed>> */
    public function jobs(int $limit = 30): array
    {
        return is_dir($this->jobsDir()) ? $this->jobList(static fn (array $job): bool => true, $limit) : [];
    }

    public function hasUnfinishedJob(string $domain): bool
    {
        return is_dir($this->jobsDir()) && $this->jobUnfinished(static fn (array $job): bool => ($job['domain'] ?? '') === $domain);
    }

    public function startWorker(): void
    {
        $command = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/plesk-import.php');
        $handle = popen($command . ' > /dev/null 2>&1 &', 'r');
        if ($handle !== false) {
            pclose($handle);
        }
    }

    /** @return list<array<string, mixed>> offene Aufträge, älteste zuerst */
    public function pendingJobs(): array
    {
        $directory = $this->jobsDir();
        $files = is_dir($directory) ? (glob($directory . '/*.json') ?: []) : [];
        sort($files, SORT_STRING);
        $jobs = [];
        foreach ($files as $file) {
            $id = basename($file, '.json');
            $data = json_decode((string) file_get_contents($file), true);
            if ($this->jobStatus($directory, $id) === self::JOB_PENDING && is_array($data)
                && Hosting::isValidHostname((string) ($data['domain'] ?? ''))) {
                $jobs[] = ['id' => $id, 'domain' => (string) $data['domain'],
                    'parts' => array_values(array_intersect(self::PARTS, (array) ($data['parts'] ?? []))),
                    'owner_id' => (int) ($data['owner_id'] ?? 0)];
            }
        }

        return $jobs;
    }

    public function claim(string $id): bool
    {
        if (preg_match('#^[0-9]{8}-[0-9]{6}-[0-9a-f]{6}$#D', $id) !== 1) {
            return false;
        }
        $handle = @fopen($this->jobsDir() . '/' . $id . '.' . self::JOB_RUNNING, 'x');
        if ($handle === false) {
            return false;
        }
        fclose($handle);

        return true;
    }

    public function appendLog(string $id, string $text): void
    {
        file_put_contents($this->jobsDir() . '/' . $id . '.log', $text, FILE_APPEND | LOCK_EX);
        @touch($this->jobsDir() . '/' . $id . '.' . self::JOB_RUNNING);
    }

    public function finish(string $id, bool $ok): void
    {
        touch($this->jobsDir() . '/' . $id . '.' . ($ok ? self::JOB_DONE : self::JOB_FAILED));
    }
}
