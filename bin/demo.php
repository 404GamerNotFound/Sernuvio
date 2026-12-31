<?php
declare(strict_types=1);

/** Build a separate public, read-only Sernuvio demo. Never copy a panel database, config or helper. */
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
umask(0022);
if (!mkdir($destination, 0755)) { demoFail('Cannot create destination.', 'Ziel kann nicht angelegt werden.'); }

// Closed list, not a recursive copy of the productive panel. No symlinks are shipped.
$files = [
    'resources/demo/DemoPanel.php' => 'DemoPanel.php',
    'resources/demo/DemoData.php' => 'DemoData.php',
    'resources/demo/layout.php' => 'layout.php',
    'resources/demo/content.php' => 'content.php',
    'resources/demo/manage.php' => 'manage.php',
    'resources/demo/index.php' => 'public/index.php',
    'resources/demo/htaccess.txt' => 'public/.htaccess',
    'resources/demo/demo.js' => 'public/assets/demo.js',
    'resources/icons.php' => 'icons.php',
    'public/assets/app.css' => 'public/assets/app.css',
    'public/assets/vendor/bootstrap.min.css' => 'public/assets/vendor/bootstrap.min.css',
    'public/assets/vendor/bootstrap.bundle.min.js' => 'public/assets/vendor/bootstrap.bundle.min.js',
    'public/assets/vendor/bootstrap-LICENSE.txt' => 'public/assets/vendor/bootstrap-LICENSE.txt',
    'LICENSE' => 'LICENSE', 'NOTICE' => 'NOTICE',
];
foreach (['de', 'en', 'es', 'fr'] as $lang) { $files['lang/' . $lang . '.php'] = 'lang/' . $lang . '.php'; }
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
echo demoText('Demo bundle built (disabled): ', 'Demo-Paket gebaut (deaktiviert): ') . $destination . "\n";
echo demoText('Web document root: ', 'Dokumentenverzeichnis: ') . $destination . "/public\n";
echo 'php ' . escapeshellarg($destination . '/manage.php') . " on\n";
