<?php
declare(strict_types=1);

// Sernuvio configuration for the panel mount. Other phpMyAdmin installs ignore it.
use Sernuvio\Core\App;
use Sernuvio\Core\PhpMyAdmin;

if (!class_exists(PhpMyAdmin::class, false) || ($panelDatabase = PhpMyAdmin::settings()) === null) {
    return;
}

$cfg['blowfish_secret'] = hash_hmac('sha256', 'Sernuvio phpMyAdmin', (string) App::config('secret'), true);
$cfg['TempDir'] = App::root() . '/storage/phpmyadmin';
$cfg['AllowArbitraryServer'] = false;
$cfg['ServerDefault'] = 1;
$cfg['CookieSameSite'] = 'Strict';
$cfg['UploadDir'] = '';
$cfg['SaveDir'] = '';
$cfg['Servers'] = [1 => [
    'auth_type' => 'signon',
    'host' => $panelDatabase['host'],
    'port' => (string) $panelDatabase['port'],
    'only_db' => str_replace('_', '\\_', $panelDatabase['name']),
    'SignonScript' => App::root() . '/resources/phpmyadmin/signon.php',
    'SignonURL' => $panelDatabase['close'],
    'LogoutURL' => $panelDatabase['close'],
    'AllowNoPassword' => false,
]];
