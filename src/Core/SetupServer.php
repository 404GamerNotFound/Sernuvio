<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Kleiner HTTPS-Server für die Ersteinrichtung im Browser.
 *
 * Läuft als root, bevor es einen Webserver gibt, gestartet von
 * `install.sh --web`, und beendet sich nach der Einrichtung wieder. Deshalb eng:
 *  - nur TLS (einmaliges, selbst ausgestelltes Zertifikat);
 *  - ohne den Code aus dem Terminal kommt nur die Code-Abfrage;
 *  - ausgeliefert werden nur Dateien aus public/assets;
 *  - ausgeführt wird nur install.sh mit den Schaltern aus WebSetup.
 *
 * Jede Anfrage bekommt einen eigenen Prozess (wo es pcntl gibt), damit eine
 * hängende Verbindung die anderen nicht aufhält. Der Stand liegt deshalb in
 * Dateien im Arbeitsordner: /run, 0700, nach dem Ende gelöscht.
 */
final class SetupServer
{
    private const COOKIE = 'sernuvio_setup';
    private const MAX_HEAD = 16384;
    private const MAX_BODY = 65536;
    private const MAX_CHILDREN = 24;
    private const TYPES = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8'];

    /** @param array<string, mixed> $facts */
    public function __construct(
        private readonly string $root,
        private readonly string $dir,
        private readonly string $code,
        private readonly array $facts,
        private readonly int $minutes = 60,
    ) {
    }

    /**
     * Wartet auf Anfragen, bis im Browser beendet wird oder die Zeit abläuft: so viele
     * Minuten nach dem Start, dem letzten Klick eines Angemeldeten oder dem Ende der Installation.
     */
    public function run(int $port): void
    {
        $context = stream_context_create(['ssl' => [
            'local_cert' => $this->dir . '/cert.pem', 'local_pk' => $this->dir . '/key.pem',
            'disable_compression' => true, 'honor_cipher_order' => true,
        ], 'socket' => ['ipv6_v6only' => false]]);
        $server = @stream_socket_server('tcp://[::]:' . $port, $nr, $grund, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context)
            ?: @stream_socket_server('tcp://0.0.0.0:' . $port, $nr, $grund, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
        if ($server === false) {
            throw new RuntimeException('Port ' . $port . ': ' . $grund);
        }
        $fork = function_exists('pcntl_fork');
        $kinder = 0;
        touch($this->dir . '/activity');
        if ($this->installed()) {
            $this->startCheck('de');
        }

        while (!is_file($this->dir . '/stop')) {
            while ($fork && $kinder > 0 && pcntl_waitpid(-1, $status, WNOHANG) > 0) {
                $kinder--;
            }
            clearstatcache();
            if (!$this->installing()
                && max((int) @filemtime($this->dir . '/activity'), (int) @filemtime($this->dir . '/exit')) < time() - $this->minutes * 60) {
                return;
            }
            $lesen = [$server];
            $leer = null;
            if (@stream_select($lesen, $leer, $leer, 1) < 1 || $kinder >= self::MAX_CHILDREN) {
                if ($kinder >= self::MAX_CHILDREN) {
                    usleep(100000);
                }
                continue;
            }
            $verbindung = @stream_socket_accept($server, 0);
            if ($verbindung === false) {
                continue;
            }
            $pid = $fork ? pcntl_fork() : -1;
            if ($pid > 0) {
                $kinder++;
                fclose($verbindung);
                continue;
            }
            if ($pid === 0) {
                fclose($server);
            }
            $this->serve($verbindung);
            if ($pid === 0) {
                exit(0);
            }
        }
    }

    /** @param resource $c */
    private function serve($c): void
    {
        stream_set_timeout($c, 10);
        // Wer http:// tippt, bekommt sonst nur „Verbindung zurückgesetzt“
        $lesen = [$c];
        $leer = null;
        $erstes = @stream_select($lesen, $leer, $leer, 10) === 1 ? @stream_socket_recvfrom($c, 1, STREAM_PEEK) : '';
        if ($erstes !== "\x16") {
            if (is_string($erstes) && $erstes !== '' && ctype_upper($erstes)) {
                $kopf = (string) fread($c, 4096);
                if (preg_match('/^Host: *([a-zA-Z0-9.:\[\]-]+)\r?$/mi', $kopf, $m) === 1) {
                    fwrite($c, "HTTP/1.1 302 Found\r\nLocation: https://$m[1]/\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                }
            }
            fclose($c);

            return;
        }
        if (@stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER) !== true) {
            fclose($c);

            return;
        }
        $anfrage = $this->read($c);
        if ($anfrage !== null) {
            $antwort = $this->respond($anfrage);
            $kopf = 'HTTP/1.1 ' . $antwort['status'] . " \r\n";
            foreach ($antwort['headers'] + ['Content-Length' => (string) strlen($antwort['body']), 'Connection' => 'close'] as $name => $wert) {
                $kopf .= $name . ': ' . str_replace(["\r", "\n"], '', $wert) . "\r\n";
            }
            $rest = $kopf . "\r\n" . $antwort['body'];
            while ($rest !== '' && ($n = @fwrite($c, $rest)) !== false && $n > 0) {
                $rest = substr($rest, $n);
            }
        }
        fclose($c);
    }

    /** @param resource $c @return array{method: string, path: string, query: array, post: array, cookies: array, headers: array}|null */
    private function read($c): ?array
    {
        $roh = '';
        $ende = time() + 20;
        while (!str_contains($roh, "\r\n\r\n")) {
            $stueck = @fread($c, 8192);
            if ($stueck === false || $stueck === '' || strlen($roh) > self::MAX_HEAD || time() > $ende) {
                return null;
            }
            $roh .= $stueck;
        }
        [$kopf, $rumpf] = explode("\r\n\r\n", $roh, 2);
        $zeilen = explode("\r\n", $kopf);
        if (preg_match('~^(GET|POST) (/[^ ]*) HTTP/1\.[01]$~D', $zeilen[0], $m) !== 1) {
            return null;
        }
        $headers = [];
        foreach (array_slice($zeilen, 1) as $zeile) {
            [$name, $wert] = array_pad(explode(':', $zeile, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($wert);
        }
        $laenge = (int) ($headers['content-length'] ?? 0);
        if ($laenge < 0 || $laenge > self::MAX_BODY) {
            return null;
        }
        while (strlen($rumpf) < $laenge) {
            $stueck = @fread($c, 8192);
            if ($stueck === false || $stueck === '' || time() > $ende) {
                return null;
            }
            $rumpf .= $stueck;
        }
        $cookies = [];
        foreach (explode(';', $headers['cookie'] ?? '') as $paar) {
            [$name, $wert] = array_pad(explode('=', trim($paar), 2), 2, '');
            $cookies[$name] = $wert;
        }
        parse_str((string) parse_url($m[2], PHP_URL_QUERY), $query);
        parse_str(substr($rumpf, 0, $laenge), $post);

        return ['method' => $m[1], 'path' => (string) parse_url($m[2], PHP_URL_PATH), 'query' => $query, 'post' => $post,
            'cookies' => $cookies, 'headers' => $headers];
    }

    /**
     * Eine Anfrage beantworten. Ohne Netz, damit es sich prüfen lässt.
     *
     * @param array{method: string, path: string, query: array, post: array, cookies: array, headers: array} $r
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function respond(array $r): array
    {
        $pfad = $r['path'];
        if ($r['method'] === 'GET' && preg_match('~^/assets/((?:vendor/)?[a-z0-9.-]+\.(css|js))$~D', $pfad, $m) === 1) {
            $datei = $this->root . '/public/assets/' . $m[1];

            return is_file($datei) && !str_contains($m[1], '..')
                ? $this->answer(200, (string) file_get_contents($datei), ['Content-Type' => self::TYPES[$m[2]], 'Cache-Control' => 'max-age=3600'])
                : $this->answer(404, '');
        }

        $stand = $this->state();
        Translator::use($this->locale($stand, $r));
        $drin = $stand['session'] !== '' && is_string($r['cookies'][self::COOKIE] ?? null)
            && hash_equals($stand['session'], hash('sha256', $r['cookies'][self::COOKIE]));

        if ($r['method'] === 'GET' && preg_match('~^/language/([a-z]{2})$~D', $pfad, $m) === 1) {
            if (!isset(Translator::SUPPORTED[$m[1]])) {
                return $this->answer(404, '');
            }

            return $this->redirect('/', 'sernuvio_lang=' . $m[1] . '; Path=/; Secure; HttpOnly; SameSite=Strict');
        }

        if (!$drin) {
            if ($r['method'] === 'POST' && $pfad === '/code') {
                $eingabe = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', is_string($r['post']['code'] ?? null) ? $r['post']['code'] : ''));
                if (hash_equals(str_replace('-', '', $this->code), $eingabe)) {
                    $sitzung = bin2hex(random_bytes(32));
                    $this->update(static fn (array $s): array => ['session' => hash('sha256', $sitzung), 'csrf' => bin2hex(random_bytes(16))] + $s);
                    @touch($this->dir . '/activity');

                    return $this->redirect('/', self::COOKIE . '=' . $sitzung . '; Path=/; Secure; HttpOnly; SameSite=Strict');
                }
                sleep(1);

                return $this->page('code', ['error' => true], 403);
            }

            return $pfad === '/status' ? $this->json(['login' => true], 403) : $this->page('code', ['error' => false]);
        }

        @touch($this->dir . '/activity');
        if ($r['method'] === 'POST' && !hash_equals($stand['csrf'], is_string($r['post']['_token'] ?? null) ? $r['post']['_token'] : '')) {
            return $this->redirect('/');
        }

        return match ($r['method'] . ' ' . $pfad) {
            'GET /' => $this->home($stand, $r['query']),
            'GET /status' => $this->json($this->report((int) ($r['query']['from'] ?? 0))),
            'POST /step' => $this->step($stand, $r['post']),
            'POST /install' => $this->start($stand),
            'POST /repair' => $this->repair($stand),
            'POST /again' => $this->again(),
            'POST /check' => $this->recheck(),
            'POST /finish' => $this->finish(),
            default => $this->answer(404, ''),
        };
    }

    /** @param array<string, mixed> $stand @param array<string, mixed> $query */
    private function home(array $stand, array $query): array
    {
        if ($stand['started']) {
            return $this->result($stand);
        }
        $schritt = is_string($query['step'] ?? null) && in_array($query['step'], WebSetup::STEPS, true) ? $query['step']
            // Auf einem eingerichteten Server zuerst die Prüfung; weiter geht es nur auf Wunsch
            : ($this->installed() ? 'check' : $stand['reached']);
        // Nicht vorgreifen: ungeprüfte Schritte zuerst
        $erreicht = (int) array_search($stand['reached'], WebSetup::STEPS, true);
        if (array_search($schritt, WebSetup::STEPS, true) > $erreicht) {
            $schritt = WebSetup::STEPS[$erreicht];
        }

        if ($schritt === 'check' && $this->installed()) {
            return $this->page('health', ['step' => 'health', 'checks' => $this->checks(), 'panelUrl' => $this->panelUrl($stand['answers']),
                'csrf' => $stand['csrf']]);
        }

        return $this->form($schritt, $stand, $stand['answers'], []);
    }

    /** @param array<string, mixed> $stand @param array<string, mixed> $post */
    private function step(array $stand, array $post): array
    {
        $schritt = is_string($post['step'] ?? null) ? $post['step'] : '';
        $nr = array_search($schritt, WebSetup::STEPS, true);
        if ($stand['started'] || $nr === false || $schritt === 'review') {
            return $this->redirect('/');
        }
        $fakten = ['installed' => $this->installed()] + $this->facts;
        // „Prüfen“ zeigt den Schritt noch einmal, mit Ergebnis. Um DNS kümmert sich dann nur die Prüfung.
        $pruefen = $schritt === 'games' && ($post['check'] ?? '') === '1';
        [$antworten, $fehler] = WebSetup::apply($schritt, $stand['answers'], $pruefen ? ['dns_anyway' => '1'] + $post : $post, $fakten, self::resolve(...));
        if ($pruefen) {
            $antworten['dns_anyway'] = ($post['dns_anyway'] ?? '') === '1';

            return $this->form($schritt, $stand, $antworten, $fehler, 200,
                WebSetup::gameChecks($antworten, ['ports' => self::listening()] + $fakten, self::resolve(...), self::reaches(...)));
        }
        if ($fehler !== []) {
            return $this->form($schritt, $stand, $antworten, $fehler, 422);
        }
        // Auf einem eingerichteten Server sind alle Antworten bekannt: gleich zur Übersicht, geändert wird nur, was man dort anklickt
        $weiter = $schritt === 'check' && $fakten['installed'] ? 'review' : WebSetup::STEPS[$nr + 1];
        $this->update(static function (array $s) use ($antworten, $weiter): array {
            $alt = array_search($s['reached'], WebSetup::STEPS, true);
            $s['answers'] = $antworten;
            $s['reached'] = WebSetup::STEPS[max($alt, array_search($weiter, WebSetup::STEPS, true))];

            return $s;
        });

        // Wer aus der Übersicht heraus einen Schritt ändert, kommt dorthin zurück
        return $this->redirect('/?step=' . ($stand['reached'] === 'review' ? 'review' : $weiter));
    }

    /** @param array<string, mixed> $antworten @param array<string, string> $fehler @param list<array<string, mixed>>|null $pruefung */
    private function form(string $schritt, array $stand, array $antworten, array $fehler, int $status = 200, ?array $pruefung = null): array
    {
        return $this->page($schritt, ['step' => $schritt, 'reached' => $stand['reached'], 'a' => $antworten, 'errors' => $fehler, 'checks' => $pruefung,
            'facts' => ['installed' => $this->installed()] + $this->facts, 'csrf' => $stand['csrf']], $status);
    }

    /** Noch einmal einrichten, was schon da ist, ohne eine Frage. @param array<string, mixed> $stand */
    private function repair(array $stand): array
    {
        if (!$this->installed() || $stand['started']) {
            return $this->redirect('/');
        }
        $this->update(static fn (array $s): array => ['reached' => 'review'] + $s);

        return $this->start(['reached' => 'review'] + $stand);
    }

    /** @param array<string, mixed> $stand */
    private function start(array $stand): array
    {
        if ($stand['reached'] !== 'review') {
            return $this->redirect('/');
        }
        $starten = false;
        $this->update(static function (array $s) use (&$starten): array {
            // Zwei Klicks sollen nicht zwei Läufe starten
            $starten = !$s['started'];
            $s['started'] = true;

            return $s;
        });
        if ($starten) {
            @unlink($this->dir . '/exit');
            $this->launch(WebSetup::flags($stand['answers']), WebSetup::secrets($stand['answers']));
        }

        return $this->redirect('/');
    }

    /**
     * install.sh in eigener Sitzung starten: Ein geschlossenes Terminal oder ein
     * beendeter Webserver-Prozess soll die Einrichtung nicht mitreißen.
     *
     * @param list<string> $schalter
     * @param array<string, string> $geheim
     */
    private function launch(array $schalter, array $geheim): void
    {
        // Im Hintergrund der äußeren Shell: PHP wartet beim Aufräumen auf den Prozess, den es kennt
        $befehl = ['/bin/bash', '-c', <<<'BASH'
            umask 022
            s=''; command -v setsid >/dev/null 2>&1 && s=setsid
            $s /bin/bash -c '/bin/bash "$0" "$@"; echo $? > "$SERNUVIO_SETUP_DIR/exit.tmp"; mv "$SERNUVIO_SETUP_DIR/exit.tmp" "$SERNUVIO_SETUP_DIR/exit"' "$0" "$@" &
            BASH, $this->root . '/install.sh', '--lang=' . (Translator::locale() === 'de' ? 'de' : 'en'), ...$schalter];
        $umgebung = $geheim + ['SERNUVIO_SETUP_DIR' => $this->dir, 'SERNUVIO_SETUP_PORT' => (string) ($this->facts['setup_port'] ?? 0),
            'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin', 'HOME' => '/root', 'LANG' => 'C.UTF-8',
            'DEBIAN_FRONTEND' => 'noninteractive'];
        $log = $this->dir . '/install.log';
        // Beide anhängend: mit 'w' schriebe die Ausgabe an ihrer eigenen Stelle weiter und
        // überdeckte die Fehlermeldungen.
        file_put_contents($log, '');
        $prozess = proc_open($befehl, [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $rohre, '/', $umgebung);
        if ($prozess !== false) {
            proc_close($prozess);
        } else {
            file_put_contents($log, '    ✗ ' . t('setup.start_failed') . "\n");
            file_put_contents($this->dir . '/exit', '1');
        }
    }

    private function installing(): bool
    {
        return is_file($this->dir . '/install.log') && !is_file($this->dir . '/exit');
    }

    /** @return array<string, mixed> Stand der Einrichtung; das Protokoll ab $from */
    private function report(int $from): array
    {
        $log = (string) @file_get_contents($this->dir . '/install.log');
        $code = @file_get_contents($this->dir . '/exit');
        $from = $from < 0 || $from > strlen($log) ? 0 : $from;
        $neu = substr($log, $from);
        // Nicht mitten in einem Umlaut abschneiden
        $ganz = $code === false ? (int) strrpos("\n" . $neu, "\n") : strlen($neu);

        return ['done' => $code !== false, 'code' => $code === false ? null : (int) $code, 'next' => $from + $ganz,
            'log' => substr($neu, 0, $ganz)] + WebSetup::progress($log);
    }

    /** @param array<string, mixed> $stand */
    private function result(array $stand): array
    {
        $a = $stand['answers'];
        $bericht = $this->report(0);
        $zertifikat = (string) @file_get_contents('/etc/sernuvio/panel/cert.pem');

        return $this->page($bericht['done'] ? 'done' : 'progress', ['installed' => $this->installed(), 'report' => $bericht, 'a' => $a, 'facts' => $this->facts, 'csrf' => $stand['csrf'],
            'panelUrl' => $this->panelUrl($a),
            'fingerprint' => $zertifikat === '' ? '' : strtoupper(implode(':', str_split((string) @openssl_x509_fingerprint($zertifikat, 'sha256'), 2)))]);
    }

    /** @param array<string, mixed> $a */
    private function panelUrl(array $a): string
    {
        $adresse = (string) ($this->facts['address'] ?? 'localhost');

        return $a['panel_mode'] === 'host' ? 'https://' . $a['panel_host'] . '/'
            // Bei „keep“ steht im Stand der übliche Port
            : 'https://' . (str_contains($adresse, ':') ? '[' . $adresse . ']' : $adresse) . ':' . $a['panel_port'] . '/';
    }

    /** Nach einem Fehlschlag zurück zu den Angaben; install.sh ist wiederholbar. */
    private function again(): array
    {
        if (!$this->installing()) {
            $this->update(static fn (array $s): array => ['started' => false] + $s);
            @unlink($this->dir . '/install.log');
        }

        return $this->redirect('/?step=review');
    }

    private function installed(): bool
    {
        // Nicht aus den Fakten vom Start: nach einer geglückten Einrichtung gilt es auch
        return !empty($this->facts['installed']) || is_file('/etc/sernuvio/installed');
    }

    /** Die Systemprüfung im Hintergrund; sie dauert einige Sekunden. */
    private function startCheck(string $sprache): void
    {
        @unlink($this->dir . '/check.json');
        $prozess = proc_open(['/bin/sh', '-c', '"$0" "$1" --json "--lang=$2" > "$3/check.tmp" 2>/dev/null; mv "$3/check.tmp" "$3/check.json" &',
            App::phpCli(), $this->root . '/bin/doctor.php', $sprache, $this->dir],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $rohre, '/');
        if ($prozess !== false) {
            proc_close($prozess);
        }
    }

    /** @return list<array{id: string, label: string, state: string, detail: string, hint: string}>|null null: läuft noch; leer: gescheitert */
    private function checks(): ?array
    {
        $inhalt = @file_get_contents($this->dir . '/check.json');
        if ($inhalt === false) {
            return null;
        }
        $punkte = json_decode($inhalt, true);

        return is_array($punkte) ? array_values(array_filter($punkte, is_array(...))) : [];
    }

    private function recheck(): array
    {
        if (!$this->installing() && $this->installed()) {
            $this->update(static fn (array $s): array => ['started' => false] + $s);
            $this->startCheck(Translator::locale());
        }

        return $this->redirect('/?step=check');
    }

    private function finish(): array
    {
        if ($this->installing()) {
            return $this->redirect('/');
        }
        $stand = $this->state();
        $antwort = $this->page('closed', ['panelUrl' => $this->panelUrl($stand['answers']), 'ran' => $stand['started']]);
        touch($this->dir . '/stop');

        return $antwort;
    }

    // --- Antworten ---------------------------------------------------------

    /** @param array<string, mixed> $daten */
    private function page(string $vorlage, array $daten, int $status = 200): array
    {
        ob_start();
        View::render('setup/' . $vorlage, $daten + ['title' => t('setup.title'), 'step' => $vorlage, 'reached' => 'check'], 'setup/layout');

        return $this->answer($status, (string) ob_get_clean(), ['Content-Type' => 'text/html; charset=utf-8',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce-" . Security::nonce()
                . "'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'"]);
    }

    /** @param array<string, mixed> $daten */
    private function json(array $daten, int $status = 200): array
    {
        return $this->answer($status, json_encode($daten, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json']);
    }

    private function redirect(string $ziel, string $cookie = ''): array
    {
        return $this->answer(303, '', ['Location' => $ziel] + ($cookie === '' ? [] : ['Set-Cookie' => $cookie]));
    }

    /** @param array<string, string> $kopf */
    private function answer(int $status, string $rumpf, array $kopf = []): array
    {
        return ['status' => $status, 'body' => $rumpf, 'headers' => $kopf + ['Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer']];
    }

    // --- Stand -------------------------------------------------------------

    /** @param array<string, mixed> $stand @param array<string, mixed> $r */
    private function locale(array $stand, array $r): string
    {
        $browser = strtolower(substr(trim((string) ($r['headers']['accept-language'] ?? '')), 0, 2));
        foreach ([$r['cookies']['sernuvio_lang'] ?? '', $browser] as $kandidat) {
            if (is_string($kandidat) && isset(Translator::SUPPORTED[$kandidat])) {
                return $kandidat;
            }
        }

        return 'de';
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $daten = json_decode((string) @file_get_contents($this->dir . '/state.json'), true);

        return (is_array($daten) ? $daten : []) + ['session' => '', 'csrf' => '', 'reached' => 'check', 'started' => false,
            'answers' => WebSetup::defaults($this->facts)];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $aendern */
    private function update(callable $aendern): void
    {
        $sperre = fopen($this->dir . '/lock', 'c');
        if ($sperre === false || !flock($sperre, LOCK_EX)) {
            throw new RuntimeException('Arbeitsordner nicht beschreibbar');
        }
        $tmp = $this->dir . '/state.tmp';
        file_put_contents($tmp, json_encode($aendern($this->state()), JSON_THROW_ON_ERROR));
        chmod($tmp, 0600);
        rename($tmp, $this->dir . '/state.json');
        fclose($sperre);
    }

    // --- Der Server --------------------------------------------------------

    /** @return list<string> Adressen aus dem DNS, nicht aus /etc/hosts: dort steht der eigene Name oft mit 127.0.1.1 */
    public static function resolve(string $name, bool $sechs = false): array
    {
        $satz = @dns_get_record($name . '.', $sechs ? DNS_AAAA : DNS_A) ?: [];
        $ips = array_values(array_filter(array_column($satz, $sechs ? 'ipv6' : 'ip'), is_string(...)));

        return $ips !== [] || $sechs ? $ips : (@gethostbynamel($name . '.') ?: []);
    }

    public static function reaches(string $host): bool
    {
        $c = @stream_socket_client('tcp://' . $host . ':443', $nr, $text, 4);
        if ($c === false) {
            return false;
        }
        fclose($c);

        return true;
    }

    /** @return list<int> TCP-Ports, auf denen gerade etwas lauscht */
    public static function listening(): array
    {
        $belegt = [];
        foreach (explode("\n", (string) @shell_exec('ss -H -tln 2>/dev/null')) as $zeile) {
            if (preg_match('/:(\d+)$/', preg_split('/\s+/', trim($zeile))[3] ?? '', $m) === 1) {
                $belegt[(int) $m[1]] = true;
            }
        }

        return array_keys($belegt);
    }

    /**
     * Was auf einem eingerichteten Server schon gilt, als Vorgabe für die Fragen.
     *
     * @param list<int> $ports
     * @return array<string, mixed>
     */
    private static function current(array $ports): array
    {
        $lies = static fn (string $datei): string => (string) @file_get_contents($datei);
        $treffer = static fn (string $muster, string $text): string => preg_match($muster, $text, $m) === 1 ? $m[1] : '';
        $spiele = $lies('/etc/sernuvio/game-panel.env');
        $wings = $lies('/etc/pterodactyl/config.yml');
        $aus = [
            'admin_email' => '', 'import' => false,
            'webserver' => $treffer('/^Webserver: (nginx|apache),/m', $lies('/etc/sernuvio/installed')) ?: 'nginx',
            'database' => WebSetup::databaseChoice($lies('/etc/sernuvio/installed'), is_file('/etc/sernuvio/mysql.json')),
            'dns' => is_file('/etc/sernuvio/powerdns.key'),
            'mail' => str_contains($lies('/etc/postfix/main.cf'), 'sernuvio'),
            'calendar' => is_file('/etc/sernuvio/calendar'),
            'webmail' => is_link('/opt/sernuvio-webmail/current'),
            'analytics' => is_link('/opt/sernuvio-analytics/current'),
            'hardening' => is_file('/etc/fail2ban/jail.d/sernuvio.conf'),
            'auto_updates' => is_file('/etc/apt/apt.conf.d/52sernuvio-auto-upgrades') && !is_file('/etc/sernuvio/auto-updates-off'),
            'disk_quota' => is_file('/etc/sernuvio/disk-quota'),
            'vms' => is_file('/etc/sernuvio/vm.ini'),
            'steam' => is_file('/etc/sernuvio/steam.ini'),
            'ftp' => is_file('/etc/sernuvio/ftp.ini'),
            'postgres' => is_file('/etc/sernuvio/postgres.json'),
            'docker' => is_file('/usr/bin/docker') && preg_match('/^(apps|images)\h*=\h*\S/m', $lies('/etc/sernuvio/docker.ini')) === 1,
            'game_panel' => $spiele !== '', 'game_node' => $spiele !== '' && $wings !== '',
        ];
        foreach (['game_host' => $treffer("/^GP_HOST='([^']+)'/m", $spiele), 'game_email' => $treffer("/^GP_ADMIN_MAIL='([^']+)'/m", $spiele),
            'node_host' => $treffer('~/etc/letsencrypt/live/([a-z0-9.-]+)/~', $wings)] as $feld => $wert) {
            if ($wert !== '') {
                $aus[$feld] = $wert;
            }
        }
        // „Reparieren“ fragt nicht nach: Was sich nicht ablesen lässt, bleibt unberührt, statt geraten zu werden
        $aus['game_panel'] = $aus['game_panel'] && isset($aus['game_host'], $aus['game_email']);
        $aus['game_node'] = $aus['game_node'] && $aus['game_panel'] && isset($aus['node_host']);
        // Eigene Ausnahmen der Sperre blieben sonst nicht erhalten
        $aus['ignore'] = implode(' ', array_filter(preg_split('/\s+/', $treffer('/^ignoreip\h*=\h*(.+)$/m', $lies('/etc/fail2ban/jail.d/sernuvio.conf'))) ?: [],
            static fn (string $netz): bool => preg_match('~^[0-9a-fA-F:.]+(/[0-9]{1,3})?$~D', $netz) === 1 && !in_array($netz, ['127.0.0.1/8', '::1'], true)));
        $adresse = [];
        foreach (['/etc/nginx/sites-available/sernuvio.conf', '/etc/nginx/conf.d/sernuvio.conf',
            '/etc/apache2/sites-available/sernuvio.conf', '/etc/httpd/conf.d/sernuvio.conf'] as $datei) {
            if (is_file($datei) && str_contains($datei, '/nginx/') === ($aus['webserver'] === 'nginx')) {
                $adresse = WebSetup::panelAddress($lies($datei));
                break;
            }
        }

        return $aus + ($adresse ?: (in_array(8443, $ports, true) ? ['panel_mode' => 'keep'] : []));
    }

    /**
     * Was die Einrichtung über den Server wissen muss. Nur lesend.
     *
     * @return array<string, mixed>
     */
    public static function facts(int $port): array
    {
        $os = @parse_ini_file('/etc/os-release') ?: [];
        $adressen = $oeffentlich = $sechs = [];
        foreach (function_exists('net_get_interfaces') ? (net_get_interfaces() ?: []) : [] as $name => $schnittstelle) {
            foreach (preg_match('/^(lo|docker|br-|veth|virbr)/', (string) $name) === 1 ? [] : ($schnittstelle['unicast'] ?? []) as $eintrag) {
                $ip = (string) ($eintrag['address'] ?? '');
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $adressen[] = $ip;
                    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
                        $oeffentlich[] = $ip;
                    }
                } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_GLOBAL_RANGE) !== false) {
                    $sechs[] = $ip;
                }
            }
        }
        $name = strtolower(trim((string) @shell_exec('hostname -f 2>/dev/null'))) ?: (string) gethostname();
        $speicher = (new SystemMetrics())->memory();
        $belegt = self::listening();
        $da = static fn (string ...$pfade): bool => array_filter($pfade, is_executable(...)) !== [];
        $nginx = $da('/usr/sbin/nginx');
        $apache = $da('/usr/sbin/apache2', '/usr/sbin/httpd');

        return [
            'os' => (string) ($os['PRETTY_NAME'] ?? PHP_OS), 'hostname' => $name, 'address' => $oeffentlich[0] ?? $adressen[0] ?? $name,
            'public_ips' => $oeffentlich, 'public_ips6' => $sechs, 'arch' => php_uname('m'),
            'container' => preg_match('/^(?!none$)[a-z0-9-]{2,30}$/D', $art = trim((string) @shell_exec('systemd-detect-virt -c 2>/dev/null'))) === 1 ? $art : '',
            'wings' => is_file('/etc/pterodactyl/config.yml'), 'memory' => $speicher['total'] ?? null, 'disk' => (int) @disk_free_space('/') ?: null,
            'cores' => (new SystemMetrics())->cores(), 'ports' => $belegt, 'setup_port' => $port,
            'apt' => $da('/usr/bin/apt-get'), 'webserver' => $apache && !$nginx ? 'apache' : 'nginx', 'webserver_found' => $nginx || $apache,
            // Nach einem abgebrochenen Lauf lauscht dort womöglich schon die eigene Oberfläche
            'begun' => is_dir('/etc/sernuvio'),
            'installed' => is_file('/etc/sernuvio/installed'),
            'current' => is_file('/etc/sernuvio/installed') ? self::current($belegt) : [],
        ];
    }
}
