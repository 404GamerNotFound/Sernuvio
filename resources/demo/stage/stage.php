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

$app = dirname(__DIR__, 3);
$stage = dirname($app);
require __DIR__ . '/world.php';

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
