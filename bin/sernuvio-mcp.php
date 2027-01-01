#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * MCP-Server für Sernuvio (Model Context Protocol, Transport stdio).
 *
 * Läuft auf dem Rechner, auf dem der KI-Assistent läuft (etwa Claude Desktop),
 * nicht auf dem Server. Er spricht nur die REST-API (/api/v1) einer
 * Sernuvio-Installation an — mit einem API-Schlüssel von der Kontoseite.
 * Eine Datei, keine Abhängigkeiten außer PHP 8.1 mit json.
 *
 * Umgebung:
 *   SERNUVIO_URL       Adresse des Panels, z. B. https://manage.example.com:8443
 *   SERNUVIO_TOKEN     API-Schlüssel (svt_…); „Nur lesen" genügt für alles außer
 *                      Sicherung starten, Aufgabe starten und Git holen
 *   SERNUVIO_CA_FILE   optional: Zertifikat (PEM), dem vertraut wird — für das
 *                      selbst ausgestellte Zertifikat, das install.sh anlegt
 *   SERNUVIO_INSECURE  optional, 1: Zertifikat gar nicht prüfen. Nur im eigenen
 *                      Netz; jeder dazwischen könnte den Schlüssel mitlesen.
 *
 * Anleitung: docs/api.md. Das Protokoll: JSON-RPC 2.0, eine Nachricht je Zeile
 * auf stdin/stdout; Meldungen für Menschen gehen nach stderr.
 */

const SERVER_NAME = 'sernuvio';
const SERVER_VERSION = '1.0.0';
const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

/**
 * Die Werkzeuge: Name => [Beschreibung, Eigenschaften, Pflichtfelder, Methode, Pfad, schreibend].
 * Im Pfad werden {name} durch Argumente ersetzt.
 *
 * @return array<string, array{0: string, 1: array<string, mixed>, 2: list<string>, 3: string, 4: string, 5: bool}>
 */
function tools(): array
{
    $site = ['website_id' => ['type' => 'integer', 'description' => 'ID of the website (see list_websites)']];

    return [
        'whoami' => ['Show the Sernuvio account this key acts as, its role and the key\'s permissions.', [], [], 'GET', '/me', false],
        'list_websites' => ['List all websites the account can see: id, domain, status, PHP version, HTTPS, hosting server.', [], [], 'GET', '/websites', false],
        'get_website' => ['Show one website.', $site, ['website_id'], 'GET', '/websites/{website_id}', false],
        'list_databases' => ['List the databases of a website.', $site, ['website_id'], 'GET', '/websites/{website_id}/databases', false],
        'list_files' => ['List a folder of a website\'s document root.', $site + [
            'path' => ['type' => 'string', 'description' => 'Folder relative to the document root (default: the root itself)'],
        ], ['website_id'], 'GET', '/websites/{website_id}/files', false],
        'read_file' => ['Read a text file of a website (UTF-8). Returns the content and a hash for write_file.', $site + [
            'path' => ['type' => 'string', 'description' => 'File relative to the document root'],
        ], ['website_id', 'path'], 'GET', '/websites/{website_id}/files/content', false],
        'write_file' => ['Overwrite an existing text file of a website. Pass the hash from read_file so that changes made in the meantime are not lost.', $site + [
            'path' => ['type' => 'string', 'description' => 'File relative to the document root'],
            'content' => ['type' => 'string', 'description' => 'Complete new content'],
            'hash' => ['type' => 'string', 'description' => 'hash returned by read_file'],
        ], ['website_id', 'path', 'content', 'hash'], 'POST', '/websites/{website_id}/files/content', true],
        'change_files' => ['Create, rename or delete a file or folder of a website. Deleting a folder removes everything in it and cannot be undone.', $site + [
            'action' => ['type' => 'string', 'enum' => ['create-file', 'create-directory', 'rename', 'delete', 'unzip'], 'description' => 'What to do; unzip extracts a ZIP archive into its own folder'],
            'path' => ['type' => 'string', 'description' => 'create: the parent folder (empty for the root); rename, delete: the item itself'],
            'name' => ['type' => 'string', 'description' => 'New name (create, rename)'],
        ], ['website_id', 'action', 'path'], 'POST', '/websites/{website_id}/files', true],
        'get_page_cache' => ['Show the page cache of a website and whether it is available.', $site, ['website_id'], 'GET', '/websites/{website_id}/cache', false],
        'set_page_cache' => ['Turn the page cache of a website on or off.', $site + [
            'enabled' => ['type' => 'boolean', 'description' => 'Cache on or off'],
            'minutes' => ['type' => 'integer', 'description' => 'How long pages stay valid'],
        ], ['website_id', 'enabled'], 'POST', '/websites/{website_id}/cache', true],
        'purge_page_cache' => ['Empty the page cache of a website.', $site, ['website_id'], 'POST', '/websites/{website_id}/cache/purge', true],
        'list_backups' => ['List the backups of a website, the schedule and whether a backup is running.', $site, ['website_id'], 'GET', '/websites/{website_id}/backups', false],
        'create_backup' => ['Start a backup of a website in the background. Check progress with list_backups.', $site + [
            'files' => ['type' => 'boolean', 'description' => 'Include the files (default true)'],
            'databases' => ['type' => 'boolean', 'description' => 'Include the databases (default true)'],
        ], ['website_id'], 'POST', '/websites/{website_id}/backups', true],
        'restore_backup' => ['Restore a backup of a website in the background (overwrites current files and/or databases). clean empties the document root first.', $site + [
            'backup_id' => ['type' => 'integer', 'description' => 'ID of the backup (see list_backups)'],
            'files' => ['type' => 'boolean', 'description' => 'Restore the files (default true)'],
            'databases' => ['type' => 'boolean', 'description' => 'Restore the databases (default true)'],
            'clean' => ['type' => 'boolean', 'description' => 'Empty the document root before restoring files (default false)'],
        ], ['website_id', 'backup_id'], 'POST', '/websites/{website_id}/backups/{backup_id}/restore', true],
        'get_certificate' => ['Show the TLS certificate of a website: state, names, expiry and whether HTTPS is on.', $site, ['website_id'], 'GET', '/websites/{website_id}/certificate', false],
        'renew_certificate' => ['Renew the existing Let\'s Encrypt certificate of a website in the background. Requesting a first certificate stays in the panel.', $site, ['website_id'], 'POST', '/websites/{website_id}/certificate/renew', true],
        'list_cron_tasks' => ['List the scheduled tasks of a website with their last run.', $site, ['website_id'], 'GET', '/websites/{website_id}/cron', false],
        'run_cron_task' => ['Run a scheduled task of a website now.', $site + [
            'task_id' => ['type' => 'integer', 'description' => 'ID of the task (see list_cron_tasks)'],
        ], ['website_id', 'task_id'], 'POST', '/websites/{website_id}/cron/{task_id}/run', true],
        'toggle_cron_task' => ['Pause or resume a scheduled task of a website (switches enabled on/off).', $site + [
            'task_id' => ['type' => 'integer', 'description' => 'ID of the task (see list_cron_tasks)'],
        ], ['website_id', 'task_id'], 'POST', '/websites/{website_id}/cron/{task_id}/toggle', true],
        'get_git_status' => ['Show the Git connection of a website: repository, branch, deployed commit, commits behind.', $site, ['website_id'], 'GET', '/websites/{website_id}/git', false],
        'git_pull' => ['Pull the Git repository of a website and deploy it (clones on first use).', $site, ['website_id'], 'POST', '/websites/{website_id}/git/pull', true],
        'list_vms' => ['List the virtual machines and containers the account manages: size, status, ports, snapshots, running task.', [], [], 'GET', '/vms', false],
        'control_vm' => ['Start, shut down or restart a virtual machine. Runs in the background; check with list_vms.', [
            'vm_id' => ['type' => 'integer', 'description' => 'ID from list_vms'],
            'action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart'], 'description' => 'What to do'],
        ], ['vm_id', 'action'], 'POST', '/vms/{vm_id}/{action}', true],
        'list_steam_servers' => ['List the game servers installed with SteamCMD (administrators): game, status, address, memory, running task.', [], [], 'GET', '/steam', false],
        'get_steam_log' => ['Show the last output of a Steam game server.', ['server_id' => ['type' => 'integer', 'description' => 'ID from list_steam_servers']], ['server_id'], 'GET', '/steam/{server_id}/log', false],
        'control_steam_server' => ['Start, stop, restart or update a Steam game server. An update stops the game meanwhile and may take a while; check with list_steam_servers.', [
            'server_id' => ['type' => 'integer', 'description' => 'ID from list_steam_servers'],
            'action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart', 'update'], 'description' => 'What to do'],
        ], ['server_id', 'action'], 'POST', '/steam/{server_id}/{action}', true],
        'list_plans' => ['List the hosting plans with their limits (administrators and resellers).', [], [], 'GET', '/plans', false],
        'list_customers' => ['List the customers with plan and suspension (administrators: all, resellers: their own).', [], [], 'GET', '/customers', false],
        'get_customer' => ['Show a customer: plan, usage against the limits, websites.', ['customer_id' => ['type' => 'integer', 'description' => 'ID from list_customers']], ['customer_id'], 'GET', '/customers/{customer_id}', false],
        'suspend_customer' => ['Suspend or unsuspend a customer. Suspending stops the websites and blocks every sign-in; nothing is deleted.', [
            'customer_id' => ['type' => 'integer', 'description' => 'ID from list_customers'],
            'action' => ['type' => 'string', 'enum' => ['suspend', 'unsuspend'], 'description' => 'What to do'],
            'reason' => ['type' => 'string', 'description' => 'Note for the administrator'],
        ], ['customer_id', 'action'], 'POST', '/customers/{customer_id}/{action}', true],
        'create_website' => ['Create a website for a customer. It is set up on the server right away; "problem" says why if that failed.', [
            'customer_id' => ['type' => 'integer', 'description' => 'Owner, from list_customers'],
            'domain' => ['type' => 'string', 'description' => 'Domain of the website'],
        ], ['customer_id', 'domain'], 'POST', '/websites', true],
        'list_containers' => ['List the Docker containers of the websites (administrators: every container on the server) with state, CPU and memory.', [], [], 'GET', '/containers', false],
        'control_container' => ['Start, stop or restart the Docker container of a website. While it runs, the web server passes all requests to it.', $site + [
            'action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart'], 'description' => 'What to do'],
        ], ['website_id', 'action'], 'POST', '/websites/{website_id}/docker/{action}', true],
        'control_server_container' => ['Start, stop, restart or update a Docker container of the administrator. The number comes from list_containers (key "container-<number>"). An update loads the image again in the background.', [
            'container_id' => ['type' => 'integer', 'description' => 'Number of the container'],
            'action' => ['type' => 'string', 'enum' => ['start', 'stop', 'restart', 'update'], 'description' => 'What to do'],
        ], ['container_id', 'action'], 'POST', '/containers/{container_id}/{action}', true],
        'get_nodejs_app' => ['Show the Node.js application of a website: settings, port and whether it runs (environment variable names only, never their values).', $site, ['website_id'], 'GET', '/websites/{website_id}/nodejs', false],
        'control_nodejs_app' => ['Start, restart or stop the Node.js application of a website. While it runs, the web server passes all requests to it.', $site + [
            'action' => ['type' => 'string', 'enum' => ['start', 'restart', 'stop'], 'description' => 'What to do'],
        ], ['website_id', 'action'], 'POST', '/websites/{website_id}/nodejs/{action}', true],
        'get_robots_txt' => ['Show the robots.txt settings of a website: who serves it (the site or Sernuvio), its content, the noindex header and lint findings.', $site, ['website_id'], 'GET', '/websites/{website_id}/robots', false],
        'set_robots_txt' => ['Change the robots.txt of a website. mode "managed" lets the web server serve the given content; "site" leaves it to the website. noindex adds X-Robots-Tag: noindex, nofollow to every response (for staging).', $site + [
            'mode' => ['type' => 'string', 'enum' => ['managed', 'site'], 'description' => 'Who serves robots.txt'],
            'content' => ['type' => 'string', 'description' => 'Full robots.txt content (for mode managed)'],
            'noindex' => ['type' => 'boolean', 'description' => 'Send X-Robots-Tag: noindex, nofollow'],
        ], ['website_id'], 'POST', '/websites/{website_id}/robots', true],
        'get_maintenance_mode' => ['Show the maintenance mode of a website: on/off and the addresses that keep seeing the real website.', $site, ['website_id'], 'GET', '/websites/{website_id}/maintenance', false],
        'set_maintenance_mode' => ['Switch maintenance mode of a website on or off. While on, every visitor except the listed addresses sees a 503 maintenance page; a first custom 503 page is created automatically if the website has none yet.', $site + [
            'enabled' => ['type' => 'boolean', 'description' => 'Turn maintenance mode on or off'],
            'ips' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses or networks (CIDR) that keep seeing the real website, e.g. ["203.0.113.7", "198.51.100.0/24"]'],
        ], ['website_id'], 'POST', '/websites/{website_id}/maintenance', true],
        'list_wordpress' => ['List all WordPress installations the account manages: version, pending updates, security checks.', [], [], 'GET', '/wordpress', false],
        'get_wordpress' => ['Show WordPress on a website: version, plugins, themes, pending updates, security checks, settings and the running task.', $site, ['website_id'], 'GET', '/websites/{website_id}/wordpress', false],
        'run_wordpress_task' => ['Queue a WordPress task on a website (runs as the website account via WP-CLI). Check progress with get_wordpress.', $site + [
            'action' => ['type' => 'string', 'enum' => ['wp-scan', 'wp-update', 'wp-plugin-activate', 'wp-plugin-deactivate', 'wp-verify', 'wp-maintenance-on', 'wp-maintenance-off', 'wp-harden', 'wp-search-replace', 'wp-rollback', 'wp-plugin-install', 'wp-plugin-delete', 'wp-theme-install', 'wp-theme-activate', 'wp-theme-delete', 'wp-debug-off', 'wp-index-on', 'wp-index-off', 'wp-fix'], 'description' => 'What to do. wp-fix resolves reported checks at once; without "checks" it also deletes inactive plugins and blocks xmlrpc.php'],
            'checks' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For wp-fix: check keys from get_wordpress (empty = everything that can be fixed)'],
            'activate' => ['type' => 'boolean', 'description' => 'For wp-plugin-install: activate right away'],
            'parts' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['core', 'plugins', 'themes']], 'description' => 'For wp-update: what to update'],
            'smart' => ['type' => 'boolean', 'description' => 'For wp-update: restore point and probe, roll back if the site breaks'],
            'slugs' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Plugin or theme slugs from wordpress.org (for wp-update: empty = all)'],
            'from' => ['type' => 'string', 'description' => 'For wp-search-replace: old domain'],
            'to' => ['type' => 'string', 'description' => 'For wp-search-replace: new domain'],
            'snapshot' => ['type' => 'string', 'description' => 'For wp-rollback: restore point name (see get_wordpress)'],
        ], ['website_id', 'action'], 'POST', '/websites/{website_id}/wordpress', true],
        'get_malware_scan' => ['Show the result of the last malware scan of a website.', $site, ['website_id'], 'GET', '/websites/{website_id}/malware', false],
        'start_malware_scan' => ['Start a malware scan of a website in the background (patterns, WordPress checksums, ClamAV if installed).', $site, ['website_id'], 'POST', '/websites/{website_id}/malware', true],
        'security_audit' => ['Run the server-wide security check (administrators): server findings and a traffic light per website.', [], [], 'GET', '/security-audit', false],
        'read_log' => ['Read the last lines of a website log.', $site + [
            'log' => ['type' => 'string', 'enum' => ['access', 'error'], 'description' => 'Which log'],
            'lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'description' => 'Number of lines (default 100)'],
        ], ['website_id', 'log'], 'GET', '/websites/{website_id}/logs/{log}', false],
        'list_dns_zones' => ['List the DNS zones the account may manage.', [], [], 'GET', '/dns/zones', false],
        'get_dns_zone' => ['Show the records of a DNS zone.', [
            'zone' => ['type' => 'string', 'description' => 'Zone name, e.g. example.com'],
        ], ['zone'], 'GET', '/dns/zones/{zone}', false],
        'diagnose_dns' => ['Check the public DNS of a domain: delegation and nameservers, A/AAAA, www, MX, SPF, DKIM, DMARC and CAA, each with ok/info/warn/error.', [
            'domain' => ['type' => 'string', 'description' => 'Domain, e.g. example.com'],
        ], ['domain'], 'GET', '/dns/diagnose/{domain}', false],
        'list_mail_domains' => ['List the mail domains and mailboxes the account can see.', [], [], 'GET', '/mail/domains', false],
        'add_dns_record' => ['Add a record to a DNS zone. An existing record with the same name and type is kept, the value is added.', [
            'zone' => ['type' => 'string', 'description' => 'Zone name (see list_dns_zones)'],
            'type' => ['type' => 'string', 'enum' => ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'NS', 'SRV', 'CAA'], 'description' => 'Record type'],
            'name' => ['type' => 'string', 'description' => 'Name within the zone, @ for the zone itself'],
            'content' => ['type' => 'string', 'description' => 'Value, for MX and SRV including priority'],
            'ttl' => ['type' => 'integer', 'description' => 'Seconds, 60 to 86400 (default 3600)'],
        ], ['zone', 'type', 'name', 'content'], 'POST', '/dns/zones/{zone}/records', true],
        'update_dns_record' => ['Replace one value in a DNS zone. type, name and content exactly as in get_dns_zone. The TTL applies to all values of this name and type.', [
            'zone' => ['type' => 'string', 'description' => 'Zone name (see list_dns_zones)'],
            'type' => ['type' => 'string', 'description' => 'Record type'],
            'name' => ['type' => 'string', 'description' => 'Full name with trailing dot'],
            'content' => ['type' => 'string', 'description' => 'Current value'],
            'new_content' => ['type' => 'string', 'description' => 'New value, for MX and SRV including priority'],
            'ttl' => ['type' => 'integer', 'description' => 'Seconds, 60 to 86400 (default 3600)'],
        ], ['zone', 'type', 'name', 'content', 'new_content'], 'POST', '/dns/zones/{zone}/records/update', true],
        'delete_dns_record' => ['Delete one value from a DNS zone. type, name and content exactly as in get_dns_zone.', [
            'zone' => ['type' => 'string', 'description' => 'Zone name (see list_dns_zones)'],
            'type' => ['type' => 'string', 'description' => 'Record type'],
            'name' => ['type' => 'string', 'description' => 'Full name with trailing dot'],
            'content' => ['type' => 'string', 'description' => 'Value to delete'],
        ], ['zone', 'type', 'name', 'content'], 'POST', '/dns/zones/{zone}/records/delete', true],
        'add_mail_alias' => ['Create a mail alias. Creating mailboxes stays in the panel and the app, so that no password passes through the assistant.', [
            'domain_id' => ['type' => 'integer', 'description' => 'ID of the mail domain (see list_mail_domains)'],
            'local_part' => ['type' => 'string', 'description' => 'Part before the @'],
            'destination' => ['type' => 'string', 'description' => 'Address that receives the mail'],
        ], ['domain_id', 'local_part', 'destination'], 'POST', '/mail/domains/{domain_id}/aliases', true],
        'delete_mail_alias' => ['Delete a mail alias.', [
            'alias_id' => ['type' => 'integer', 'description' => 'ID of the alias (see list_mail_domains)'],
        ], ['alias_id'], 'POST', '/mail/aliases/{alias_id}/delete', true],
        'delete_mailbox' => ['Delete a mailbox. New mail is rejected; stored messages stay on the server.', [
            'mailbox_id' => ['type' => 'integer', 'description' => 'ID of the mailbox (see list_mail_domains)'],
        ], ['mailbox_id'], 'POST', '/mail/mailboxes/{mailbox_id}/delete', true],
        'set_vacation_reply' => ['Turn the automatic reply of a mailbox on or off.', [
            'mailbox_id' => ['type' => 'integer', 'description' => 'ID of the mailbox (see list_mail_domains)'],
            'enabled' => ['type' => 'boolean', 'description' => 'Reply on or off'],
            'subject' => ['type' => 'string', 'description' => 'Subject of the reply'],
            'text' => ['type' => 'string', 'description' => 'Text of the reply'],
        ], ['mailbox_id', 'enabled'], 'POST', '/mail/mailboxes/{mailbox_id}/vacation', true],
        'get_server_updates' => ['Show pending system packages, whether a reboot is needed and the last update job (administrators only).', [], [], 'GET', '/server/updates', false],
        'run_server_update' => ['Look for system updates or install all pending ones in the background (administrators only). Services may restart.', [
            'action' => ['type' => 'string', 'enum' => ['check', 'upgrade'], 'description' => 'check only looks, upgrade installs'],
        ], ['action'], 'POST', '/server/updates/{action}', true],
        'get_server_protection' => ['Show blocked addresses per service and the state of automatic security updates (administrators only).', [], [], 'GET', '/server/protection', false],
        'unban_address' => ['Release an address blocked by Fail2ban (administrators only).', [
            'ip' => ['type' => 'string', 'description' => 'Blocked address (see get_server_protection)'],
        ], ['ip'], 'POST', '/server/protection/unban', true],
        'list_open_ports' => ['List the ports the server offers to the outside, rated by risk (administrators only).', [], [], 'GET', '/server/ports', false],
        'server_status' => ['Show server load, memory, disk, uptime and whether the core services run (administrators only).', [], [], 'GET', '/server', false],
        'list_servers' => ['List every server of the cluster with role, load, memory, disk, services and what is missing in its setup (administrators only).', [], [], 'GET', '/servers', false],
        'server_history' => ['Show the server history (load, CPU, memory, disk, network) of the last hours, at most 240 points (administrators only).', [
            'hours' => ['type' => 'integer', 'description' => 'Hours back, 1 to 720 (default 24)'],
        ], [], 'GET', '/server/history', false],
        'list_alerts' => ['List what needs attention right now: unreachable websites, expiring certificates, failed backups or tasks, malware, stopped services, full disk.', [], [], 'GET', '/alerts', false],
        'search_logs' => ['Search the end of the access and error logs of all websites at once, newest lines first.', [
            'q' => ['type' => 'string', 'description' => 'Text to look for, at least 2 characters'],
            'log' => ['type' => 'string', 'enum' => ['error', 'access', 'all'], 'description' => 'Which log (default all)'],
        ], ['q'], 'GET', '/logs/search', false],
        'list_events' => ['Show the event log (who did what, newest first, 50 per page; administrators only).', [
            'page' => ['type' => 'integer', 'description' => 'Page, starting at 1'],
        ], [], 'GET', '/events', false],
        'get_website_stats' => ['Show traffic of the last 30 days, the current month and the uptime monitor of a website.', $site, ['website_id'], 'GET', '/websites/{website_id}/stats', false],
        'set_uptime_monitoring' => ['Switch the uptime monitor of a website on or off.', $site + [
            'enabled' => ['type' => 'boolean', 'description' => 'true to monitor, false to stop'],
        ], ['website_id', 'enabled'], 'POST', '/websites/{website_id}/uptime', true],
        'request_certificate' => ['Request a first Let\'s Encrypt certificate for a website. Checks reachability of the ACME path first and returns the failed checks otherwise.', $site + [
            'email' => ['type' => 'string', 'description' => 'Contact email for Let\'s Encrypt (optional)'],
        ], ['website_id'], 'POST', '/websites/{website_id}/certificate/request', true],
        'activate_https' => ['Switch HTTPS on for a website once a matching certificate exists (rewrites and applies the web server configuration).', $site, ['website_id'], 'POST', '/websites/{website_id}/certificate/activate', true],
    ];
}

function logLine(string $text): void
{
    fwrite(STDERR, '[sernuvio-mcp] ' . $text . PHP_EOL);
}

/** @param array<string, mixed> $payload */
function reply(array $payload): void
{
    fwrite(STDOUT, json_encode($payload + ['jsonrpc' => '2.0'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    fflush(STDOUT);
}

/**
 * Ein Aufruf der REST-API.
 *
 * @return array{status: int, body: mixed}
 */
function api(string $method, string $path, ?array $body = null): array
{
    $base = rtrim((string) getenv('SERNUVIO_URL'), '/');
    $token = (string) getenv('SERNUVIO_TOKEN');
    if ($base === '' || $token === '') {
        throw new RuntimeException('SERNUVIO_URL and SERNUVIO_TOKEN must be set in the MCP server configuration.');
    }
    $headers = ['Authorization: Bearer ' . $token, 'Accept: application/json', 'User-Agent: sernuvio-mcp/' . SERVER_VERSION];
    $content = null;
    if ($body !== null) {
        $content = json_encode($body, JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
    }
    $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
    if (getenv('SERNUVIO_INSECURE') === '1') {
        $ssl = ['verify_peer' => false, 'verify_peer_name' => false];
    } elseif (($ca = (string) getenv('SERNUVIO_CA_FILE')) !== '') {
        $ssl['cafile'] = $ca;
    }
    $context = stream_context_create([
        'http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $content ?? '',
            'timeout' => 60, 'ignore_errors' => true, 'follow_location' => 0],
        'ssl' => $ssl,
    ]);
    $raw = @file_get_contents($base . '/api/v1' . $path, false, $context);
    if ($raw === false) {
        $error = error_get_last()['message'] ?? 'connection failed';
        throw new RuntimeException('Sernuvio is not reachable: ' . $error);
    }
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return ['status' => $status, 'body' => json_decode($raw, true)];
}

/** @return array<string, mixed> */
function callTool(string $name, array $arguments): array
{
    $tool = tools()[$name] ?? null;
    if ($tool === null) {
        throw new InvalidArgumentException('Unknown tool: ' . $name);
    }
    [, $properties, $required, $method, $path] = $tool;
    foreach ($required as $field) {
        if (!array_key_exists($field, $arguments)) {
            throw new InvalidArgumentException('Missing argument: ' . $field);
        }
    }
    // Pfadteile: nur, was das Schema erlaubt, und kodiert
    $path = preg_replace_callback('/\{([a-z_]+)\}/', static function (array $match) use ($arguments, $properties): string {
        $value = $arguments[$match[1]] ?? '';
        if (($properties[$match[1]]['type'] ?? '') === 'integer') {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                throw new InvalidArgumentException($match[1] . ' must be an integer');
            }
            return (string) (int) $value;
        }
        if (isset($properties[$match[1]]['enum']) && !in_array($value, $properties[$match[1]]['enum'], true)) {
            throw new InvalidArgumentException($match[1] . ' must be one of ' . implode(', ', $properties[$match[1]]['enum']));
        }

        return rawurlencode((string) $value);
    }, $path);
    $body = null;
    if ($method === 'POST') {
        // Was nicht in der Adresse steht, geht als JSON mit — nur Felder aus dem Schema, im passenden Typ
        $body = [];
        preg_match_all('/\{([a-z_]+)\}/', $tool[4], $inPfad);
        foreach ($properties as $feld => $schema) {
            if (in_array($feld, $inPfad[1], true) || !array_key_exists($feld, $arguments)) {
                continue;
            }
            $wert = $arguments[$feld];
            $body[$feld] = match ($schema['type'] ?? 'string') {
                'boolean' => (bool) $wert,
                'integer' => (int) $wert,
                default => is_scalar($wert) ? (string) $wert : throw new InvalidArgumentException($feld . ' must be a string'),
            };
            if (isset($schema['enum']) && !in_array($body[$feld], $schema['enum'], true)) {
                throw new InvalidArgumentException($feld . ' must be one of ' . implode(', ', $schema['enum']));
            }
        }
    }
    if ($name === 'read_log' && isset($arguments['lines'])) {
        $path .= '?lines=' . max(1, min(1000, (int) $arguments['lines']));
    }
    if (($name === 'list_files' || $name === 'read_file') && isset($arguments['path'])) {
        $path .= '?path=' . rawurlencode((string) $arguments['path']);
    }
    if ($name === 'server_history' && isset($arguments['hours'])) {
        $path .= '?hours=' . max(1, min(720, (int) $arguments['hours']));
    }
    if ($name === 'search_logs') {
        $path .= '?q=' . rawurlencode((string) $arguments['q']) . '&log=' . rawurlencode((string) ($arguments['log'] ?? 'all'));
    }
    if ($name === 'list_events' && isset($arguments['page'])) {
        $path .= '?page=' . max(1, (int) $arguments['page']);
    }

    $result = api($method, $path, $body);
    $payload = $result['body'];
    $isError = $result['status'] < 200 || $result['status'] >= 300 || !is_array($payload) || isset($payload['error']);
    $text = $isError
        ? 'Error ' . $result['status'] . ': ' . (string) ($payload['error']['message'] ?? 'unexpected response')
            . (isset($payload['error']['code']) ? ' (' . $payload['error']['code'] . ')' : '')
        : json_encode($payload['data'] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
}

/** @return list<array<string, mixed>> */
function toolList(): array
{
    $list = [];
    foreach (tools() as $name => [$description, $properties, $required, , , $writes]) {
        $list[] = [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties, 'required' => $required,
                'additionalProperties' => false],
            'annotations' => ['readOnlyHint' => !$writes, 'destructiveHint' => false, 'openWorldHint' => false],
        ];
    }

    return $list;
}

/** @param array<string, mixed> $message */
function handle(array $message): void
{
    $id = $message['id'] ?? null;
    $method = (string) ($message['method'] ?? '');
    $params = is_array($message['params'] ?? null) ? $message['params'] : [];
    // Benachrichtigungen (ohne id) bekommen keine Antwort
    if (!array_key_exists('id', $message)) {
        return;
    }
    try {
        $result = match ($method) {
            'initialize' => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? null, PROTOCOL_VERSIONS, true)
                    ? $params['protocolVersion'] : PROTOCOL_VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => SERVER_NAME, 'version' => SERVER_VERSION],
                'instructions' => 'Tools for a Sernuvio hosting panel. Start with list_websites to find website IDs. '
                    . 'Write tools need a key with read and write permission.',
            ],
            'ping' => (object) [],
            'tools/list' => ['tools' => toolList()],
            'tools/call' => callTool((string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []),
            default => throw new BadMethodCallException('Method not found: ' . $method),
        };
        reply(['id' => $id, 'result' => $result]);
    } catch (BadMethodCallException $error) {
        reply(['id' => $id, 'error' => ['code' => -32601, 'message' => $error->getMessage()]]);
    } catch (InvalidArgumentException $error) {
        reply(['id' => $id, 'error' => ['code' => -32602, 'message' => $error->getMessage()]]);
    } catch (Throwable $error) {
        // Fehler beim Aufruf der API: als Ergebnis mit isError, damit der Assistent ihn sieht
        reply(['id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $error->getMessage()]], 'isError' => true]]);
    }
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (getenv('SERNUVIO_URL') === false || getenv('SERNUVIO_TOKEN') === false) {
    logLine('Warning: SERNUVIO_URL or SERNUVIO_TOKEN is not set; every tool call will fail.');
}
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') {
        continue;
    }
    $message = json_decode($line, true);
    if (!is_array($message)) {
        reply(['id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);
        continue;
    }
    // Stapel (JSON-RPC-Batch) werden einzeln beantwortet
    if (array_is_list($message)) {
        foreach ($message as $item) {
            if (is_array($item)) {
                handle($item);
            }
        }
        continue;
    }
    handle($message);
}
