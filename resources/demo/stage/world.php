<?php
declare(strict_types=1);

/**
 * Der erfundene Server: gesperrte Funktionen mit leerer Antwort, die Antworten der Helfer und der Autoloader.
 * Eingebunden von stage.php (Demo) und von tests/ui/router.php (Oberflächentests); beide setzen vorher $app und $stage.
 */
if (!isset($app, $stage)) {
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
    function curl_init(?string $u = null): bool { return defined('UI_TEST') ? throw new RuntimeException('Keine Verbindung.') : false; }
    function curl_exec(mixed $c): bool { return false; }
    function curl_multi_exec(mixed $c, mixed &$r): int { $r = 0; return 0; }
    function mail(mixed ...$a): bool { return false; }
} else {
    fwrite(STDERR, "Only bin/demo.php and tests/ui/server.php may start this file.\n");
    exit(2);
}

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
