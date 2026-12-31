<?php
declare(strict_types=1);

/** No network, server, background jobs or real database required. */
$project = dirname(__DIR__);
$base = sys_get_temp_dir() . '/sernuvio-demo-test-' . bin2hex(random_bytes(6));
if (!mkdir($base, 0700)) { exit(1); }
$bundle = $base . '/demo';
register_shutdown_function(static function () use ($base): void {
    $delete = static function (string $path) use (&$delete): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) { if ($entry !== '.' && $entry !== '..') { $delete($path . '/' . $entry); } }
            rmdir($path);
        } else { unlink($path); }
    };
    $delete($base);
});
function check(bool $result, string $message): void { if (!$result) { throw new RuntimeException($message); } }
function command(array $args): array
{
    $output = [];
    exec(implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $status);
    return [$status, implode("\n", $output)];
}
function request(string $bundle, string $path, string $method = 'GET'): array
{
    $code = <<<'PHP_CODE'
$_SERVER['REQUEST_METHOD'] = $argv[2];
$_SERVER['REQUEST_URI'] = $argv[3];
parse_str((string) parse_url($argv[3], PHP_URL_QUERY), $_GET);
$_POST = ['domain' => 'private-data-canary', 'password' => 'private-data-canary'];
$_FILES = ['upload' => ['tmp_name' => '/etc/passwd']];
$_COOKIE = ['sernuvio_session' => 'private-data-canary'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer private-data-canary';
register_shutdown_function(static function (): void { echo "\nSTATUS=" . (http_response_code() ?: 200); });
require $argv[1] . '/public/index.php';
PHP_CODE;
    [$status, $out] = command([PHP_BINARY, '-r', $code, $bundle, $method, $path]);
    check($status === 0, 'Request failed: ' . $path . ' ' . $out);
    check(preg_match('/\nSTATUS=(\d+)$/', $out, $m) === 1, 'No status: ' . $path);
    check(!preg_match('/\b(?:Warning|Fatal error|Notice|Deprecated):/', $out), 'PHP diagnostic: ' . $path);
    check(!str_contains($out, 'private-data-canary'), 'Request data leaked: ' . $path);
    return [(int) $m[1], $out];
}

try {
    [$rc, $output] = command([PHP_BINARY, $project . '/bin/demo.php', 'build', $bundle]);
    check($rc === 0, $output);
    check(!is_dir($bundle . '/storage') && !is_dir($bundle . '/config') && !is_dir($bundle . '/src') && !is_dir($bundle . '/vendor'), 'Real panel data/code copied');
    check(is_file($bundle . '/public/assets/app.css') && is_file($bundle . '/public/assets/demo.js'), 'Missing assets');
    check(!file_exists($bundle . '/.demo-enabled'), 'Demo unexpectedly enabled');
    check(request($bundle, '/?lang=de')[0] === 503, 'Disabled default');
    check(request($bundle, '/?lang=de&enabled=1')[0] === 503, 'Request can activate demo');
    check(command([PHP_BINARY, $project . '/bin/demo.php', 'build', $bundle])[0] !== 0, 'Builder overwrites directory');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'on'])[0] === 0, 'Enable failed');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'on'])[0] === 0, 'Enable not repeatable');
    // These canaries would fail immediately if production bootstrap, config or data were loaded.
    mkdir($bundle . '/config');
    file_put_contents($bundle . '/config/app.php', '<?php throw new RuntimeException("Must not load production config");');
    file_put_contents($bundle . '/private.sqlite', 'private-data-canary');
    require $project . '/resources/demo/DemoData.php';
    $paths = ['/', '/websites', '/websites/1', '/websites/2', '/websites/3'];
    foreach (array_keys(DemoData::sections()) as $tab) { $paths[] = '/websites/1/' . $tab; }
    $paths = [...$paths, ...array_keys(DemoData::pages())];
    foreach ($paths as $path) {
        [$code, $html] = request($bundle, $path . '?lang=de');
        check($code === 200 && str_contains($html, 'Demo-Modus'), 'Demo page: ' . $path);
        check(!preg_match('/>demo\.[a-z_]+</', $html), 'Untranslated text: ' . $path);
    }
    foreach (['en', 'es', 'fr'] as $lang) {
        [$code, $html] = request($bundle, '/websites/3/ssl?lang=' . $lang);
        check($code === 200 && str_contains($html, '<html lang="' . $lang . '">'), 'Language: ' . $lang);
    }
    [$code, $html] = request($bundle, '/websites/3/ssl?lang=de');
    check($code === 200 && str_contains($html, 'Zertifikat vorhanden') && str_contains($html, 'HTTPS jetzt aktivieren'), 'SSL demo example missing');
    foreach (['/api/v1/websites', '/phpmyadmin', '/websites/99', '/websites/1?tab[]=x', '/websites/1?tab=unknown', '/websites/1/../../config/app.php', '/login/link', '/settings/system', '/.well-known/openid-configuration', '/terminal'] as $path) {
        check(request($bundle, $path)[0] === 404, 'Unknown or production GET route accessible: ' . $path);
    }
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        foreach (['/demo-action', '/websites/1/delete', '/websites/1/ssl/activate', '/api/v1/websites', '/oauth/token', '/settings/update'] as $path) {
            check(request($bundle, $path . '?lang=de', $method)[0] === 403, 'Mutation not blocked: ' . $method . ' ' . $path);
        }
    }
    check(request($bundle, '/websites/1?lang=de')[0] === 200, 'A mutation changed fixture data');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'off'])[0] === 0, 'Disable failed');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'off'])[0] === 0, 'Disable not repeatable');
    check(request($bundle, '/websites/1')[0] === 503, 'Still accessible after disable');
    check(request($bundle, '/websites/1', 'POST')[0] === 503, 'Disabled POST accessible');
    echo count($paths) . " demo views, languages, isolation and enable/disable verified.\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
