<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\UserRepository;

/**
 * Die Fragen der Web-Einrichtung (`sudo ./install.sh --web`) und ihre Übersetzung
 * in Schalter von install.sh. Ohne Seiteneffekte; Ablauf und Netz stehen in SetupServer.
 *
 * install.sh bleibt die einzige Stelle, die etwas einrichtet. Hier entsteht nur
 * der Aufruf: jeder Wert wird geprüft, Passwörter reisen über die Umgebung und
 * nie über die Befehlszeile, die jeder Benutzer des Servers sehen kann.
 */
final class WebSetup
{
    public const STEPS = ['check', 'account', 'server', 'services', 'games', 'review'];

    /** Zusagen, die der Betreiber abwählen kann, mit Vorgabe an. */
    public const SERVICES = ['dns', 'mail', 'webmail', 'calendar', 'analytics', 'hardening', 'auto_updates', 'usage_report', 'disk_quota'];

    /**
     * @param array<string, mixed> $facts siehe SetupServer::facts()
     * @return array<string, mixed>
     */
    public static function defaults(array $facts): array
    {
        $name = (string) ($facts['hostname'] ?? '');
        $voll = Hosting::isValidHostname($name) && str_contains($name, '.');
        // panel.example.de und example.de sollen beide spiele.example.de ergeben
        $teile = explode('.', $name);
        $basis = $voll ? implode('.', count($teile) > 2 ? array_slice($teile, 1) : $teile) : '';

        $vorgabe = [
            'admin_name' => 'Administrator', 'admin_username' => '', 'admin_email' => '', 'admin_password' => '',
            'server_name' => $voll ? $name : '', 'webserver' => (string) ($facts['webserver'] ?? 'nginx'),
            'panel_mode' => 'port', 'panel_port' => '8443', 'panel_host' => '', 'import' => true,
            'database' => 'local', 'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_user' => 'sernuvio', 'db_password' => '',
            'ignore' => '',
            'game_panel' => (bool) ($facts['apt'] ?? false), 'game_host' => $basis === '' ? '' : 'spiele.' . $basis, 'game_email' => '',
            'game_node' => (bool) ($facts['apt'] ?? false), 'node_host' => $basis === '' ? '' : 'wings.' . $basis,
            'dns_anyway' => false,
            // Stellt das Netz des Servers um und wird nicht überall gebraucht: nur auf Wunsch
            'docker' => false,
            'postgres' => false,
            'vms' => false,
            'steam' => false,
            'ftp' => false,
        ] + array_fill_keys(self::SERVICES, true);

        // Auf einem eingerichteten Server gilt, was dort schon ist: Sonst käme beim Reparieren
        // ungefragt dazu, was beim ersten Mal bewusst abgewählt wurde.
        return array_replace($vorgabe, $facts['current'] ?? []);
    }

    /**
     * Die Eingaben eines Schritts übernehmen und prüfen.
     *
     * @param array<string, mixed> $answers bisheriger Stand
     * @param array<string, mixed> $input Formular
     * @param array<string, mixed> $facts
     * @param callable(string): list<string> $resolve Name => IPv4-Adressen
     * @return array{0: array<string, mixed>, 1: array<string, string>} Stand und Fehler (Feld => Schlüssel)
     */
    public static function apply(string $step, array $answers, array $input, array $facts, callable $resolve): array
    {
        $text = static fn (string $feld): string => is_string($input[$feld] ?? null) ? trim($input[$feld]) : '';
        $an = static fn (string $feld): bool => ($input[$feld] ?? '') === '1';
        $fehler = [];

        if ($step === 'account') {
            $answers['admin_name'] = $text('admin_name');
            $answers['admin_username'] = strtolower($text('admin_username'));
            $answers['admin_email'] = $text('admin_email');
            // Auf einem eingerichteten Server gibt es schon ein Konto; leer heißt dann: keines anlegen
            if ($answers['admin_email'] === '' && !empty($facts['installed'])) {
                $answers['admin_password'] = '';

                return [$answers, []];
            }
            if ($answers['admin_name'] === '' || preg_match('/^[^\p{Cc}]{1,100}$/uD', $answers['admin_name']) !== 1) {
                $fehler['admin_name'] = 'setup.error_name';
            }
            if ($answers['admin_username'] !== '' && UserRepository::usernameProblem($answers['admin_username']) !== '') {
                $fehler['admin_username'] = 'account.username_invalid';
            }
            if (!self::email($answers['admin_email'])) {
                $fehler['admin_email'] = 'setup.error_email';
            }
            $neu = is_string($input['admin_password'] ?? null) ? $input['admin_password'] : '';
            // Leer lässt ein schon eingegebenes Passwort stehen: angezeigt wird es nie wieder
            if ($neu !== '' || $answers['admin_password'] === '') {
                if (preg_match_all('/./su', $neu) < 10 || strlen($neu) > 200 || preg_match('/\p{Cc}/u', $neu) !== 0) {
                    $fehler['admin_password'] = 'setup.error_password';
                } elseif (strcasecmp($neu, $answers['admin_email']) === 0) {
                    $fehler['admin_password'] = 'setup.error_password_email';
                } elseif ($neu !== ($input['admin_password_repeat'] ?? null)) {
                    $fehler['admin_password_repeat'] = 'setup.error_password_repeat';
                } else {
                    $answers['admin_password'] = $neu;
                }
            }
        }

        if ($step === 'server') {
            $answers['server_name'] = strtolower($text('server_name'));
            // Webserver und Adresse einer bestehenden Oberfläche fasst install.sh nicht mehr an
            $fest = !empty($facts['installed']);
            if (!$fest) {
                $answers['webserver'] = $text('webserver') === 'apache' ? 'apache' : 'nginx';
                $answers['panel_mode'] = $text('panel_mode') === 'host' ? 'host' : 'port';
            }
            $answers['import'] = $an('import');
            if ($answers['server_name'] !== '' && !self::hostname($answers['server_name'])) {
                $fehler['server_name'] = 'setup.error_hostname';
            }
            if ($fest) {
                return [$answers, $fehler];
            }
            if ($answers['panel_mode'] === 'host') {
                $answers['panel_host'] = strtolower($text('panel_host'));
                if (!self::hostname($answers['panel_host'])) {
                    $fehler['panel_host'] = 'setup.error_hostname';
                }
            } else {
                $answers['panel_port'] = $text('panel_port');
                $port = preg_match('/^[0-9]{1,5}$/D', $answers['panel_port']) === 1 ? (int) $answers['panel_port'] : 0;
                if ($port < 1024 || $port > 65535) {
                    $fehler['panel_port'] = 'setup.error_port';
                } elseif ($port === (int) ($facts['setup_port'] ?? 0)
                    || (in_array($port, $facts['ports'] ?? [], true) && empty($facts['begun']))) {
                    $fehler['panel_port'] = 'setup.error_port_used';
                }
            }
        }

        if ($step === 'services') {
            foreach (self::SERVICES as $dienst) {
                // Auf einem eingerichteten Server steht dieser Schalter in der Oberfläche; install.sh kennt seinen Stand nicht
                if ($dienst !== 'usage_report' || empty($facts['installed'])) {
                    $answers[$dienst] = $an($dienst);
                }
            }
            $answers['docker'] = $an('docker');
            $answers['postgres'] = $an('postgres');
            $answers['vms'] = $an('vms');
            $answers['steam'] = $an('steam');
            $answers['ftp'] = $an('ftp');
            // Webmail ohne Mail und Updates ohne Schutz kennt install.sh nicht
            $answers['webmail'] = $answers['webmail'] && $answers['mail'];
            $answers['calendar'] = $answers['calendar'] && $answers['mail'];
            $answers['auto_updates'] = $answers['auto_updates'] && $answers['hardening'];
            $answers['ignore'] = implode(' ', preg_split('/[\s,;]+/', $text('ignore'), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            foreach ($answers['ignore'] === '' ? [] : explode(' ', $answers['ignore']) as $netz) {
                [$ip, $maske] = array_pad(explode('/', $netz, 2), 2, null);
                $breite = str_contains($ip, ':') ? 128 : 32;
                if (filter_var($ip, FILTER_VALIDATE_IP) === false
                    || ($maske !== null && (preg_match('/^[0-9]{1,3}$/D', $maske) !== 1 || (int) $maske > $breite))) {
                    $fehler['ignore'] = 'setup.error_ignore';
                }
            }
            $answers['database'] = in_array($text('database'), ['local', 'external', 'none'], true) ? $text('database') : 'local';
            if ($answers['database'] === 'external') {
                $answers['db_host'] = $text('db_host');
                $answers['db_port'] = $text('db_port');
                $answers['db_user'] = $text('db_user');
                if (is_string($input['db_password'] ?? null) && $input['db_password'] !== '') {
                    $answers['db_password'] = $input['db_password'];
                }
                if (preg_match('/^[a-zA-Z0-9.:-]{1,253}$/D', $answers['db_host']) !== 1) {
                    $fehler['db_host'] = 'setup.error_hostname';
                }
                if (preg_match('/^[0-9]{1,5}$/D', $answers['db_port']) !== 1 || (int) $answers['db_port'] < 1 || (int) $answers['db_port'] > 65535) {
                    $fehler['db_port'] = 'setup.error_db_port';
                }
                if (preg_match('/^[a-zA-Z0-9_.-]{1,32}$/D', $answers['db_user']) !== 1 || $answers['db_user'] === 'root') {
                    $fehler['db_user'] = 'setup.error_db_user';
                }
                if ($answers['db_password'] === '' || preg_match('/[\x00-\x1f\x7f]/', $answers['db_password']) !== 0) {
                    $fehler['db_password'] = 'setup.error_db_password';
                }
            }
        }

        if ($step === 'games') {
            if ($an('skip')) {
                $answers['game_panel'] = $answers['game_node'] = false;

                return [$answers, []];
            }
            $answers['game_panel'] = $an('game_panel') && !empty($facts['apt']);
            $answers['game_node'] = $an('game_node') && $answers['game_panel'];
            $answers['dns_anyway'] = $an('dns_anyway');
            $answers['game_host'] = strtolower($text('game_host')) ?: $answers['game_host'];
            $answers['node_host'] = strtolower($text('node_host')) ?: $answers['node_host'];
            $answers['game_email'] = $text('game_email') ?: ($answers['game_email'] ?: $answers['admin_email']);
            $namen = array_filter(['game_host' => $answers['game_panel'], 'node_host' => $answers['game_node']]);
            foreach (array_keys($namen) as $feld) {
                $name = (string) $answers[$feld];
                if (!self::hostname($name)) {
                    $fehler[$feld] = 'setup.error_hostname';
                } elseif ($answers['panel_mode'] === 'host' && $name === $answers['panel_host']
                    || ($feld === 'node_host' && $name === $answers['game_host'])) {
                    $fehler[$feld] = 'setup.error_hostname_used';
                } elseif (!$answers['dns_anyway'] && !self::pointsHere($resolve($name), $facts['public_ips'] ?? [])) {
                    $fehler[$feld] = 'setup.error_dns';
                }
            }
            if ($answers['game_panel'] && !self::email($answers['game_email'])) {
                $fehler['game_email'] = 'setup.error_email';
            }
        }

        return [$answers, $fehler];
    }

    /**
     * Port oder Name der Oberfläche aus dem vHost, den install.sh angelegt hat.
     *
     * @return array<string, string>
     */
    public static function panelAddress(string $vhost): array
    {
        $port = preg_match('/^\s*(?:listen|Listen)\s+(?:\S+:)?(\d+)/m', $vhost, $m) === 1 ? $m[1] : '';
        $name = preg_match('/^\s*(?:server_name|ServerName)\s+([^\s;]+)/m', $vhost, $m) === 1 ? strtolower($m[1]) : '';
        if (self::hostname($name) && in_array($port, ['', '80', '443'], true)) {
            return ['panel_mode' => 'host', 'panel_host' => $name];
        }

        return $port === '' ? [] : ['panel_mode' => 'port', 'panel_port' => $port];
    }

    /** Fehlt der Zugang ungewollt, soll „Reparieren“ ihn nachholen; nur wer ihn abgewählt hat, bleibt ohne. */
    public static function databaseChoice(string $marker, bool $configured): string
    {
        return !$configured && preg_match('/^Datenbank: ohne$/m', $marker) === 1 ? 'none' : 'local';
    }

    /**
     * „Prüfen“ im Schritt Spieleserver: Klappen Zertifikate und Wings mit diesen Angaben?
     *
     * @param array<string, mixed> $a Antworten, in der Form schon geprüft
     * @param array<string, mixed> $facts
     * @param callable(string, bool): list<string> $resolve Name, IPv6? => Adressen
     * @param callable(string): bool $reach Ist der Rechner über Port 443 erreichbar?
     * @return list<array{state: string, key: string, values: array<string, string>}> state: ok, warn, fail
     */
    public static function gameChecks(array $a, array $facts, callable $resolve, callable $reach): array
    {
        if (!$a['game_panel']) {
            return [];
        }
        $aus = [];
        $punkt = static function (string $state, string $key, array $values = []) use (&$aus): void {
            $aus[] = ['state' => $state, 'key' => 'setup.' . $key, 'values' => $values];
        };
        $eigene = $facts['public_ips'] ?? [];
        $binaer = static fn (array $ips): array => array_map(static fn (string $ip): string => (string) @inet_pton($ip), $ips);
        foreach ($a['game_node'] ? ['game_host', 'node_host'] : ['game_host'] as $feld) {
            $name = (string) $a[$feld];
            if (!self::hostname($name)) {
                continue;
            }
            $ziele = $resolve($name, false);
            $fremd = $eigene === [] ? $ziele : array_values(array_diff($ziele, $eigene));
            $werte = ['name' => $name, 'found' => implode(', ', $fremd), 'ip' => $eigene[0] ?? ''];
            $privat = array_filter($ziele, static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false);
            match (true) {
                $ziele === [] => $punkt('fail', 'games_no_dns', $werte),
                $privat !== [] => $punkt('fail', 'games_private_dns', ['found' => implode(', ', $privat)] + $werte),
                $eigene === [] => $punkt('warn', 'games_nat_dns', $werte),
                $fremd !== [] => $punkt('fail', 'games_wrong_dns', $werte),
                default => $punkt('ok', 'games_dns_ok', $werte),
            };
            // Let's Encrypt fragt zuerst über IPv6; ein vergessener AAAA-Eintrag lässt das Zertifikat scheitern
            $sechs = $resolve($name, true);
            if (array_diff($binaer($sechs), $binaer($facts['public_ips6'] ?? [])) !== []) {
                $punkt('fail', 'games_ipv6', ['found' => implode(', ', $sechs)] + $werte);
            }
        }

        $ports = $facts['ports'] ?? [];
        $belegt = empty($facts['webserver_found']) ? array_intersect([80, 443], $ports) : [];
        if ($a['game_node'] && empty($facts['wings'])) {
            $belegt = array_merge($belegt, array_intersect([8080, 2022, ...range(25565, 25665)], $ports));
        }
        $belegt === [] ? $punkt('ok', 'games_ports_ok') : $punkt('fail', 'games_ports_used', ['ports' => implode(', ', $belegt)]);

        if ($a['game_node']) {
            if (!in_array($facts['arch'] ?? 'x86_64', ['x86_64', 'aarch64'], true)) {
                $punkt('fail', 'games_arch', ['arch' => (string) $facts['arch']]);
            }
            if (($facts['container'] ?? '') !== '') {
                $punkt('warn', 'games_container', ['type' => (string) $facts['container']]);
            }
        }
        $gb = 1024 ** 3;
        $knapp = false;
        foreach (['memory' => 3.5, 'disk' => 15] as $was => $grenze) {
            if (($facts[$was] ?? null) !== null && $facts[$was] < $grenze * $gb) {
                $knapp = true;
                $punkt('warn', 'games_' . $was, ['size' => bytes_text((int) $facts[$was])]);
            }
        }
        if (!$knapp) {
            $punkt('ok', 'games_size_ok');
        }

        $weg = array_values(array_filter(['github.com', 'acme-v02.api.letsencrypt.org'], static fn (string $host): bool => !$reach($host)));
        $weg === [] ? $punkt('ok', 'games_reach_ok') : $punkt('fail', 'games_reach', ['hosts' => implode(', ', $weg)]);

        return $aus;
    }

    /** Hinter NAT kennt der Server seine öffentliche Adresse nicht; dann genügt, dass der Name auflöst. */
    public static function pointsHere(array $resolved, array $own): bool
    {
        return $resolved !== [] && ($own === [] || array_intersect($resolved, $own) !== []);
    }

    /** @param array<string, mixed> $a @return list<string> Schalter für install.sh */
    public static function flags(array $a): array
    {
        $aus = ['--yes', '--webserver=' . $a['webserver']];
        if ($a['admin_email'] === '') {
            $aus[] = '--no-admin';
        } else {
            array_push($aus, '--admin-email=' . $a['admin_email'], '--admin-name=' . $a['admin_name']);
            if (($a['admin_username'] ?? '') !== '') {
                $aus[] = '--admin-username=' . $a['admin_username'];
            }
        }
        if ($a['server_name'] !== '') {
            $aus[] = '--server-name=' . $a['server_name'];
        }
        $aus[] = match ($a['panel_mode']) {
            'host' => '--panel-host=' . $a['panel_host'],
            // Oberfläche hinter einem selbst geschriebenen vHost: keinen zweiten daneben anlegen
            'keep' => '--no-panel',
            default => '--panel-port=' . $a['panel_port'],
        };
        if (!$a['import']) {
            $aus[] = '--no-import-websites';
        }
        if ($a['database'] === 'none') {
            $aus[] = '--no-mysql-setup';
        } elseif ($a['database'] === 'local') {
            $aus[] = '--mysql-local';
        }
        foreach (['dns' => '--without-dns', 'mail' => '--without-mail', 'webmail' => '--without-webmail', 'calendar' => '--without-calendar',
            'analytics' => '--without-analytics', 'hardening' => '--without-hardening', 'auto_updates' => '--without-auto-updates',
            'usage_report' => '--without-usage-report', 'disk_quota' => '--without-disk-quota'] as $feld => $schalter) {
            if (!($a[$feld] ?? true)) {
                $aus[] = $schalter;
            }
        }
        if ($a['postgres'] ?? false) {
            $aus[] = '--with-postgres';
        }
        if ($a['docker'] ?? false) {
            $aus[] = '--with-docker';
        }
        if ($a['vms'] ?? false) {
            $aus[] = '--with-vms';
        }
        if ($a['steam'] ?? false) {
            $aus[] = '--with-steam';
        }
        if ($a['ftp'] ?? false) {
            $aus[] = '--with-ftp';
        }
        if ($a['hardening'] && $a['ignore'] !== '') {
            $aus[] = '--hardening-ignore=' . $a['ignore'];
        }
        if ($a['game_panel']) {
            array_push($aus, '--with-game-panel', '--game-panel-host=' . $a['game_host'], '--game-panel-email=' . $a['game_email'], '--game-connect');
            if ($a['game_node']) {
                array_push($aus, '--with-game-node', '--game-node-host=' . $a['node_host'], '--game-node-email=' . $a['game_email']);
            }
        }

        return $aus;
    }

    /** @param array<string, mixed> $a @return array<string, string> Geheimnisse für install.sh */
    public static function secrets(array $a): array
    {
        $aus = [];
        if ($a['admin_email'] !== '') {
            $aus['SERNUVIO_SETUP_ADMIN_PASSWORD'] = $a['admin_password'];
        }
        if ($a['database'] === 'external') {
            $aus += ['SERNUVIO_SETUP_MYSQL_HOST' => $a['db_host'], 'SERNUVIO_SETUP_MYSQL_PORT' => $a['db_port'],
                'SERNUVIO_SETUP_MYSQL_USER' => $a['db_user'], 'SERNUVIO_SETUP_MYSQL_PASSWORD' => $a['db_password']];
        }

        return $aus;
    }

    /**
     * Die Ausgabe von install.sh in Schritte zerlegen.
     *
     * @return array{steps: list<array{title: string, errors: int}>, errors: list<string>, notes: list<string>}
     */
    public static function progress(string $log): array
    {
        $schritte = $fehler = $hinweise = [];
        foreach (explode("\n", str_replace("\r", '', $log)) as $zeile) {
            if (str_starts_with($zeile, '==> ')) {
                $schritte[] = ['title' => trim(substr($zeile, 4)), 'errors' => 0];
            } elseif (preg_match('/^ {4}(✗|•) (.+)$/u', $zeile, $m) === 1) {
                if ($m[1] === '✗') {
                    $fehler[] = $m[2];
                    if ($schritte !== []) {
                        $schritte[array_key_last($schritte)]['errors']++;
                    }
                } else {
                    $hinweise[] = $m[2];
                }
            }
        }

        return ['steps' => $schritte, 'errors' => $fehler, 'notes' => $hinweise];
    }

    private static function email(string $wert): bool
    {
        // Enger als FILTER_VALIDATE_EMAIL: install.sh und certbot nehmen nur diese Form
        return strlen($wert) <= 190 && preg_match('/^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/D', $wert) === 1
            && filter_var($wert, FILTER_VALIDATE_EMAIL) !== false;
    }

    private static function hostname(string $wert): bool
    {
        return strlen($wert) <= 253
            && preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/D', $wert) === 1
            && filter_var($wert, FILTER_VALIDATE_IP) === false;
    }
}
