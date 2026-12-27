<?php
declare(strict_types=1);

use Sernuvio\Plugin\Plugin;

return static function (Plugin $plugin): void {
    $plugin->cms('grav', [
        'name' => 'Grav',
        'license' => 'MIT',
        'url' => 'https://getgrav.org',
        'login' => '/admin',
        'php' => '8.3',
        'database' => false,
        'detect' => 'system/defines.php',
        'install' => 'install.php',
        'release' => static fn (): array => $plugin->githubRelease('getgrav/grav', '/^grav-admin-v[\d.]+\.zip$/') + ['folder' => 'grav-admin'],

        // Grav kennt keine Installation: Konto und Titel sind Dateien
        'configure' => static function (array $data): array {
            $text = static fn (string $wert): string => "'" . str_replace("'", "''", $wert) . "'";

            return [
                'user/accounts/' . strtolower((string) $data['username']) . '.yaml' => 'email: ' . $text($data['email']) . "\n"
                    . 'fullname: ' . $text($data['username']) . "\ntitle: Administrator\nstate: enabled\n"
                    // api: die Admin-Oberfläche seit Grav 2, so legt Grav selbst das erste Konto an. admin: für ältere Erweiterungen
                    . "access:\n  api:\n    super: true\n  admin:\n    login: true\n    super: true\n  site:\n    login: true\n"
                    . 'hashed_password: ' . $text(password_hash((string) $data['password'], PASSWORD_DEFAULT)) . "\n",
                'user/config/site.yaml' => 'title: ' . $text($data['name']) . "\nauthor:\n  name: " . $text($data['username'])
                    . "\n  email: " . $text($data['email']) . "\n",
            ];
        },

        // Konten, Einstellungen und Protokolle liegen im Webverzeichnis. Nach der nginx-Vorlage von Grav 2.2
        'deny' => ['cache', 'bin', 'logs', 'backup', 'tmp', 'webserver-configs', 'user/config', 'user/env', 'now.json',
            'LICENSE.txt', 'composer.lock', 'composer.json', 'CHANGELOG.md', 'CODE_OF_CONDUCT.md', 'CONTRIBUTING.md', 'README.md', 'SECURITY.md'],
        'deny_in' => ['system', 'vendor', 'user', 'images', 'assets'],
        'deny_ext' => ['txt', 'md', 'json', 'yaml', 'yml', 'lock', 'log', 'csv', 'bak', 'db', 'sqlite', 'sqlite3', 'php', 'php2', 'php3', 'php4', 'php5',
            'php7', 'php8', 'phar', 'phtml', 'pht', 'phtm', 'phps', 'pl', 'py', 'cgi', 'twig', 'sh', 'bat'],
    ]);
};
