<?php
declare(strict_types=1);

/**
 * Baut die Ansichten der Demo: kopiert das Panel in einen Wegwerfordner, startet es dort abgeschottet mit erfundenen
 * Daten (stage.php), folgt allen Links und legt jede Seite als fertiges HTML ab. Nur für bin/demo.php.
 *
 * Auf den Demo-Server kommt davon nichts außer dem HTML: kein Controller, keine Datenbank, kein Schlüssel.
 */
final class DemoBuild
{
    public const LANGUAGES = ['de', 'en', 'es', 'fr'];
    /** Rolle => Benutzer aus data.json. 0 ist niemand: die Seiten vor der Anmeldung. */
    public const ROLES = ['admin' => 1, 'customer' => 2, 'guest' => 0];
    private const START = ['admin' => ['/', '/games/connection?neu=1', '/websites/8', '/acting'], 'customer' => ['/'], 'guest' => ['/login', '/password/forgot']];
    private const MAX_ROUTES = 900;
    private const BATCH = 16;

    /** Nichts davon darf beim Bauen laufen; stage.php ersetzt es durch leere Antworten. */
    public const DISABLED = 'gethostname,disk_total_space,disk_free_space,posix_getpwuid,posix_getgrgid,get_current_user,php_uname,dns_get_record,gethostbyname,'
        . 'gethostbynamel,checkdnsrr,proc_open,popen,shell_exec,exec,system,passthru,fsockopen,pfsockopen,stream_socket_client,curl_init,curl_exec,curl_multi_exec,mail,'
        . 'pcntl_exec,pcntl_fork,stream_socket_server,stream_socket_accept,socket_create,socket_connect,dl,symlink,link,posix_kill,ftp_connect,ftp_ssl_connect,ssh2_connect';

    /** Links, die keine Seite sind, sondern etwas auslösen, herunterladen oder nachladen. */
    private const SKIP = '~^/(?:language|acting|logout|api|oauth|analytics-login|analytics|webmail|tools|list|p|cluster-login|login/link|password/reset)(?:/|$)'
        . '|/(?:download|export|zip|tail|rotated|status|output|journal|profile|screenshot|describe|dkim-status|return|abort)$|^/websites/\d+/hosting/~';

    /** Skripte der Oberfläche, die in der Demo mitlaufen. fetch() ist dort ersetzt (demo.js), die CSP sperrt den Rest. */
    private const SCRIPTS = ['app.js', 'vendor/bootstrap.bundle.min.js', 'vendor/xterm.js', 'vendor/xterm-addon-fit.js', 'terminal.js', 'package-jobs.js', 'nodejs.js', 'game-console.js', 'vms.js', 'eggs.js'];

    /** Abrufe, mit denen sich eine Seite selbst füllt. Ihre Antwort reist in der Seite mit, denn die Demo fragt nie nach. */
    private const ANSWERS = '~\s(?:data-sv-log|data-status|data-sv-dkim-url)="(/[^"]+)"~';

    private string $stage;
    /** Das Panel selbst; daneben liegen etc, usr, var und proc des erfundenen Servers */
    private string $app;
    /** @var array<string, array{html: string}> Schlüssel rolle|sprache|pfad */
    private array $pages = [];
    /** @var array<string, string> Schlüssel wie oben, Wert JSON */
    private array $answers = [];
    /** @var array<string, string> */
    private array $skipped = [];
    /** @var list<string> */
    public array $problems = [];
    /** @var array<string, true> */
    private array $assets = [];

    public function __construct(private readonly string $project, private readonly string $bundle, private readonly string $version)
    {
        $base = realpath(sys_get_temp_dir()) ?: throw new RuntimeException('No temporary directory.');
        $this->stage = $base . '/sernuvio-stage-' . bin2hex(random_bytes(6));
        $this->app = $this->stage . '/app';
    }

    public function run(): int
    {
        foreach (['pdo_sqlite', 'sodium', 'mbstring', 'ctype'] as $extension) {
            extension_loaded($extension) || throw new RuntimeException('PHP extension missing: ' . $extension);
        }
        try {
            $this->prepare();
            $routes = $this->crawl('de');
            $this->render(array_diff(self::LANGUAGES, ['de']), $routes);
            $this->answers();
            if ($this->problems !== []) {
                throw new RuntimeException("Pages with errors:\n" . implode("\n", array_slice(array_unique($this->problems), 0, 60)));
            }

            return $this->write();
        } finally {
            self::remove($this->stage);
        }
    }

    /** Für tests/ui: nur die Bühne in einer Sprache aufbauen und stehen lassen. Aufräumen muss der Aufrufer. */
    public function stand(string $lang = 'de'): string
    {
        $this->prepare([$lang]);

        return $this->stage;
    }

    /** @return list<string> Aufruf von PHP, abgeschottet auf die Bühne */
    public static function php(string $stage): array
    {
        $tmp = $stage . '/app/storage/tmp';

        return [PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'disable_functions=' . self::DISABLED, '-d', 'allow_url_fopen=0', '-d', 'display_errors=stderr', '-d', 'log_errors=0',
            '-d', 'memory_limit=512M', '-d', 'xdebug.mode=off', '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=off',
            '-d', 'opcache.file_cache=' . $tmp . '/opcache', '-d', 'opcache.file_cache_only=1', '-d', 'opcache.validate_timestamps=0', '-d', 'sys_temp_dir=' . $tmp, '-d', 'auto_prepend_file=', '-d', 'date.timezone=Europe/Berlin'];
    }

    // --- Bühne ------------------------------------------------------------------------------------------------

    /** @param list<string> $languages */
    private function prepare(array $languages = self::LANGUAGES): void
    {
        mkdir($this->stage, 0700);
        mkdir($this->app, 0700);
        foreach (['src', 'templates', 'lang', 'database', 'resources/vhost', 'resources/php', 'resources/themes', 'resources/demo/stage', 'public/assets'] as $dir) {
            $this->copy($dir);
        }
        foreach (['config/app.php', 'config/routes.php', 'resources/icons.php'] as $file) {
            $this->copy($file);
        }
        rename($this->app . '/config/app.php', $this->app . '/config/app.original.php');
        copy(__DIR__ . '/config.php', $this->app . '/config/app.php');

        foreach ($this->files($this->app . '/src') as $file) {
            $this->rewrite($file);
        }
        $this->rewrite($this->app . '/config/app.original.php');
        $this->patch();
        $this->server();
        foreach ($languages as $lang) {
            [$code, $out, $err] = $this->start('prepare', $lang, '');
            $code === 0 || throw new RuntimeException('Demo data (' . $lang . '): ' . trim($out . ' ' . $err));
        }
    }

    private function copy(string $path): void
    {
        $from = $this->project . '/' . $path;
        $to = $this->app . '/' . $path;
        if (is_link($from) || !file_exists($from)) {
            throw new RuntimeException('Missing or linked source: ' . $path);
        }
        if (is_file($from)) {
            is_dir(dirname($to)) || mkdir(dirname($to), 0700, true);
            copy($from, $to) || throw new RuntimeException('Cannot copy ' . $path);
            return;
        }
        foreach (scandir($from) ?: [] as $entry) {
            // Nur gewöhnliche Dateien; Punktdateien und Sicherungskopien bleiben draußen
            if (preg_match('~^[A-Za-z0-9_-][A-Za-z0-9._-]*$~D', $entry) === 1 && !str_ends_with($entry, '.tmp') && !is_link($from . '/' . $entry)) {
                $this->copy($path . '/' . $entry);
            }
        }
    }

    /** @return list<string> */
    private function files(string $dir): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $file->isFile() && $files[] = $file->getPathname();
        }

        return $files;
    }

    /** Feste Pfade des Servers zeigen in die Bühne; stage.php nimmt sie aus der Ausgabe wieder heraus. */
    private function rewrite(string $file): void
    {
        $code = (string) file_get_contents($file);
        $new = (string) preg_replace('~(?<=[\'"])/(etc|usr|var|proc|opt|run)(?=[/\'"])~', $this->stage . '/$1', $code);
        // Wortgleich gebraucht: Suchpfad der Helfer und die Liste eines Programms
        $new === $code || file_put_contents($file, $new);
    }

    private function patch(): void
    {
        foreach (require __DIR__ . '/patches.php' as $file => $methods) {
            $path = $this->app . '/src/' . $file;
            $code = (string) @file_get_contents($path);
            foreach ($methods as $method => $line) {
                $code = (string) preg_replace_callback('~(\bfunction ' . $method . '\([^{;]*\{\n)~', static fn (array $m): string => $m[1] . '        ' . $line . "\n", $code, 1, $count);
                $count === 1 || throw new RuntimeException('resources/demo/stage/patches.php: ' . $file . ' has no method ' . $method . '()');
            }
            file_put_contents($path, $code);
        }
    }

    /** Was das Panel auf dem Server nachsieht: eingerichtete Dienste, ihre Vorgaben und /proc. */
    private function server(): void
    {
        $bin = $this->stage . '/usr/bin/';
        $tools = "panel_user = sernuvio\nweb_user = www-data\nphp = {$bin}php\ncomposer = {$bin}composer\npython = {$bin}python3\nbusybox = {$bin}busybox\nmemory_max = 1024\n";
        $files = [
            '/etc/sernuvio/installed' => "Oberflaeche: sernuvio\nDatenbank: ja\n", '/etc/sernuvio/powerdns.key' => "demo\n", '/etc/sernuvio/calendar' => '',
            '/etc/sernuvio/dns.json' => '{"ipv4":"203.0.113.5","ipv6":"2001:db8::5","mail_host":"mail.server1.example","nameservers":["ns1.example.net","ns2.example.net"]}',
            '/etc/sernuvio/analytics.json' => json_encode(['api_url' => 'https://panel.example:8443/analytics/', 'token' => str_repeat('0', 32), 'import_url' => 'https://panel.example:8443/analytics/',
                'import_token' => str_repeat('0', 32), 'public_path' => '/analytics/', 'sso_secret' => str_repeat('0', 64)]),
            '/etc/sernuvio/node.ini' => "panel_user = sernuvio\nport_min = 31000\nport_max = 31999\nnode = {$bin}node\nmemory_max = 1024\n", '/etc/sernuvio/docker.ini' => "docker = {$bin}docker\napps = *\n",
            '/etc/sernuvio/sitetool.ini' => "panel_user = sernuvio\nweb_user = www-data\nroots = {$this->stage}/var/www/vhosts\nwp = {$this->stage}/usr/local/bin/wp\nphp = {$bin}php\nmemory_limit = 512M\nclamscan = {$bin}clamscan\n",
            '/etc/sernuvio/composer.ini' => $tools, '/etc/sernuvio/python.ini' => $tools, '/etc/sernuvio/phpapp.ini' => $tools, '/etc/sernuvio/terminal.ini' => $tools,
            '/etc/sernuvio/ftp.ini' => '', '/etc/sernuvio/steam.ini' => '', '/etc/sernuvio/vm.ini' => '', '/etc/sernuvio/update.conf' => '',
            '/etc/postfix/sernuvio_virtual_domains' => "cafe-morgenrot.example\n", '/etc/os-release' => "PRETTY_NAME=\"Debian GNU/Linux 13 (trixie)\"\nID=debian\nVERSION_ID=\"13\"\n",
            '/proc/loadavg' => "0.62 0.58 0.55 2/412 9912\n", '/proc/uptime' => "3542400.10 100.0\n", '/proc/cpuinfo' => implode('', array_map(static fn (int $i): string => "processor\t: $i\n\n", range(0, 7))),
            '/proc/meminfo' => "MemTotal: 16777216 kB\nMemFree: 5200000 kB\nMemAvailable: 10100000 kB\nBuffers: 300000 kB\nCached: 4800000 kB\nSReclaimable: 200000 kB\nSwapTotal: 2097152 kB\nSwapFree: 2097152 kB\n",
            '/proc/stat' => "cpu  1000 0 500 8000 100 0 0 0 0 0\nprocs_running 2\nbtime 1700000000\n",
            '/app/storage/vms-pool.json' => '{"used":103079215104,"total":322122547200,"gb":300}',
        ];
        foreach ($files as $path => $content) {
            is_dir(dirname($this->stage . $path)) || mkdir(dirname($this->stage . $path), 0755, true);
            file_put_contents($this->stage . $path, $content);
        }
        foreach (['cluster', 'composer', 'docker', 'firewall', 'ftp', 'mail', 'node', 'phpapp', 'protect', 'python', 'site-isolation', 'sitetool', 'steam', 'terminal', 'vm', 'vpn', 'ssh', 'serverbackup',
            'apply', 'cert', 'php', 'update', 'discover', 'fpm-pool'] as $name) {
            $this->program('/usr/local/sbin/sernuvio-' . $name);
        }
        foreach (['php', 'php8.3', 'php8.4', 'php8.5', 'git', 'certbot', 'tar', 'mysql', 'mysqldump', 'mariadb', 'mariadb-dump', 'node', 'npm', 'docker', 'incus', 'chromium', 'composer', 'python3', 'sudo', 'busybox', 'clamscan'] as $name) {
            $this->program('/usr/bin/' . $name);
        }
        $this->program('/usr/sbin/nginx');
        $this->program('/usr/local/bin/wp');
        foreach (['8.3', '8.4', '8.5'] as $version) {
            mkdir($this->stage . '/etc/php/' . $version . '/fpm', 0755, true);
        }
        foreach (['backup-run', 'backups', 'cache', 'cert-jobs', 'cert-status', 'cms-install', 'composer-jobs', 'cron', 'game-eggs', 'git-jobs', 'git-run', 'malware-jobs', 'monitor', 'moves', 'nodejs-jobs',
            'php-jobs', 'phpapp-jobs', 'plesk-import', 'python-jobs', 'screenshots', 'sessions', 'tmp', 'tmp/opcache', 'update-jobs', 'vhosts', 'vulndb', 'wordpress-jobs'] as $dir) {
            is_dir($this->app . '/storage/' . $dir) || mkdir($this->app . '/storage/' . $dir, 0755, true);
        }
        foreach (glob(__DIR__ . '/screenshots/*.png') ?: [] as $image) {
            copy($image, $this->app . '/storage/screenshots/' . basename($image));
        }
    }

    private function program(string $path): void
    {
        is_dir(dirname($this->stage . $path)) || mkdir(dirname($this->stage . $path), 0755, true);
        file_put_contents($this->stage . $path, '');
        chmod($this->stage . $path, 0755);
    }

    // --- Ausführen --------------------------------------------------------------------------------------------

    /** @return list<string> */
    private function command(string $mode, string $lang): array
    {
        return [...self::php($this->stage), $this->app . '/resources/demo/stage/stage.php', $mode, $lang];
    }

    /** @return array{0: resource, 1: array<int, resource>} */
    private function spawn(string $mode, string $lang, string $input): array
    {
        // Keine geerbte Umgebung: weder Zugangsdaten noch Einstellungen des Servers, auf dem gebaut wird
        $process = proc_open($this->command($mode, $lang), [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $this->app, ['LANG' => 'C.UTF-8', 'TMPDIR' => $this->app . '/storage/tmp',
            'PATH' => $this->stage . '/usr/local/bin:' . $this->stage . '/usr/sbin:' . $this->stage . '/usr/bin']);
        is_resource($process) || throw new RuntimeException('PHP could not be started.');
        fwrite($pipes[0], $input);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function start(string $mode, string $lang, string $input): array
    {
        [$process, $pipes] = $this->spawn($mode, $lang, $input);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    /**
     * Mehrere Seiten nebeneinander ausgeben.
     *
     * @param list<array{0: string, 1: string, 2: string}> $jobs Rolle, Sprache, Pfad
     * @return array<string, array{status: int, body: string, problems: list<string>}>
     */
    private function pages(array $jobs): array
    {
        $groups = [];
        foreach ($jobs as [$role, $lang, $path]) {
            $groups[$role . '|' . $lang][] = $path;
        }
        $queue = [];
        foreach ($groups as $group => $paths) {
            // Gleiches Konto, gleiche Sprache: Mehrere Seiten teilen sich einen Start des Panels
            foreach (array_chunk($paths, self::BATCH) as $chunk) {
                $queue[] = [$group, $chunk];
            }
        }
        $running = $results = [];
        $slots = max(2, min(8, self::cores()));
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $slots) {
                [$group, $paths] = array_shift($queue);
                [$role, $lang] = explode('|', $group);
                [$process, $pipes] = $this->spawn('render', $lang, json_encode(['paths' => $paths, 'user' => self::ROLES[$role]], JSON_THROW_ON_ERROR));
                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);
                $running[] = ['process' => $process, 'pipes' => $pipes, 'out' => '', 'err' => '', 'since' => microtime(true), 'group' => $group, 'paths' => $paths];
            }
            $read = [];
            foreach ($running as $run) {
                array_push($read, $run['pipes'][1], $run['pipes'][2]);
            }
            $none = null;
            stream_select($read, $none, $none, 1);
            foreach ($running as $index => &$run) {
                $run['out'] .= stream_get_contents($run['pipes'][1]);
                $run['err'] .= stream_get_contents($run['pipes'][2]);
                $late = microtime(true) - $run['since'] > 120;
                if (!$late && !(feof($run['pipes'][1]) && feof($run['pipes'][2]))) {
                    continue;
                }
                $late && proc_terminate($run['process'], 9);
                proc_close($run['process']);
                $done = [];
                foreach (explode("\n", $run['out']) as $line) {
                    $answer = json_decode($line, true);
                    if (is_array($answer)) {
                        $results[$run['group'] . '|' . $answer['path']] = ['status' => $answer['status'], 'body' => (string) base64_decode($answer['body']), 'problems' => $answer['problems']];
                        $done[] = $answer['path'];
                    }
                }
                // Eine Weiterleitung beendet den Prozess: Was danach käme, bekommt einen neuen
                $rest = array_values(array_diff($run['paths'], $done));
                if ($done === []) {
                    $results[$run['group'] . '|' . array_shift($rest)] = ['status' => 500, 'body' => '', 'problems' => [($late ? 'timeout ' : 'no answer: ') . mb_substr(trim($run['out'] . ' ' . $run['err']), 0, 400)]];
                }
                if ($rest !== []) {
                    $queue[] = [$run['group'], $rest];
                }
                unset($running[$index]);
            }
            unset($run);
        }

        return $results;
    }

    private static function cores(): int
    {
        if (is_readable('/proc/cpuinfo')) {
            return max(1, substr_count((string) file_get_contents('/proc/cpuinfo'), "processor\t"));
        }

        return PHP_OS_FAMILY === 'Darwin' ? 6 : 2;
    }

    /** Allen Links folgen. @return list<array{0: string, 1: string}> Rolle und Pfad jeder Seite */
    private function crawl(string $lang): array
    {
        $known = $queue = $routes = $series = [];
        foreach (self::START as $role => $paths) {
            foreach ($paths as $path) {
                $known[$role . '|' . $path] = true;
                $queue[] = [$role, $path];
            }
        }
        while ($queue !== []) {
            $results = $this->pages(array_map(static fn (array $r): array => [$r[0], $lang, $r[1]], $queue));
            $queue = [];
            foreach ($results as $key => $result) {
                [$role, , $path] = explode('|', $key, 3);
                if (!$this->take($key, $result)) {
                    continue;
                }
                $routes[] = [$role, $path];
                preg_match_all('~<a\b[^>]*?\shref="([^"]*)"~', $result['body'], $links);
                foreach (array_unique($links[1]) as $href) {
                    $route = self::route(html_entity_decode($href, ENT_QUOTES | ENT_HTML5), $path);
                    // Inhalt jeder Sicherung und Verlauf jeder Aufgabe sähen gleich aus: je Webseite eine davon
                    if ($route !== null && preg_match('~^(/websites/\d+/(?:backups|cron))/\d+/~', $route, $m) === 1) {
                        $series[$role . $m[1]] ??= $route;
                        $route = $series[$role . $m[1]] === $route ? $route : null;
                    }
                    if ($route !== null && !isset($known[$role . '|' . $route])) {
                        $known[$role . '|' . $route] = true;
                        $queue[] = [$role, $route];
                    }
                }
            }
            count($known) <= self::MAX_ROUTES || throw new RuntimeException('Too many demo pages; exclude a link in DemoBuild::route().');
        }

        return $routes;
    }

    /** @param list<string> $languages @param list<array{0: string, 1: string}> $routes */
    private function render(array $languages, array $routes): void
    {
        $jobs = [];
        foreach ($languages as $lang) {
            foreach ($routes as [$role, $path]) {
                $jobs[] = [$role, $lang, $path];
            }
        }
        foreach ($this->pages($jobs) as $key => $result) {
            if (!$this->take($key, $result) && !isset($this->skipped[$key])) {
                $this->problems[] = $key . ': missing in this language';
            }
        }
    }

    /** @param array{status: int, body: string, problems: list<string>} $result */
    private function take(string $key, array $result): bool
    {
        foreach ($result['problems'] as $problem) {
            $this->problems[] = $key . ': ' . $problem;
        }
        if ($result['status'] !== 200 || !str_contains($result['body'], '<html')) {
            // Weiterleitung oder „gibt es hier nicht“: kein Fehler, nur keine Seite
            $this->skipped[$key] = (string) $result['status'];
            return false;
        }
        $this->pages[$key] = ['html' => $result['body']];

        return true;
    }

    /** Die eine Schreibweise eines Links, oder null, wenn er in der Demo keine Seite ist. */
    public static function route(string $href, string $current = '/'): ?string
    {
        if (str_starts_with($href, '?')) {
            $href = strtok($current, '?') . $href;
        }
        if (!str_starts_with($href, '/') || str_starts_with($href, '//') || str_contains($href, '\\') || preg_match('~[\x00-\x20\x7f]~', $href) === 1) {
            return null;
        }
        $path = (string) parse_url($href, PHP_URL_PATH);
        $path = $path === '/' ? '/' : rtrim($path, '/');
        if (preg_match(self::SKIP, $path) === 1 || preg_match('~^(?:/|(?:/[A-Za-z0-9_.@-]+)+)$~D', $path) !== 1) {
            return null;
        }
        parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
        // Sortieren und Blättern ergäbe viele fast gleiche Seiten
        foreach (['sort', 'dir', 'desc', 'seite', 'page', 'offset', 'q'] as $name) {
            if (isset($query[$name])) {
                return null;
            }
        }
        // Neu einlesen und die Vorgabe eines Reiters zeigen dieselbe Seite
        unset($query['refresh'], $query['fresh']);
        ksort($query);

        return $path . ($query === [] ? '' : '?' . http_build_query($query));
    }

    /**
     * Die Arbeit auf die Prozessoren verteilen; ohne pcntl geht es der Reihe nach.
     *
     * @param list<string> $keys
     * @param Closure(list<string>): array<string, true> $work
     * @return array<string, true>
     */
    private function parallel(array $keys, Closure $work): array
    {
        $slots = min(4, self::cores());
        if ($slots < 2 || !function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            return $work($keys);
        }
        // Gleiche Ansichten bleiben beisammen: Sie teilen sich das meiste
        sort($keys);
        $children = [];
        foreach (array_chunk($keys, (int) ceil(count($keys) / $slots)) as $index => $chunk) {
            $file = $this->app . '/storage/tmp/part-' . $index;
            $pid = pcntl_fork();
            if ($pid === -1) {
                throw new RuntimeException('Cannot fork.');
            }
            if ($pid === 0) {
                try {
                    $result = ['assets' => $work($chunk)];
                } catch (Throwable $e) {
                    $result = ['error' => $e->getMessage()];
                }
                file_put_contents($file, json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE));
                // Ohne das Aufräumen des Hauptprozesses enden
                posix_kill((int) getmypid(), 9);
            }
            $children[$pid] = $file;
        }
        $assets = [];
        $errors = [];
        foreach ($children as $pid => $file) {
            pcntl_waitpid($pid, $status);
            $result = json_decode((string) @file_get_contents($file), true);
            $assets += $result['assets'] ?? [];
            isset($result['assets']) || $errors[] = $result['error'] ?? 'A worker ended without an answer.';
        }
        if ($errors !== []) {
            throw new RuntimeException(implode("\n", $errors));
        }

        return $assets;
    }

    private function answers(): void
    {
        $jobs = [];
        foreach ($this->pages as $key => $page) {
            [$role, $lang] = explode('|', $key, 3);
            preg_match_all(self::ANSWERS, $page['html'], $urls);
            foreach ($urls[1] as $url) {
                $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
                $jobs[$role . '|' . $lang . '|' . $url] = [$role, $lang, $url];
            }
        }
        foreach ($this->pages(array_values($jobs)) as $key => $result) {
            foreach ($result['problems'] as $problem) {
                $this->problems[] = $key . ': ' . $problem;
            }
            if ($result['status'] === 200 && is_array(json_decode($result['body'], true))) {
                $this->answers[$key] = $result['body'];
            } else {
                $this->problems[] = $key . ': no JSON (' . $result['status'] . ')';
            }
        }
    }

    // --- Ablegen ----------------------------------------------------------------------------------------------

    private function write(): int
    {
        require_once __DIR__ . '/DemoMarkup.php';
        $known = array_fill_keys(array_keys($this->pages), true);
        $texts = [];
        foreach (self::LANGUAGES as $lang) {
            $texts[$lang] = array_filter(require $this->project . '/lang/' . $lang . '.php', static fn (string $k): bool => str_starts_with($k, 'demo.'), ARRAY_FILTER_USE_KEY);
        }
        file_put_contents($this->bundle . '/texts.json', json_encode($texts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        mkdir($this->bundle . '/views', 0755);
        // Der Inhalt bestimmt die Marke: Nach einem neuen Bau holt der Browser CSS und JavaScript neu
        $stamp = hash_init('sha256');
        foreach ($this->files($this->project . '/public/assets') as $file) {
            hash_update($stamp, basename($file) . hash_file('sha256', $file));
        }
        hash_update($stamp, (string) hash_file('sha256', dirname(__DIR__) . '/demo.js'));
        $version = $this->version . '-' . substr(hash_final($stamp), 0, 8);
        $write = function (array $keys) use ($known, $version, $texts): array {
            $assets = [];
            foreach ($keys as $key) {
                [$role, $lang, $path] = explode('|', $key, 3);
                $answers = [];
                preg_match_all(self::ANSWERS, $this->pages[$key]['html'], $urls);
                foreach ($urls[1] as $url) {
                    $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5);
                    $answers[$url] = $this->answers[$role . '|' . $lang . '|' . $url] ?? '{}';
                }
                $markup = new DemoMarkup($role, $lang, $path, $known, self::SCRIPTS, $version, $answers, $texts);
                $html = $markup->clean($this->pages[$key]['html']);
                $assets += $markup->assets;
                // Der Dateiname ist die Prüfsumme des Schlüssels: Aus einer Anfrage kann so nie ein Pfad werden
                file_put_contents($this->bundle . '/views/' . hash('sha256', $key) . '.gz', (string) gzencode($html, 7));
            }

            return $assets;
        };
        $routes = array_keys($this->pages);
        $this->assets += $this->parallel($routes, $write);
        sort($routes);
        file_put_contents($this->bundle . '/views/routes.json', json_encode($routes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
        foreach (array_keys($this->assets) as $asset) {
            $from = match (true) {
                str_starts_with($asset, 'demo/') => __DIR__ . '/screenshots/' . basename($asset),
                str_starts_with($asset, 'demo') => dirname(__DIR__) . '/' . $asset,
                default => $this->project . '/public/assets/' . $asset,
            };
            $to = $this->bundle . '/public/assets/' . $asset;
            if (!is_file($from) || is_link($from)) {
                throw new RuntimeException('Missing asset: ' . $asset);
            }
            is_dir(dirname($to)) || mkdir(dirname($to), 0755, true);
            copy($from, $to) && chmod($to, 0644) || throw new RuntimeException('Cannot write asset: ' . $asset);
        }

        return count($routes);
    }

    /** @return array<string, string> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                $entry === '.' || $entry === '..' || self::remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
