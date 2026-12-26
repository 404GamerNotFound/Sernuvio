<?php
declare(strict_types=1);

// Runs in the same FPM pool as the website, outside every document root.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
set_time_limit(160);

$data = json_decode((string) file_get_contents('php://input'), true);
if (PHP_SAPI !== 'fpm-fcgi' || !is_array($data) || !hash_equals('__SERNUVIO_INSTALL_TOKEN__', (string) ($data['token'] ?? ''))) {
    http_response_code(403);
    exit;
}

$root = __DIR__ . '/site';
chdir($root);
$level = ob_get_level();
ob_start();

try {
    if ($data['cms'] === 'wordpress') {
        if (!extension_loaded('mysqli')) {
            throw new RuntimeException('php');
        }

        define('WP_INSTALLING', true);
        require $root . '/wp-load.php';
        require $root . '/wp-admin/includes/upgrade.php';
        // Mail transport should not delay the installer or send the first password.
        add_filter('pre_wp_mail', '__return_true');
        $account = wp_install($data['name'], $data['username'], $data['email'], true, '', $data['password']);
        if (empty($account['user_id']) || !is_blog_installed()) {
            throw new RuntimeException('setup');
        }
    } elseif ($data['cms'] === 'drupal') {
        foreach (['pdo_mysql', 'dom', 'gd', 'mbstring', 'xml', 'simplexml'] as $extension) {
            if (!extension_loaded($extension)) {
                throw new RuntimeException('php');
            }
        }

        define('MAINTENANCE_MODE', 'install');
        $loader = require $root . '/autoload.php';
        require $root . '/core/includes/install.core.inc';
        install_drupal($loader, [
            'parameters' => ['profile' => 'standard', 'langcode' => 'en'],
            'forms' => ['install_configure_form' => [
                'site_name' => $data['name'],
                'site_mail' => $data['email'],
                'account' => [
                    'name' => $data['username'],
                    'mail' => $data['email'],
                    'pass' => ['pass1' => $data['password'], 'pass2' => $data['password']],
                ],
                'date_default_timezone' => 'UTC',
                'enable_update_status_module' => true,
            ]],
        ]);
        if (!\Drupal::config('system.site')->get('uuid')) {
            throw new RuntimeException('setup');
        }
    } elseif (is_file(__DIR__ . '/plugin-install.php')) {
        // CMS eines Plugins: Die Datei liefert eine Funktion, die alles Weitere erledigt
        $install = require __DIR__ . '/plugin-install.php';
        $install($data, $root);
    } else {
        throw new RuntimeException('setup');
    }

    $status = 'installed';
} catch (Throwable $error) {
    $status = $error->getMessage() === 'php' ? 'php' : 'setup';
}

while (ob_get_level() > $level) {
    ob_end_clean();
}
echo $status;
