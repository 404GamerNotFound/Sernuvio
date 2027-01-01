<?php
declare(strict_types=1);

/**
 * Die Bühne der Demo: startet das echte Panel in einer Wegwerfkopie und gibt eine Seite als HTML aus.
 *
 * Läuft nur beim Bauen (bin/demo.php), nie auf dem Demo-Server im Web. Der Aufrufer sperrt Netz, Programme
 * und alle Ordner außer der Kopie; die gesperrten Funktionen stehen hier noch einmal mit leerer Antwort.
 *
 *   stage.php prepare <sprache>      Datenbank mit erfundenen Daten anlegen
 *   stage.php render <sprache>       Seiten ausgeben: Benutzer und Pfade als JSON auf stdin, je Seite eine Zeile JSON auf stdout
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const DEMO_HOST = 'panel.example:8443';
const DEMO_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.0 Safari/605.1.15';
/** Zu dieser Zeit gehören die Angaben in data.json; beim Laden rücken sie an den Tag des Baus. */
const DEMO_REFERENCE = '2026-12-29 20:15:14';

// Gesperrt über disable_functions (siehe bin/demo.php), deshalb hier frei für eine Antwort ohne Wirkung.
// In einer Bedingung, damit `php -l` die Datei auch ohne die Sperre annimmt.
if (!function_exists('proc_open')) {
    function gethostname(): string { return 'server1.example'; }
    function disk_total_space(string $p): float { return 480e9; }
    function disk_free_space(string $p): float { return 309e9; }
    function posix_getpwuid(int $id): array { return ['name' => $id === posix_geteuid() ? 'sernuvio' : 'www-data', 'uid' => $id, 'gid' => $id, 'dir' => '/var/www', 'shell' => '/usr/sbin/nologin', 'gecos' => '', 'passwd' => 'x']; }
    function posix_getgrgid(int $id): array { return ['name' => 'www-data', 'gid' => $id, 'members' => [], 'passwd' => 'x']; }
    function get_current_user(): string { return 'sernuvio'; }
    function php_uname(string $mode = 'a'): string { return ['s' => 'Linux', 'n' => 'server1.example', 'r' => '6.12.48+deb13-amd64', 'm' => 'x86_64'][$mode] ?? 'Linux server1.example 6.12.48+deb13-amd64 x86_64'; }
    function dns_get_record(string $h, int $t = 0): array { return []; }
    function gethostbyname(string $h): string { return $h; }
    function gethostbynamel(string $h): array { return []; }
    function checkdnsrr(string $h, string $t = 'MX'): bool { return false; }
    function proc_open(mixed ...$a): bool { return false; }
    function popen(string $c, string $m): bool { return false; }
    function shell_exec(string $c): ?string { return null; }
    function exec(string $c, mixed &$o = null, mixed &$r = null): string|false { $o = []; $r = 127; return false; }
    function system(string $c, mixed &$r = null): string|false { $r = 127; return false; }
    function passthru(string $c, mixed &$r = null): ?bool { $r = 127; return false; }
    function fsockopen(mixed ...$a): bool { return false; }
    function pfsockopen(mixed ...$a): bool { return false; }
    function stream_socket_client(mixed ...$a): bool { return false; }
    function curl_init(?string $u = null): bool { return false; }
    function curl_exec(mixed $c): bool { return false; }
    function curl_multi_exec(mixed $c, mixed &$r): int { $r = 0; return 0; }
    function mail(mixed ...$a): bool { return false; }
} else {
    fwrite(STDERR, "Only bin/demo.php may start this file.\n");
    exit(2);
}

$app = dirname(__DIR__, 3);
$stage = dirname($app);
require __DIR__ . '/answers.php';
require __DIR__ . '/words.php';

/** Statt eines Programms: die erfundene Antwort des genannten Root-Helfers, sonst nichts. */
function demo_process(array $args, array $env, ?string $stdin): array
{
    $helper = '';
    foreach ($args as $arg) {
        if (str_starts_with(basename((string) $arg), 'sernuvio-')) {
            $helper = basename((string) $arg);
        }
    }
    if ($helper === '') {
        return ['code' => 127, 'output' => ''];
    }
    $job = $stdin ?? '';
    foreach ($env as $name => $value) {
        if (str_starts_with((string) $name, 'SERNUVIO_')) {
            $job = (string) $value;
        }
    }
    $job = json_decode($job, true);
    $job = is_array($job) ? $job : [];
    if ($helper === 'sernuvio-mail' && ($job['action'] ?? '') === 'usage') {
        return ['code' => 0, 'output' => demo_mail_usage()];
    }

    return ['code' => 0, 'output' => json_encode(demo_helper($helper, $job), JSON_THROW_ON_ERROR)];
}

function demo_ptero_body(string $method, string $path, array $query): string
{
    return str_contains($path, '/files/contents')
        ? "difficulty=normal\ngamemode=survival\nmax-players=20\nmotd=Bauwelt\npvp=false\nserver-port=25565\nview-distance=10\nwhite-list=true\n"
        : demo_ptero($method, $path, $query);
}

function demo_path(string $stage, string $path): string
{
    return preg_match('~^/(?:var|etc|usr)/~', $path) === 1 ? $stage . $path : $path;
}

spl_autoload_register(static function (string $class) use ($app): void {
    if (str_starts_with($class, 'Sernuvio\\')) {
        $file = $app . '/src/' . str_replace('\\', '/', substr($class, 9)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require $app . '/src/Core/helpers.php';

[$mode, $lang] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!in_array($mode, ['prepare', 'render'], true) || !isset(Sernuvio\Core\Translator::SUPPORTED[$lang])) {
    exit(2);
}
define('DEMO_DATABASE', $app . '/storage/' . $lang . '.sqlite');

if ($mode === 'prepare') {
    require __DIR__ . '/fixtures.php';
    demo_fixtures($stage, $app, $lang);
    exit(0);
}

// --- Seiten ausgeben -------------------------------------------------------------------------------------------

$job = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
$problems = [];
$current = null;
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $text, string $file, int $line) use (&$problems, $stage): bool {
    // Mit @ unterdrückt: Das Panel rechnet an der Stelle selbst mit dem Fehler
    // oder der Zugriff lag außerhalb der Bühne: Genau das soll scheitern.
    if ((error_reporting() & $level) !== 0 && !str_contains($text, 'open_basedir restriction in effect')) {
        $problems[] = $text . ' in ' . str_replace($stage, '', $file) . ':' . $line;
    }

    return true;
});

/** Eine Zeile je Seite. Der Ordner der Bühne verschwindet aus der Ausgabe, übrig bleibt der Pfad des Servers. */
$finish = static function () use (&$problems, &$current, $stage, $app): void {
    $body = '';
    while (ob_get_level() > 0) {
        $body = (string) ob_get_clean() . $body;
    }
    if ($current === null) {
        return;
    }
    fwrite(STDOUT, json_encode([
        'path' => $current, 'status' => http_response_code() ?: 200,
        'body' => base64_encode(str_replace([$app, $stage], ['/opt/sernuvio', ''], $body)), 'problems' => $problems,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    $problems = [];
    $current = null;
};
// Weiterleitungen und Downloads beenden das Panel mit exit: Dann schreibt das Ende des Prozesses die Seite
register_shutdown_function(static function () use (&$problems, $finish): void {
    $fatal = error_get_last();
    if ($fatal !== null && in_array($fatal['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true)) {
        $problems[] = $fatal['message'];
    }
    $finish();
});

/** Die Anfrage, wie sie ein Browser an das Panel stellt. */
function demo_request(string $uri, string $lang): void
{
    $_SERVER = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri, 'HTTP_HOST' => DEMO_HOST, 'SERVER_NAME' => 'panel.example', 'SERVER_PORT' => '8443',
        'HTTPS' => 'on', 'REMOTE_ADDR' => '198.51.100.20', 'SERVER_ADDR' => '203.0.113.5', 'HTTP_USER_AGENT' => DEMO_AGENT, 'HTTP_ACCEPT_LANGUAGE' => $lang,
        'SERVER_SOFTWARE' => 'nginx', 'REQUEST_TIME' => time(), 'REQUEST_TIME_FLOAT' => microtime(true), 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php'];
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_REQUEST = $_GET;
    $_POST = $_FILES = $_COOKIE = [];
    http_response_code(200);
}

demo_request('/', $lang);
ob_start();
Sernuvio\Core\App::init($app);
session_save_path($app . '/storage/sessions');
ini_set('session.cache_limiter', '');
Sernuvio\Core\App::startSession();
$_SESSION['_locale'] = $lang;
if ((int) $job['user'] > 0) {
    Sernuvio\Core\Auth::login((int) $job['user']);
}
foreach ($job['paths'] as $uri) {
    $current = (string) $uri;
    try {
        ob_start();
        Sernuvio\Core\WebsiteNav::reset();
        // Die Seitenleiste zeigt die Bereiche einer Webseite, sobald deren Detailseite offen war
        if (preg_match('~^/websites/(\d+)/~', $uri, $m) === 1 && !isset($_SESSION['website_nav'][(int) $m[1]])) {
            demo_request('/websites/' . $m[1], $lang);
            Sernuvio\Core\App::router()->dispatch('GET', '/websites/' . $m[1]);
            ob_clean();
            Sernuvio\Core\WebsiteNav::reset();
            $problems = [];
        }
        demo_request($uri, $lang);
        Sernuvio\Core\App::router()->dispatch('GET', $uri);
    } catch (Throwable $e) {
        $problems[] = get_class($e) . ': ' . $e->getMessage() . ' in ' . str_replace($stage, '', $e->getFile()) . ':' . $e->getLine();
    }
    $finish();
}
