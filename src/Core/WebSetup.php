<?php
declare(strict_types=1);

namespace Sernuvio\Core;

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
    public const SERVICES = ['dns', 'mail', 'webmail', 'analytics', 'hardening', 'auto_updates', 'usage_report'];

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
            'admin_name' => 'Administrator', 'admin_email' => '', 'admin_password' => '',
            'server_name' => $voll ? $name : '', 'webserver' => (string) ($facts['webserver'] ?? 'nginx'),
            'panel_mode' => 'port', 'panel_port' => '8443', 'panel_host' => '', 'import' => true,
            'database' => 'local', 'db_host' => '127.0.0.1', 'db_port' => '3306', 'db_user' => 'sernuvio', 'db_password' => '',
            'ignore' => '',
            'game_panel' => (bool) ($facts['apt'] ?? false), 'game_host' => $basis === '' ? '' : 'spiele.' . $basis, 'game_email' => '',
            'game_node' => (bool) ($facts['apt'] ?? false), 'node_host' => $basis === '' ? '' : 'wings.' . $basis,
            'dns_anyway' => false,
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
            $answers['admin_email'] = $text('admin_email');
            // Auf einem eingerichteten Server gibt es schon ein Konto; leer heißt dann: keines anlegen
            if ($answers['admin_email'] === '' && !empty($facts['installed'])) {
                $answers['admin_password'] = '';

                return [$answers, []];
            }
            if ($answers['admin_name'] === '' || preg_match('/^[^\p{Cc}]{1,100}$/uD', $answers['admin_name']) !== 1) {
                $fehler['admin_name'] = 'setup.error_name';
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
            // Webmail ohne Mail und Updates ohne Schutz kennt install.sh nicht
            $answers['webmail'] = $answers['webmail'] && $answers['mail'];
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
        foreach (['dns' => '--without-dns', 'mail' => '--without-mail', 'webmail' => '--without-webmail',
            'analytics' => '--without-analytics', 'hardening' => '--without-hardening', 'auto_updates' => '--without-auto-updates',
            'usage_report' => '--without-usage-report'] as $feld => $schalter) {
            if (!($a[$feld] ?? true)) {
                $aus[] = $schalter;
            }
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
