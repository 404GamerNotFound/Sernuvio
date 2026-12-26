<?php
declare(strict_types=1);

/**
 * Paketprofil für RHEL, AlmaLinux und Rocky Linux mit den Remi-Paketen.
 * Dort heißt PHP 8.3 im Paketnamen "php83" und liegt unter /etc/opt/remi/php83/.
 *
 * Platzhalter: {v} = Version wie "8.3", {vs} = Kurzform wie "83",
 *              {ext} = Name der Erweiterung.
 */
return [
    'label' => 'RHEL / AlmaLinux / Rocky (Remi)',
    'package_manager' => 'dnf',

    'fpm_package' => 'php{vs}-php-fpm',
    'cli_package' => 'php{vs}-php-cli',
    'extension_package' => 'php{vs}-php-{ext}',

    'fpm_service' => 'php{vs}-php-fpm',
    'cli_binary' => '/usr/bin/php{vs}',
    'fpm_binary' => '/opt/remi/php{vs}/root/usr/sbin/php-fpm',
    'config_dir' => '/etc/opt/remi/php{vs}',
    'fpm_conf_dir' => '/etc/opt/remi/php{vs}/php.d',
    'cli_conf_dir' => '/etc/opt/remi/php{vs}/php.d',
    'mods_dir' => '/etc/opt/remi/php{vs}/php.d',

    'version_glob' => '/etc/opt/remi/php*',
    'version_pattern' => '/^php(\d)(\d+)$/',

    // Zum Auffinden installierbarer Versionen. Remi schreibt die Version
    // ohne Punkt in den Paketnamen, deshalb fängt das Muster beide Stellen
    // einzeln ein. Die Abfrage liest nur den Paketindex.
    'available_command' => 'dnf --quiet repoquery --queryformat \'%{name}\\n\' \'php*-php-fpm\'',
    'available_pattern' => '/^php(\d)(\d+)-php-fpm$/m',

    'builtin' => ['core', 'standard', 'pcre', 'spl', 'json', 'date', 'filter', 'hash', 'session',
        'ctype', 'tokenizer', 'fileinfo', 'openssl', 'posix', 'pcntl', 'readline'],
];
