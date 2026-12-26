<?php
declare(strict_types=1);

/**
 * Paketprofil für Debian und Ubuntu, Layout der Quelle von Ondřej Surý.
 * Dort liegen alle PHP-Versionen parallel unter /etc/php/<version>/.
 *
 * Platzhalter: {v} = Version wie "8.3", {ext} = Name der Erweiterung.
 */
return [
    'label' => 'Debian / Ubuntu (ondrej)',
    'package_manager' => 'apt',

    // Paketnamen
    'fpm_package' => 'php{v}-fpm',
    'cli_package' => 'php{v}-cli',
    'extension_package' => 'php{v}-{ext}',

    // Dienst und Pfade
    'fpm_service' => 'php{v}-fpm',
    'cli_binary' => '/usr/bin/php{v}',
    'fpm_binary' => '/usr/sbin/php-fpm{v}',
    'config_dir' => '/etc/php/{v}',
    'fpm_conf_dir' => '/etc/php/{v}/fpm/conf.d',
    'cli_conf_dir' => '/etc/php/{v}/cli/conf.d',
    'mods_dir' => '/etc/php/{v}/mods-available',

    // Zum Auffinden installierter Versionen
    'version_glob' => '/etc/php/*',
    'version_pattern' => '/^\d+\.\d+$/',

    // Zum Auffinden installierbarer Versionen. Gefragt wird nach dem
    // FPM-Paket: eine Version ohne FPM nützt einem Hosting-Panel nichts,
    // und so bleibt alles draußen, was nur eine Erweiterung oder ein
    // Hilfspaket ist. Die Abfrage liest den Paketindex und braucht kein
    // root; installiert wird davon nichts.
    'available_command' => 'apt-cache search --names-only \'^php[0-9]+\\.[0-9]+-fpm$\'',
    'available_pattern' => '/^php(\d+\.\d+)-fpm\s/m',

    // Erweiterungen, die schon im Kernpaket stecken und nicht einzeln installiert werden
    'builtin' => ['core', 'standard', 'pcre', 'spl', 'json', 'date', 'filter', 'hash', 'session',
        'ctype', 'tokenizer', 'fileinfo', 'openssl', 'posix', 'pcntl', 'readline'],
];
