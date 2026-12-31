<?php
declare(strict_types=1);

// This file is installed outside the document root and usable only from CLI.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/DemoPanel.php';
$action = $argv[1] ?? 'status';
$marker = __DIR__ . '/.demo-enabled';
$de = str_starts_with(getenv('SERNUVIO_LANG') ?: 'en', 'de');
function msg(string $en, string $deText): string { global $de; return $de ? $deText : $en; }
if (!in_array($action, ['on', 'off', 'status'], true) || count($argv) > 2 || !is_file(__DIR__ . '/public/index.php')) {
    fwrite(STDERR, msg('Usage: php manage.php on|off|status (in the demo bundle)', 'Aufruf: php manage.php on|off|status (im Demo-Paket)') . "\n");
    exit(2);
}
if ($action === 'on' && !DemoPanel::enabled(__DIR__)) {
    // Never follow a symlink or overwrite an unrelated file. x creates exclusively.
    $handle = @fopen($marker, 'x');
    if ($handle === false) { fwrite(STDERR, msg('Cannot enable demo.', 'Demo kann nicht aktiviert werden.') . "\n"); exit(1); }
    fwrite($handle, "enabled\n");
    fclose($handle);
    chmod($marker, 0644);
} elseif ($action === 'off' && (is_file($marker) || is_link($marker))) {
    if (!unlink($marker)) { fwrite(STDERR, msg('Cannot disable demo.', 'Demo kann nicht deaktiviert werden.') . "\n"); exit(1); }
}
echo DemoPanel::enabled(__DIR__) ? msg('Demo enabled.', 'Demo aktiviert.') : msg('Demo disabled.', 'Demo deaktiviert.');
echo "\n";
