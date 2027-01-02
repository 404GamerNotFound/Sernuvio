<?php
declare(strict_types=1);

/**
 * Stellen im Panel, die beim Bauen der Demo einen Server, ein Netz oder ein Programm bräuchten. Der Bau
 * setzt die Zeile an den Anfang der Methode, in einer Wegwerfkopie des Quelltextes. Fehlt eine Methode
 * nach einer Änderung am Panel, bricht der Bau ab und nennt sie: dann hier nachziehen.
 */
return [
    'Core/App.php' => ['phpCli' => "return '/usr/bin/php';"],
    'Core/View.php' => ['render' => '$data = \demo_overlay($template, $data);'],
    'Core/ProcessRunner.php' => ['run' => 'return \demo_process($args, $env, $stdin);'],
    'Core/PterodactylClient.php' => ['request' => 'return \demo_ptero_body($method, $path, $query);'],
    'Core/PowerDns.php' => ['request' => 'return \demo_dns($methode, $pfad);'],
    'Core/SystemMetrics.php' => [
        'processRunning' => 'return true;',
        'instant' => "return ['cpu_percent' => 14.0, 'net_rx' => 1240000, 'net_tx' => 4180000];",
    ],
    'Core/MysqlManager.php' => [
        'check' => 'return null;',
        'overview' => "return array_combine(\$names, array_map(static fn (string \$n): array => ['exists' => true, 'size' => crc32(\$n) % 180000000 + 9000000, 'bytes' => crc32(\$n) % 180000000 + 9000000, 'tables' => crc32(\$n) % 40 + 12, 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'], \$names));",
        'grantsFor' => "return ['GRANT USAGE ON *.* TO `' . \$fullUser . '`@`localhost`', 'GRANT ALL PRIVILEGES ON `sv_cafe_wp`.* TO `' . \$fullUser . '`@`localhost`'];",
    ],
    'Core/BackupManager.php' => [
        'problem' => "return '';",
        'archiveIndex' => "return ['files_dir' => 'httpdocs', 'databases' => ['sv_cafe_wp'], 'entries' => ['index.php']];",
    ],
    'Core/VmSupport.php' => ['check' => "return ['level' => self::FULL, 'reason' => ''];"],
    'Core/Terminal.php' => ['available' => 'return true;'],
    'Core/PackageJobs.php' => ['installed' => 'return true;', 'binary' => "return '/usr/bin/php';"],
    'Core/FtpAccounts.php' => [
        'ready' => 'return true;',
    ],
    'Core/SiteIsolation.php' => ['available' => 'return true;'],
    'Core/PageCache.php' => ['available' => 'return true;'],
    'Core/AcmeCheck.php' => ['rootAllowed' => 'return true;'],
    'Core/Hosting.php' => ['fpmAvailable' => 'return true;'],
    'Core/PhpManager.php' => [
        'installedVersions' => "return ['8.3', '8.4', '8.5'];",
        'availableVersions' => "return ['8.2', '8.3', '8.4', '8.5'];",
    ],
    'Core/WebsiteCopy.php' => ['available' => "return !str_contains(\$site['document_root'], 'jails');"],
    'Core/MailManager.php' => ['dkimDnsStatus' => "return 'verified';"],
    'Core/Dnssec.php' => ['state' => "return \$hier === [] ? 'off' : 'ok';"],
    'Core/DnsSecondary.php' => ['check' => "return array_map(static fn (array \$e): array => \$e + ['state' => 'ok'], self::all());"],
    'Core/ClusterOverview.php' => ['servers' => 'return \demo_servers();'],
    'Core/ClusterJoin.php' => [
        'shownPin' => "return 'sha256//' . str_repeat('A', 43) . '=';",
        'check' => "return [['step' => 'vpn', 'state' => 'ok', 'text' => t('cluster_join.vpn_ok', ['address' => '10.80.0.' . (\$id + 1)])], ['step' => 'panel', 'state' => 'ok', 'text' => t('cluster_join.panel_ok')],
            ['step' => 'orders', 'state' => 'ok', 'text' => t('cluster_join.orders_ok', ['version' => Version::NUMBER])], ['step' => 'sync', 'state' => 'ok', 'text' => t('cluster_join.sync_ok')]];",
    ],
    'Core/Analytics.php' => ['available' => 'return true;', 'ssoAvailable' => 'return true;'],
    'Core/GitManager.php' => ['behind' => 'return 0;'],
];
