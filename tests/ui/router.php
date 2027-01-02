<?php
declare(strict_types=1);

/** Einstieg der Oberflächentests, läuft in der Bühne unter php -S. Fehler von PHP gehen als Kopfzeile an den Test. */
if (PHP_SAPI !== 'cli-server') {
    exit;
}
$uri = (string) $_SERVER['REQUEST_URI'];
$path = (string) parse_url($uri, PHP_URL_PATH);
if (preg_match('~^/assets/[A-Za-z0-9._/-]+$~D', $path) === 1 && is_file(__DIR__ . '/public' . $path)) {
    return false;
}
$app = __DIR__;
$stage = dirname($app);
require $app . '/resources/demo/stage/world.php';
define('UI_TEST', true);
define('DEMO_DATABASE', $app . '/storage/de.sqlite');
// Hinter TLS, wie im Betrieb; die Adresse des Browsers ist erfunden
$_SERVER = array_replace($_SERVER, ['HTTPS' => 'on', 'REMOTE_ADDR' => '198.51.100.20', 'SERVER_ADDR' => '203.0.113.5', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php']);
$problems = [];
error_reporting(E_ALL);
set_error_handler(static function (int $level, string $text, string $file, int $line) use (&$problems, $stage): bool {
    if ((error_reporting() & $level) !== 0 && !str_contains($text, 'open_basedir restriction in effect')) {
        $problems[] = $text . ' in ' . str_replace($stage, '', $file) . ':' . $line;
    }

    return true;
});
ob_start();
register_shutdown_function(static function () use (&$problems, $stage): void {
    $fatal = error_get_last();
    if ($fatal !== null && in_array($fatal['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true)) {
        $problems[] = $fatal['message'];
    }
    if ($problems !== [] && !headers_sent()) {
        header('X-Ui-Problem: ' . base64_encode((string) json_encode(array_slice(array_unique($problems), 0, 5), JSON_INVALID_UTF8_SUBSTITUTE)));
    }
});
try {
    Sernuvio\Core\App::init($app);
    if (str_starts_with($path, '/api/v1')) {
        (new Sernuvio\Controllers\ApiController())->handle($_SERVER['REQUEST_METHOD'], $path);
        return;
    }
    session_save_path($app . '/storage/sessions');
    Sernuvio\Core\App::http($app)->dispatch($_SERVER['REQUEST_METHOD'], $uri);
} catch (Throwable $e) {
    http_response_code(500);
    $problems[] = get_class($e) . ': ' . $e->getMessage() . ' in ' . str_replace($stage, '', $e->getFile()) . ':' . $e->getLine();
}
