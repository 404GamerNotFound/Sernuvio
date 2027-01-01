<?php
declare(strict_types=1);

/** Build a separate public, read-only Sernuvio demo. No panel code, database, configuration or helper ends up in it. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$de = str_starts_with(getenv('SERNUVIO_LANG') ?: 'en', 'de');
function demoText(string $en, string $deText): string { global $de; return $de ? $deText : $en; }
function demoFail(string $en, string $deText): never { fwrite(STDERR, demoText($en, $deText) . "\n"); exit(1); }
if (count($argv) !== 3 || $argv[1] !== 'build' || trim($argv[2]) === '') {
    echo demoText("Usage: php bin/demo.php build NEW_DIRECTORY\nThe bundle starts disabled. Run php NEW_DIRECTORY/manage.php on to enable it.\n", "Aufruf: php bin/demo.php build NEUES_VERZEICHNIS\nDas Paket ist zunächst deaktiviert. Mit php NEUES_VERZEICHNIS/manage.php on einschalten.\n");
    exit(count($argv) === 1 ? 0 : 2);
}
$project = dirname(__DIR__);
$parent = realpath(dirname(rtrim($argv[2], '/')));
$name = basename(rtrim($argv[2], '/'));
if ($parent === false || $name === '' || in_array($name, ['.', '..'], true)) {
    demoFail('The parent directory must exist.', 'Das übergeordnete Verzeichnis muss existieren.');
}
$destination = rtrim($parent, '/') . '/' . $name;
// A new directory only. Never change an existing website or an active installation.
if (file_exists($destination) || is_link($destination)) {
    demoFail('Destination already exists. Choose a new directory.', 'Das Ziel existiert bereits. Wähle ein neues Verzeichnis.');
}
// Auf einem eingerichteten Server stünden dessen Einstellungen neben dem Code
if (is_file('/etc/sernuvio/installed') && is_file($project . '/storage/sernuvio.sqlite')) {
    demoFail('This is a running panel. Build the demo from the source archive (sernuvio.de/quellcode).', 'Das ist ein laufendes Panel. Baue die Demo aus dem Quellarchiv (sernuvio.de/quellcode).');
}
umask(0022);
if (!mkdir($destination, 0755)) { demoFail('Cannot create destination.', 'Ziel kann nicht angelegt werden.'); }

// Geschlossene Liste: Vom Panel kommt nichts mit, was läuft. Die Seiten selbst baut DemoBuild.
$files = [
    'resources/demo/DemoPanel.php' => 'DemoPanel.php',
    'resources/demo/manage.php' => 'manage.php',
    'resources/demo/index.php' => 'public/index.php',
    'resources/demo/htaccess.txt' => 'public/.htaccess',
    'resources/demo/demo-theme.js' => 'public/assets/demo-theme.js',
    'public/assets/app.css' => 'public/assets/app.css',
    'public/assets/vendor/bootstrap.min.css' => 'public/assets/vendor/bootstrap.min.css',
    'public/assets/vendor/bootstrap-LICENSE.txt' => 'public/assets/vendor/bootstrap-LICENSE.txt',
    'public/assets/vendor/xterm-LICENSE.txt' => 'public/assets/vendor/xterm-LICENSE.txt',
    'LICENSE' => 'LICENSE', 'NOTICE' => 'NOTICE',
];
foreach ($files as $source => $target) {
    $from = $project . '/' . $source;
    $to = $destination . '/' . $target;
    $dir = dirname($to);
    if (!is_file($from) || is_link($from) || (!is_dir($dir) && !mkdir($dir, 0755, true)) || !copy($from, $to) || !chmod($to, 0644)) {
        demoFail('Could not build demo; the incomplete bundle remains disabled.', 'Demo konnte nicht gebaut werden; das unvollständige Paket bleibt deaktiviert.');
    }
}
require $project . '/src/Core/Version.php';
if (file_put_contents($destination . '/version.txt', \Sernuvio\Core\Version::NUMBER . "\n") === false) {
    demoFail('Could not write version; the bundle remains disabled.', 'Version konnte nicht geschrieben werden; das Paket bleibt deaktiviert.');
}
require $project . '/resources/demo/stage/build.php';
ini_set('memory_limit', '1G');
try {
    $count = (new DemoBuild($project, $destination, \Sernuvio\Core\Version::NUMBER))->run();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    demoFail('The pages could not be built; the bundle remains disabled and is incomplete.', 'Die Seiten ließen sich nicht bauen; das Paket bleibt deaktiviert und ist unvollständig.');
}
echo demoText('Pages: ', 'Seiten: ') . $count . "\n";
echo demoText('Demo bundle built (disabled): ', 'Demo-Paket gebaut (deaktiviert): ') . $destination . "\n";
echo demoText('Web document root: ', 'Dokumentenverzeichnis: ') . $destination . "/public\n";
echo 'php ' . escapeshellarg($destination . '/manage.php') . " on\n";
