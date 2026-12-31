<?php
declare(strict_types=1);

/** Ausschließlich erfundene Beispieldaten. Keine Verbindung zu Panel, Server oder Dateisystem. */
final class DemoData
{
    public static function sites(): array
    {
        return [
            1 => ['name' => 'Studio Nord', 'domain' => 'studio-nord.example', 'php' => '8.4', 'ssl' => true, 'disk' => '1.2 GB', 'traffic' => '8.4 GB', 'used' => 12, 'db' => 2, 'access' => 2, 'type' => 'WordPress'],
            2 => ['name' => 'Cloud Shop', 'domain' => 'cloud-shop.example', 'php' => '8.3', 'ssl' => true, 'disk' => '3.7 GB', 'traffic' => '24.6 GB', 'used' => 37, 'db' => 1, 'access' => 2, 'type' => 'PHP / MariaDB'],
            3 => ['name' => 'Portfolio', 'domain' => 'portfolio.example', 'php' => '8.4', 'ssl' => false, 'disk' => '180 MB', 'traffic' => '1.1 GB', 'used' => 2, 'db' => 0, 'access' => 1, 'type' => 'Static HTML'],
        ];
    }

    /** Slug => Gruppe, Symbol, Sprachschlüssel, Detail. */
    public static function sections(): array
    {
        return [
            'files' => ['files', 'files', 'tile.file_manager', 'demo.file_count'],
            'databases' => ['files', 'database', 'tile.databases', 'demo.database_info'],
            'access' => ['files', 'credentials', 'tile.connection_info', 'demo.access_info'],
            'backups' => ['files', 'download', 'tile.backups', 'demo.backup_info'],
            'usage' => ['files', 'activity', 'tile.usage', 'demo.usage_info'],
            'analytics' => ['files', 'activity', 'demo.analytics', 'demo.analytics_info'],
            'git' => ['dev', 'git', 'tile.git', 'demo.git_info'],
            'php' => ['dev', 'php', 'tile.php', 'demo.php_info'],
            'cron' => ['dev', 'clock', 'tile.cron', 'demo.cron_info'],
            'logs' => ['dev', 'logs', 'tile.logs', 'tile.logs_note'],
            'wordpress' => ['dev', 'wordpress', 'tile.wordpress', 'demo.wp_info'],
            'composer' => ['dev', 'composer', 'tile.composer', 'demo.composer_info'],
            'python' => ['dev', 'python', 'tile.python', 'demo.install_package'],
            'nodejs' => ['dev', 'nodejs', 'tile.nodejs', 'demo.git_deploy'],
            'docker' => ['dev', 'stack', 'tile.docker', 'demo.container_info'],
            'phpapp' => ['dev', 'php', 'tile.phpapp', 'demo.git_deploy'],
            'terminal' => ['dev', 'ssh', 'website.tab_terminal', 'demo.terminal_info'],
            'ssl' => ['security', 'ssl', 'tile.ssl', 'demo.ssl_info'],
            'protected' => ['security', 'protected', 'tile.protected_dirs', 'demo.protected_info'],
            'malware' => ['security', 'bug', 'tile.malware', 'demo.malware_info'],
            'routing' => ['security', 'link', 'demo.routing', 'demo.routing_info'],
            'settings' => ['admin', 'settings', 'website.tab_settings', 'demo.settings_info'],
            'webserver' => ['admin', 'server', 'tile.vhost', 'demo.vhost_info'],
        ];
    }

    /** Feste, nicht ausführbare Inhalte jeder Demo-Unterseite. Tabellen und Formulare sind reine Vorschau. */
    public static function section(array $site, string $tab): array
    {
        $domain = $site['domain'];
        $slug = str_replace(['-', '.example'], ['_', ''], $domain);
        $date = '2026-12-30 03:00';
        return match ($tab) {
            'files' => self::table(['demo.name', 'demo.type', 'demo.size', 'demo.modified'], [
                ['assets/', t('demo.folder'), '—', $date], ['uploads/', t('demo.folder'), '—', $date],
                ['index.php', 'PHP', '4.2 KB', $date], ['style.css', 'CSS', '18 KB', $date], ['robots.txt', 'TXT', '64 B', $date],
            ], ['demo.new_folder', 'demo.upload', 'common.delete'], [['demo.name', 'new-folder']], t('demo.file_preview'), "<?php\n// Demo content only\necho 'Hello from Sernuvio!';\n"),
            'databases' => self::table(['demo.name', 'demo.type', 'demo.user', 'demo.size'], array_slice([
                [$slug . '_app', 'MariaDB', $slug . '_user', '128 MB'], [$slug . '_analytics', 'SQLite', '—', '18 MB'],
            ], 0, $site['db']), ['demo.create_database', 'common.delete'], [['demo.name', $slug . '_db'], ['demo.type', 'MariaDB', ['MariaDB', 'MySQL', 'SQLite', 'PostgreSQL']]]),
            'access' => self::table(['demo.type', 'demo.user', 'demo.host', 'demo.port'], array_slice([
                ['SFTP', $slug . '_deploy', '192.0.2.10', '22'], ['FTP', $slug . '_files', '192.0.2.10', '21'],
            ], 0, $site['access']), ['demo.create_access', 'common.delete'], [['demo.user', $slug . '_deploy'], ['demo.type', 'SFTP', ['SFTP', 'FTP', 'SSH']]]),
            'backups' => self::table(['demo.name', 'demo.modified', 'demo.size', 'demo.status'], [
                ['backup-2026-12-30.tar.gz', $date, '420 MB', t('demo.completed')],
                ['backup-2026-12-23.tar.gz', '2026-12-23 03:00', '398 MB', t('demo.completed')],
            ], ['demo.create_backup', 'demo.restore', 'common.delete']),
            'usage' => self::table(['demo.resource', 'demo.used', 'demo.limit'], [
                [t('demo.disk'), $site['disk'], '10 GB'], [t('demo.traffic'), $site['traffic'], '100 GB'], ['CPU', '12%', '100%'], ['RAM', '256 MB', '2 GB'],
            ]),
            'analytics' => self::table(['demo.resource', 'demo.value'], [['Matomo', t('demo.active')], [t('demo.visitors'), '1,284'], [t('demo.pageviews'), '3,791'], [t('demo.bounce'), '38%']], ['demo.open_analytics']),
            'git' => self::table(['demo.resource', 'demo.value'], [[t('demo.repo'), 'https://git.example/' . $slug . '.git'], ['Branch', 'main'], ['Commit', 'a1b2c3d'], [t('demo.status'), t('demo.synced')]], ['demo.git_pull', 'demo.git_deploy'], [['demo.repo', 'https://git.example/' . $slug . '.git'], ['Branch', 'main']]),
            'php' => self::table(['demo.resource', 'demo.value'], [['PHP', $site['php']], ['memory_limit', '256M'], ['upload_max_filesize', '64M'], ['max_execution_time', '60'], ['Extensions', 'pdo, curl, mbstring, gd, sodium']], ['common.save'], [['PHP', $site['php'], ['8.2', '8.3', '8.4', '8.5']], ['memory_limit', '256M'], ['upload_max_filesize', '64M']]),
            'cron' => self::table(['demo.name', 'demo.schedule', 'demo.command', 'demo.status'], [[t('demo.cleanup'), '0 3 * * *', 'php cleanup.php', t('demo.active')], [t('demo.sync'), '*/15 * * * *', 'php sync.php', t('demo.active')]], ['demo.create_task', 'demo.run_now', 'common.delete'], [['demo.name', 'Cleanup'], ['demo.schedule', '0 3 * * *'], ['demo.command', 'php cleanup.php']]),
            'logs' => self::table(['demo.modified', 'demo.type', 'demo.message'], [
                ['2026-12-31 10:15:32', '200', 'GET /index.php'], ['2026-12-31 10:15:34', '200', 'GET /style.css'], ['2026-12-31 10:16:01', '404', 'GET /favicon.ico'],
            ], ['demo.clear_log']),
            'wordpress' => self::table(['demo.resource', 'demo.value'], [['WordPress', '6.x'], ['PHP', $site['php']], [t('demo.updates'), '2'], [t('demo.status'), t('demo.active')]], ['demo.check_updates', 'demo.install_updates']),
            'composer' => self::table(['demo.name', 'demo.version'], [['psr/log', '3.0.2'], ['monolog/monolog', '3.9.0'], ['symfony/console', '7.3.0']], ['demo.install_package', 'demo.install_updates'], [['demo.name', 'vendor/package']]),
            'python' => self::table(['demo.name', 'demo.version'], [['Python', '3.13'], ['Django', '5.2'], ['requests', '2.32']], ['demo.install_package', 'demo.install_updates'], [['demo.name', 'example-package']]),
            'nodejs' => self::table(['demo.resource', 'demo.value'], [['Node.js', '22 LTS'], ['npm', '10.x'], ['Port', '3000'], [t('demo.status'), t('demo.running')]], ['demo.start', 'demo.stop', 'demo.install_package']),
            'docker' => self::table(['demo.name', 'demo.type', 'demo.status'], [['redis-cache', 'redis:7', t('demo.running')], ['demo-app', 'nginx:stable', t('demo.running')]], ['demo.new_container', 'demo.start', 'demo.stop'], [['demo.name', 'demo-container'], ['demo.type', 'nginx:stable']]),
            'phpapp' => self::table(['demo.resource', 'demo.value'], [['Laravel', '12.x'], ['PHP', $site['php']], [t('demo.path'), 'public/'], [t('demo.status'), t('demo.active')]], ['demo.git_deploy', 'demo.clear_cache']),
            'terminal' => self::table(['demo.resource', 'demo.value'], [[t('demo.user'), 'demo-user'], [t('demo.host'), '192.0.2.10']], [], [], t('demo.terminal_info'), "demo-user@hosting-01:~$ ls\nhttpdocs  logs  backups\ndemo-user@hosting-01:~$\n"),
            'ssl' => self::table(['demo.resource', 'demo.value'], [[t('cert.title'), t('cert.state_valid')], [t('cert.covers'), $domain], [t('cert.valid_until'), '2027-03-30'], [t('cert.issuer'), "Let's Encrypt"], ['HTTPS', t($site['ssl'] ? 'cert.https_on' : 'cert.https_off')]], [$site['ssl'] ? 'cert.renew_now' : 'cert.activate', 'cert.request', 'autossl.turn_on']),
            'protected' => self::table(['demo.path', 'demo.user', 'demo.status'], [['/admin', 'demo-admin', t('demo.active')]], ['demo.protect_directory', 'common.delete'], [['demo.path', '/private'], ['demo.user', 'demo-user']]),
            'malware' => self::table(['demo.resource', 'demo.value'], [[t('demo.last_scan'), $date], [t('demo.scanned'), '1,432'], [t('demo.findings'), '0']], ['demo.scan_now']),
            'routing' => self::table(['demo.path', 'demo.target', 'demo.type'], [['/old', '/new', '301'], ['/help', '/support', '302']], ['demo.new_redirect', 'common.delete'], [['demo.path', '/old'], ['demo.target', '/new'], ['demo.type', '301', ['301', '302']]]),
            'settings' => self::table(['demo.resource', 'demo.value'], [[t('demo.domain'), $domain], [t('demo.path'), '/var/www/vhosts/' . $domain . '/httpdocs'], ['PHP', $site['php']], [t('demo.status'), t('demo.active')]], ['common.save', 'common.delete'], [['demo.name', $site['name']], ['demo.domain', $domain], ['PHP', $site['php'], ['8.2', '8.3', '8.4', '8.5']]]),
            'webserver' => self::table(['demo.resource', 'demo.value'], [['Webserver', 'nginx'], [t('demo.status'), t('demo.active')], [t('demo.domain'), $domain]], ['demo.apply_config'], [], t('demo.config_preview'), "server {\n    listen 80;\n    server_name {$domain};\n    root /var/www/vhosts/{$domain}/httpdocs;\n}\n"),
            default => [],
        };
    }

    public static function pages(): array
    {
        return [
            '/dns' => ['hosting', 'link', 'nav.dns'], '/mail' => ['hosting', 'key', 'nav.mail'],
            '/games' => ['hosting', 'stack', 'nav.games'], '/vms' => ['hosting', 'server', 'nav.vms'],
            '/customers' => ['hosting', 'users', 'nav.customers'], '/billing' => ['hosting', 'billing', 'nav.billing'],
            '/servers' => ['admin', 'database', 'nav.servers'], '/security-audit' => ['admin', 'shield', 'nav.security'],
            '/users' => ['admin', 'users', 'nav.users'], '/settings' => ['admin', 'settings', 'nav.settings'],
        ];
    }

    public static function page(string $path): array
    {
        return match ($path) {
            '/dns' => self::table(['demo.domain', 'demo.name', 'demo.type', 'demo.value', 'TTL'], [
                ['studio-nord.example', '@', 'A', '192.0.2.10', '3600'], ['studio-nord.example', 'www', 'CNAME', 'studio-nord.example.', '3600'], ['cloud-shop.example', '@', 'MX', '10 mail.cloud-shop.example.', '3600'], ['portfolio.example', '@', 'AAAA', '2001:db8::10', '3600'],
            ], ['demo.new_record', 'common.delete'], [['demo.domain', 'studio-nord.example'], ['demo.name', 'www'], ['demo.type', 'A', ['A', 'AAAA', 'CNAME', 'MX', 'TXT']], ['demo.value', '192.0.2.10'], ['TTL', '3600']]),
            '/mail' => self::table(['demo.email', 'demo.quota', 'demo.used', 'demo.status'], [['info@studio-nord.example', '2 GB', '384 MB', t('demo.active')], ['support@cloud-shop.example', '5 GB', '1.1 GB', t('demo.active')], ['hello@portfolio.example', '1 GB', '64 MB', t('demo.active')]], ['demo.new_mailbox', 'common.delete'], [['demo.name', 'info'], ['demo.domain', 'studio-nord.example'], ['demo.quota', '2 GB']]),
            '/games' => self::table(['demo.name', 'demo.type', 'demo.host', 'demo.status'], [['Survival', 'Minecraft', '192.0.2.20:25565', t('demo.running')], ['Sandbox', 'Satisfactory', '192.0.2.20:7777', t('demo.stopped')]], ['demo.new_game', 'demo.start', 'demo.stop'], [['demo.name', 'Survival'], ['demo.type', 'Minecraft', ['Minecraft', 'Satisfactory', 'Terraria']]]),
            '/vms' => self::table(['demo.name', 'demo.type', 'RAM', 'demo.status'], [['web-test', 'Debian', '4 GB', t('demo.running')], ['staging', 'Ubuntu', '8 GB', t('demo.stopped')]], ['demo.new_vm', 'demo.start', 'demo.stop'], [['demo.name', 'web-test'], ['demo.type', 'Debian', ['Debian', 'Ubuntu']]]),
            '/customers' => self::table(['demo.name', 'demo.email', 'demo.status'], [['Studio Nord', 'studio@studio-nord.example', t('demo.active')], ['Cloud Shop', 'admin@cloud-shop.example', t('demo.active')]], ['demo.new_customer', 'common.edit'], [['demo.name', 'Example Studio'], ['demo.email', 'user@example.invalid']]),
            '/billing' => self::table(['demo.name', 'demo.customer', 'demo.value', 'demo.status'], [['INV-2026-001', 'Studio Nord', '19.90 €', t('demo.paid')], ['INV-2026-002', 'Cloud Shop', '29.90 €', t('demo.paid')]], ['demo.new_invoice']),
            '/servers' => self::table(['demo.name', 'demo.host', 'CPU', 'RAM', 'demo.status'], [['Hosting 01', '192.0.2.10', '18%', '4.8 / 16 GB', t('demo.online')], ['Hosting 02', '198.51.100.10', '7%', '2.1 / 8 GB', t('demo.online')], ['Game Node', '203.0.113.10', '31%', '8.2 / 32 GB', t('demo.online')]], ['demo.add_server', 'demo.refresh'], [['demo.name', 'Hosting 03'], ['demo.host', '192.0.2.11']]),
            '/security-audit' => self::table(['demo.check', 'demo.status', 'demo.value'], [['Firewall', t('demo.active'), '22, 80, 443'], ['SSH', t('demo.active'), 'Public key'], ['TLS', t('demo.active'), 'TLS 1.3'], ['Updates', t('demo.attention'), '2'], ['Fail2ban', t('demo.active'), 'Running']], ['demo.run_audit']),
            '/users' => self::table(['demo.name', 'demo.email', 'demo.role', 'demo.status'], [['Demo Admin', 'admin@example.invalid', t('role.admin'), t('demo.active')], ['Studio Nord', 'studio@studio-nord.example', t('role.user'), t('demo.active')], ['Cloud Shop', 'admin@cloud-shop.example', t('role.user'), t('demo.active')]], ['demo.new_user', 'common.edit', 'common.delete'], [['demo.name', 'Demo User'], ['demo.email', 'user@example.invalid'], ['demo.role', t('role.user'), [t('role.user'), t('role.admin')]]]),
            '/settings' => self::table(['demo.resource', 'demo.value'], [[t('demo.panel_name'), 'Sernuvio'], [t('demo.mode'), t('demo.active')], [t('nav.language'), languageName()], ['Webserver', 'nginx'], ['PHP', '8.4'], ['Database', 'SQLite'], ['Matomo', t('demo.active')]], ['common.save', 'demo.check_updates'], [[t('demo.panel_name'), 'Sernuvio'], ['PHP', '8.4', ['8.3', '8.4', '8.5']]]),
            default => [],
        };
    }

    private static function table(array $columns, array $rows, array $actions = [], array $fields = [], string $previewTitle = '', string $preview = ''): array
    {
        return compact('columns', 'rows', 'actions', 'fields', 'previewTitle', 'preview');
    }
}
