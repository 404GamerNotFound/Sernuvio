<?php
declare(strict_types=1);

/**
 * Baut die Demo wirklich und prüft jede Seite. Kein Netz, kein Server, keine echte Datenbank.
 * Alle Seiten werden direkt aus dem Paket gelesen, eine Auswahl dazu über den öffentlichen Einstieg aufgerufen.
 */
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
/** Sammelt, damit ein Lauf alle Funde nennt. */
function note(bool $result, string $message): array { static $found = []; if (!$result) { $found[] = $message; } return $found; }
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

/** Die fertige Seite zu einem Schlüssel rolle|sprache|pfad. */
function page(string $bundle, string $key): string
{
    return (string) gzdecode((string) file_get_contents($bundle . '/views/' . hash('sha256', $key) . '.gz'));
}

try {
    // Ein schon gebautes Paket prüfen: php tests/demo.php ORDNER (gearbeitet wird mit einer Kopie)
    [$rc, $output] = command(isset($argv[1]) ? ['cp', '-R', rtrim($argv[1], '/'), $bundle] : [PHP_BINARY, $project . '/bin/demo.php', 'build', $bundle]);
    check($rc === 0, $output);
    foreach (['storage', 'config', 'src', 'vendor', 'templates', 'database', 'lang', 'resources', '.demo-enabled'] as $name) {
        check(!file_exists($bundle . '/' . $name), 'Real panel data or code in the bundle: ' . $name);
    }
    $php = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($bundle, FilesystemIterator::SKIP_DOTS)) as $file) {
        check(!$file->isLink(), 'Link in the bundle: ' . $file);
        check(preg_match('~\.(?:sqlite|db|key|pem|env|ini|log|sql)$~', (string) $file) === 0, 'Unexpected file: ' . $file);
        if ($file->getExtension() === 'php') { $php[] = substr((string) $file, strlen($bundle) + 1); }
    }
    sort($php);
    check($php === ['DemoPanel.php', 'manage.php', 'public/index.php'], 'Unexpected PHP code: ' . implode(', ', $php));
    check(glob(sys_get_temp_dir() . '/sernuvio-stage*') === [] || PHP_OS_FAMILY !== 'Linux', 'The stage was not removed');

    // --- Jede einzelne Seite ------------------------------------------------------------------------------------
    $routes = json_decode((string) file_get_contents($bundle . '/views/routes.json'), true, 4, JSON_THROW_ON_ERROR);
    $known = array_fill_keys($routes, true);
    check(count($routes) > 2000 && count($known) === count($routes), 'Too few pages: ' . count($routes));
    check(count(glob($bundle . '/views/*.gz') ?: []) === count($routes), 'Pages and routes differ');
    $assets = [];
    $languages = [];
    foreach ($routes as $key) {
        note(preg_match('~^(admin|customer|guest)\|(de|en|es|fr)\|(/[^\s]*)$~D', $key, $m) === 1, 'Key: ' . $key);
        [, $role, $lang, $path] = $m;
        $languages[$role . '|' . $path][$lang] = true;
        $html = page($bundle, $key);
        note(str_contains($html, '<html lang="' . $lang . '"') && substr_count($html, 'id="demo-banner"') === 1 && str_contains($html, '</html>'), 'Incomplete page: ' . $key);
        note(preg_match('~\b(?:Warning|Fatal error|Notice|Deprecated): ~', strip_tags(substr($html, 0, 3000))) === 0, 'PHP diagnostic: ' . $key);
        // Ziele: kein Formular, kein Skript und kein Abruf führt aus der Seite
        note(preg_match('~<(?:form|button|input)\b[^>]*\s(?:action|formaction)=|<(?:iframe|object|embed|base)\b|name="_token"|\son[a-z]+="~i', $html) === 0, 'Live form, frame or handler: ' . $key);
        preg_match_all('~<script\b([^>]*)>([^<]*)~', $html, $scripts, PREG_SET_ORDER);
        foreach ($scripts as $script) {
            note(preg_match('~^ src="/assets/[a-z0-9./-]+\.js\?v=[0-9a-f.-]+"$~', $script[1]) === 1 && $script[2] === '' || str_starts_with($script[1], ' type="application/json" data-demo-answer="/'), 'Script: ' . $key . $script[1]);
        }
        note(strpos($html, '/assets/demo.js') < strpos($html, '/assets/app.js'), 'demo.js must come first: ' . $key);
        preg_match_all('~<input\b[^>]*\btype="(password|file)"[^>]*>~', $html, $inputs, PREG_SET_ORDER);
        foreach ($inputs as $input) {
            note(str_contains($input[0], $input[1] === 'file' ? ' disabled' : ' readonly'), 'Field accepts secrets: ' . $key);
        }
        // Kein Link ins Leere
        preg_match_all('~<a\b[^>]*\shref="([^"]*)"~', $html, $links);
        foreach (array_unique($links[1]) as $link) {
            $link = html_entity_decode($link, ENT_QUOTES | ENT_HTML5);
            if (str_starts_with($link, '#') || str_starts_with($link, 'https://')) { continue; }
            parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
            note(isset($query['lang']), 'Link without language: ' . $key . ' ' . $link);
            $target = [$query['lang'] . '|' . parse_url($link, PHP_URL_PATH), ($query['view'] ?? 'admin')];
            unset($query['lang'], $query['view']);
            ksort($query);
            $target[0] .= $query === [] ? '' : '?' . http_build_query($query);
            note(isset($known[$target[1] . '|' . $target[0]]) || isset($known['guest|' . $target[0]]), 'Dead link: ' . $key . ' → ' . $link);
        }
        // Nichts Echtes: Adressen und Netze sind für Beispiele reserviert, Geheimnisse gibt es nicht
        preg_match_all('~[A-Za-z0-9._%+-]+@([a-z0-9-]+(?:\.[a-z0-9-]+)+)~', $html, $mails);
        foreach (array_unique($mails[1]) as $domain) {
            note(filter_var($domain, FILTER_VALIDATE_IP) !== false || preg_match('~(?:^|\.)(?:example|test|invalid|example\.(?:com|net|org))$~', $domain) === 1 || in_array($domain, ['github.com', 'gitlab.com'], true), 'Real mail address? ' . $key . ' ' . $domain);
        }
        preg_match_all('~(?<![\d.])((?:\d{1,3}\.){3}\d{1,3})(?![\d.])~', (string) preg_replace('~<[^>]+>~', ' ', $html), $ips);
        foreach (array_unique($ips[1]) as $ip) {
            note(str_ends_with($ip, '.0.0.0') || preg_match('~^(?:0\.|10\.|127\.|192\.0\.2\.|198\.51\.100\.|203\.0\.113\.|192\.168\.|172\.(?:1[6-9]|2\d|3[01])\.|255\.)~', $ip) === 1 || filter_var($ip, FILTER_VALIDATE_IP) === false, 'Real address? ' . $key . ' ' . $ip);
        }
        note(preg_match('~-----BEGIN [A-Z ]*PRIVATE KEY-----\s*[A-Za-z0-9+/]{16}|\$2y\$|/Users/|sernuvio-stage~', $html) === 0, 'Secret or build path: ' . $key);
        note(!str_contains($html, sys_get_temp_dir()) && !str_contains($html, $project), 'Path of the build computer: ' . $key);
        preg_match_all('~"/assets/([^"?]+)\?v=~', $html, $used);
        $assets += array_fill_keys($used[1], true);
    }
    foreach ($languages as $path => $have) { note(count($have) === 4, 'Language missing: ' . $path); }
    foreach (array_keys($assets) as $asset) { note(is_file($bundle . '/public/assets/' . $asset), 'Missing asset: ' . $asset); }
    check(note(true, '') === [], implode("\n", array_slice(array_unique(note(true, '')), 0, 20)));
    // Die wichtigsten Bereiche müssen dabei sein, sonst fehlt still die Hälfte
    foreach (['/', '/websites', '/websites/4', '/websites/4?tab=databases', '/websites/4?tab=backups', '/websites/4/files', '/websites/4/wordpress', '/websites/8/malware', '/dns', '/mail', '/games', '/steam', '/vms', '/servers',
        '/monitor', '/terminal', '/security-audit', '/ereignisse', '/users', '/plans', '/settings', '/settings/options', '/settings/system', '/settings/firewall', '/settings/themes', '/settings/update', '/account'] as $path) {
        $path === '/settings/firewall' ? check(isset($known['admin|de|/settings/system/firewall']), 'Firewall missing') : check(isset($known['admin|de|' . $path]), 'Page missing: ' . $path);
    }
    foreach (['/', '/websites/4', '/billing', '/team', '/mail'] as $path) { check(isset($known['customer|en|' . $path]), 'Customer page missing: ' . $path); }
    check(!isset($known['customer|de|/users']) && !isset($known['customer|de|/settings']), 'Customer sees administration');

    // --- Über den öffentlichen Einstieg -------------------------------------------------------------------------
    check(request($bundle, '/?lang=de')[0] === 503, 'Disabled default');
    check(request($bundle, '/?lang=de&enabled=1')[0] === 503, 'Request can activate demo');
    check(command([PHP_BINARY, $project . '/bin/demo.php', 'build', $bundle])[0] !== 0, 'Builder overwrites directory');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'on'])[0] === 0, 'Enable failed');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'on'])[0] === 0, 'Enable not repeatable');
    // Würde irgendwo das Panel geladen, bräche der Aufruf hier ab
    mkdir($bundle . '/config');
    file_put_contents($bundle . '/config/app.php', '<?php throw new RuntimeException("Must not load production config");');
    file_put_contents($bundle . '/private.sqlite', 'private-data-canary');
    foreach (['/?lang=de', '/websites/4?tab=backups&lang=en', '/websites/4?lang=es&tab=backups', '/?view=customer&lang=fr', '/login?lang=de', '/login?view=customer&lang=de', '/websites/?lang=de', '/settings/options?group=login&lang=de'] as $path) {
        check(request($bundle, $path)[0] === 200, 'Demo page: ' . $path);
    }
    foreach (['/api/v1/websites', '/phpmyadmin', '/index.php', '/websites/99', '/websites/4?tab[]=x', '/websites/4?tab=unknown', '/websites/4/../../config/app.php', '/%2e%2e/private.sqlite', '/..%2fprivate.sqlite', "/views/routes.json",
        '/.demo-enabled', '/.env', '/login/link', '/.well-known/openid-configuration', '/oauth/authorize', '/users?view=customer', '/' . str_repeat('a', 700), '/databases/1/export', '/websites/4/backups/1/download'] as $path) {
        check(request($bundle, $path)[0] === 404, 'Unknown or production GET route accessible: ' . $path);
    }
    foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'TRACE', 'X'] as $method) {
        foreach (['/websites/1/delete', '/api/v1/websites'] as $path) {
            check(request($bundle, $path . '?lang=de', $method)[0] === 403, 'Mutation not blocked: ' . $method . ' ' . $path);
        }
    }
    check(request($bundle, '/?lang=de', 'HEAD')[1] === "\nSTATUS=200", 'HEAD returns content');
    $code = (string) file_get_contents($bundle . '/DemoPanel.php');
    check(preg_match('~\b(?:eval|exec|system|passthru|shell_exec|proc_open|popen|curl_\w+|fsockopen|session_start|setcookie|unserialize|include|require|PDO|file_put_contents|\$_POST|\$_FILES|\$_COOKIE|\$_REQUEST)\b~', $code) === 0, 'The public entry can do more than read');
    foreach (["connect-src 'none'", "form-action 'none'", "frame-ancestors 'none'", "script-src 'self';", 'Strict-Transport-Security', 'nosniff'] as $header) { check(str_contains($code, $header), 'Header missing: ' . $header); }
    check(command([PHP_BINARY, $bundle . '/manage.php', 'off'])[0] === 0, 'Disable failed');
    check(command([PHP_BINARY, $bundle . '/manage.php', 'off'])[0] === 0, 'Disable not repeatable');
    check(request($bundle, '/websites/4')[0] === 503, 'Still accessible after disable');
    check(request($bundle, '/websites/4', 'POST')[0] === 503, 'Disabled POST accessible');
    echo count($routes) . " demo pages, links, languages, isolation and enable/disable verified.\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
