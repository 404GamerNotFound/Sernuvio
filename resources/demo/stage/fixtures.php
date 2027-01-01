<?php
declare(strict_types=1);

use Sernuvio\Core\Crypto;
use Sernuvio\Core\Migrator;

/** Datenbank und Dateien der Bühne. Alles erfunden; die Zeiten liegen kurz vor dem Bau. */
function demo_fixtures(string $stage, string $app, string $lang): void
{
    file_put_contents(DEMO_DATABASE, '');
    Sernuvio\Core\App::init($app);
    (new Migrator($app . '/database/migrations'))->run();
    $db = Sernuvio\Core\Database::connection();
    $db->exec('PRAGMA foreign_keys = OFF');
    mt_srand(4);
    $now = time();
    $shift = $now - (int) strtotime(DEMO_REFERENCE . ' UTC');
    $utc = static fn (int $t): string => gmdate('Y-m-d H:i:s', $t);
    $insert = static function (string $table, array $row) use ($db): void {
        $db->prepare('INSERT OR REPLACE INTO ' . $table . ' (' . implode(',', array_keys($row)) . ') VALUES ('
            . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    };

    $data = json_decode((string) file_get_contents(__DIR__ . '/data.json'), true, 16, JSON_THROW_ON_ERROR);
    foreach ($data as $table => $rows) {
        $db->exec('DELETE FROM ' . $table);
        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if (is_array($value)) {
                    $row[$column] = Crypto::encrypt((string) $value['enc']);
                } elseif (is_string($value)) {
                    if (preg_match('/^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d$/D', $value) === 1) {
                        $value = $utc((int) strtotime($value . ' UTC') + $shift);
                    }
                    // Nur Spalten mit Ordnern; der Pfad zeigt in die Bühne und wird in der Ausgabe wieder echt
                    $row[$column] = demo_words($column === 'document_root' ? demo_path($stage, $value) : $value, $lang);
                } elseif (is_int($value) && $value > 1700000000) {
                    $row[$column] = $value + $shift;
                }
            }
            $insert($table, $row);
        }
    }

    $sites = $db->query('SELECT id, domain, document_root FROM websites ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($sites as $site) {
        demo_site($stage, $app, $site, $now, $shift, $insert, $utc);
    }
    demo_billing($db, $insert, $now, $utc, $lang);
    for ($k = 0; $k < 288; $k++) {
        $t = $now - 300 * $k;
        $cpu = 9 + 14 * max(0, sin(((int) date('G', $t) - 7) / 14 * M_PI)) + mt_rand(0, 500) / 100;
        $insert('metric_samples', ['taken_at' => $utc($t), 'load1' => $cpu / 14, 'load5' => $cpu / 15, 'load15' => $cpu / 16, 'cores' => 8,
            'cpu_percent' => $cpu, 'mem_total' => 16 << 30, 'mem_used' => (int) ((6.1 + $cpu / 40) * (1 << 30)), 'mem_cached' => 5 << 30,
            'swap_total' => 2 << 30, 'swap_used' => 0, 'disk_total' => 480000000000, 'disk_used' => 171000000000, 'net_rx' => (int) ($cpu * 9e4),
            'net_tx' => (int) ($cpu * 3e5), 'processes' => 212, 'uptime' => 86400 * 41]);
    }
    foreach ($db->query('SELECT id FROM cron_tasks')->fetchAll(PDO::FETCH_COLUMN) as $task) {
        for ($k = 0; $k < 8; $k++) {
            $t = $now - 900 * ($k + 1);
            $ms = mt_rand(200, 1900);
            $insert('cron_runs', ['task_id' => $task, 'started_at' => date('Y-m-d H:i:s', $t), 'finished_at' => date('Y-m-d H:i:s', $t + 1), 'status' => 'ok',
                'exit_code' => 200, 'duration_ms' => $ms, 'output' => "HTTP 200\n" . demo_words(mt_rand(300, 900) . ' Einträge geprüft', $lang) . "\n",
                'source' => 'schedule']);
        }
    }
    // Flussbild der Übersicht (ResourceFlow)
    $accounts = [];
    foreach ($db->query('SELECT * FROM websites')->fetchAll(PDO::FETCH_ASSOC) as $site) {
        $accounts[(int) $site['id']] = 'sernuvio-' . Sernuvio\Core\SiteIsolation::account($site) . '.slice';
    }
    $units = ['php8.4-fpm.service' => [780, 0.19], $accounts[9] => [412, 0.11], $accounts[10] => [236, 0.06], $accounts[11] => [121, 0.02], 'mariadb.service' => [865, 0.13],
        'redis-server.service' => [48, 0.01], 'rspamd.service' => [214, 0.02], 'dovecot.service' => [72, 0.01], 'postfix@-.service' => [31, 0.0], 'sernuvio-steam-1.service' => [1240, 0.21],
        'sernuvio-steam-2.service' => [690, 0.08], 'lxc.payload.sv2' => [610, 0.05], 'incus.service' => [180, 0.02], 'nginx.service' => [58, 0.03], 'pdns.service' => [41, 0.01]];
    $pick = static fn (int $i, float $f): array => array_map(static fn (array $u): int|float => $i === 0 ? (int) ($u[0] * $f) : $u[1], $units);
    file_put_contents($app . '/storage/monitor/flow-load.json', json_encode(['at' => $now, 'cpu_all' => 1, 'counters' => [], 'memory' => $pick(0, 1048576), 'cpu' => $pick(1, 1), 'cpu_used' => 1.12]));
    $dev = stat($stage . '/var/www/vhosts')['dev'];
    $area = static fn (float $gb, array $items = []): array => ['dev' => $dev, 'bytes' => (int) ($gb * (1 << 30)), 'items' => array_map(static fn (float $g): int => (int) ($g * (1 << 30)), $items)];
    file_put_contents($app . '/storage/monitor/flow-disk.json', json_encode(['at' => $now - 900, 'areas' => ['mail' => $area(11.4), 'mysql' => $area(2.1), 'vms' => $area(38.6), 'docker' => $area(4.2),
        'steam' => $area(33.1, ['1' => 4.9, '2' => 17.6, '3' => 10.6]), 'pterodactyl' => $area(9.8, ['00000001-1111-4222-8333-444455556666' => 7.1, '00000002-1111-4222-8333-444455556666' => 2.7])]]));
    file_put_contents($app . '/storage/cron/heartbeat', date('Y-m-d H:i:s', $now - 20));
}

/** @param array{id: int, domain: string, document_root: string} $site */
function demo_site(string $stage, string $app, array $site, int $now, int $shift, Closure $insert, Closure $utc): void
{
    ['id' => $id, 'domain' => $domain, 'document_root' => $root] = $site;
    $storage = $app . '/storage';
    $put = static function (string $path, string $content, int $size = 0): void {
        is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
        $file = fopen($path, 'w');
        fwrite($file, $content);
        // Nur die Größe zählt: eine Lücke statt Daten
        $size > strlen($content) && ftruncate($file, $size);
        fclose($file);
    };
    $json = static fn (array $a): string => json_encode($a, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $main = $id <= 8;
    $wordpress = $main && $id !== 6;

    // Dateien der Webseite
    if ($main) {
        foreach (['index.php' => "<?php\nrequire __DIR__ . '/wp-blog-header.php';\n", 'robots.txt' => "User-agent: *\nAllow: /\n", '.htaccess' => "Options -Indexes\n",
            'wp-config.php' => "<?php\n"] as $name => $content) {
            $put($root . '/' . $name, $content);
        }
        $put($root . '/css/style.css', "body { margin: 0; font-family: system-ui, sans-serif; }\n" . str_repeat(".card { padding: 1rem; }\n", 130));
        $put($root . '/bilder/theke.jpg', '', 184000);
        $put($root . '/speisekarte.pdf', '', 412000);
        is_dir($root . '/wp-content/plugins') || mkdir($root . '/wp-content/plugins', 0755, true);
        $wordpress && $put($root . '/wp-includes/version.php', "<?php\n\$wp_version = '7.0.1';\n");
    }
    foreach (match ($id) {
        6 => ['composer.json' => $json(['name' => 'studio-nord/website', 'description' => 'Studio Nord', 'require' => ['php' => '>=8.3', 'twig/twig' => '^3.21',
                'league/commonmark' => '^2.7', 'monolog/monolog' => '^3.9'], 'require-dev' => ['phpunit/phpunit' => '^12']]),
            'composer.lock' => $json(['packages' => array_map(static fn (array $p): array => ['name' => $p[0], 'version' => $p[1], 'description' => $p[2]], [
                ['twig/twig', 'v3.21.1', 'Twig, the flexible, fast, and secure template language for PHP'],
                ['league/commonmark', '2.7.1', 'Highly-extensible PHP Markdown parser'],
                ['monolog/monolog', '3.9.0', 'Sends your logs to files, sockets, inboxes, databases and various web services'],
                ['psr/log', '3.0.2', 'Common interface for logging libraries']])]),
            'requirements.txt' => "requests==2.32.5\npillow==12.0.0\njinja2==3.1.6\n"],
        9 => ['server.js' => "//\n", 'package-lock.json' => '{}', 'package.json' => $json(['name' => 'workshop-app', 'version' => '2.4.1', 'main' => 'server.js',
            'scripts' => ['start' => 'node server.js', 'build' => 'vite build', 'test' => 'node --test'], 'engines' => ['node' => '>=22'],
            'dependencies' => ['express' => '^5', 'pg' => '^8', 'ws' => '^8', 'zod' => '^4'], 'devDependencies' => ['vite' => '^7', 'typescript' => '^6']])],
        10 => ['artisan' => "#!/usr/bin/env php\n", 'public/index.php' => "<?php\n", 'composer.json' => $json(['name' => 'radverein/kursbuchung', 'require' => ['laravel/framework' => '^13']])],
        default => ['index.html' => "<!doctype html>\n"],
    } as $name => $content) {
        $put($root . '/' . $name, $content);
    }

    // Zertifikat, Sicherungen, Verbrauch, Erreichbarkeit
    $put($storage . '/cert-status/' . $domain . '.json', $json(['domains' => $main ? [$domain, 'www.' . $domain] : [$domain],
        'expires_at' => gmdate('c', $now + 86400 * (40 + 6 * $id)), 'issuer' => "Let's Encrypt", 'checked_at' => gmdate('c', $now - 4000), 'source' => 'letsencrypt']));
    for ($k = $main ? 6 : 0; $k >= 0; $k--) {
        $t = (int) strtotime('yesterday 02:0' . ($id % 10)) - $k * 86400;
        $name = 'sernuvio-' . $domain . '-' . date('Ymd-His', $t) . '.tar.gz';
        $size = $main ? mt_rand(400, 420) * 1000000 : 64000000;
        $put($storage . '/backups/' . $id . '/' . $name, '', $size);
        $insert('backups', ['website_id' => $id, 'filename' => $name, 'size_bytes' => $size, 'contents' => 'files,databases', 'databases' => 'sv_' . strtok($domain, '-'),
            'source' => 'schedule', 'created_at' => $utc($t)]);
    }
    $insert('website_uptime', ['website_id' => $id, 'enabled' => 1, 'state' => 'up', 'last_check' => $utc($now - 90), 'last_status' => 200, 'last_ms' => mt_rand(90, 260)]);
    for ($h = 0; $h < 720; $h++) {
        $insert('website_uptime_hours', ['website_id' => $id, 'hour' => gmdate('Y-m-d H', $now - $h * 3600), 'checks' => 12, 'ok' => $h === 200 + $id ? 11 : 12,
            'ms_sum' => 12 * mt_rand(90, 240)]);
    }
    for ($k = 0; $k < 60; $k++) {
        $q = (int) (($main ? 900 + 260 * $id : 300) + 420 * (1 + sin($k / 2.2)) / 2 + mt_rand(0, 300));
        $insert('website_traffic', ['website_id' => $id, 'day' => date('Y-m-d', $now - $k * 86400), 'bytes' => $q * 48000, 'requests' => $q,
            'errors' => (int) ($q * .008), 'updated_at' => $utc($now)]);
    }

    // WordPress und Schadcode-Suche
    if ($wordpress) {
        $old = $id === 5;
        $item = static fn (string $n, string $title, string $v, string $up = '', string $s = 'active'): array =>
            ['name' => $n, 'title' => $title, 'status' => $s, 'version' => $v, 'update' => $up !== '', 'update_version' => $up];
        $put($storage . '/wordpress-jobs/' . $id . '.scan.json', $json(['wordpress' => true, 'version' => '7.0.1', 'core_update' => $old ? '7.0.2' : '', 'siteurl' => 'https://' . $domain,
            'blog_public' => true, 'admins' => 2, 'admin_named_admin' => false, 'constants' => $old ? [] : ['DISALLOW_FILE_EDIT' => '1'],
            'plugins' => [$item('contact-form-7', 'Contact Form 7', '6.1.4', $old ? '6.1.5' : ''), $item('woocommerce', 'WooCommerce', '10.4.2', $old ? '10.4.3' : ''),
                $item('wordpress-seo', 'Yoast SEO', '26.6'), $item('hello-dolly', 'Hello Dolly', '1.7.2', '', $old ? 'inactive' : 'active')],
            'themes' => [$item('twentytwentysix', 'Twenty Twenty-Six', '1.1')], 'maintenance' => false, 'scanned' => $now - 3000]));
        $put($storage . '/wordpress-jobs/' . $id . '.snapshots.json', $json([['id' => date('Ymd-His', $now - 86400), 'version' => '7.0.1', 'parts' => ['plugins']]]));
    }
    $finding = static fn (string $path, int $line, string $rule, string $s): array => ['path' => $path, 'line' => $line, 'rule' => $rule, 'severity' => $s, 'hash' => sha1($path)];
    $put($storage . '/malware-jobs/' . $id . '.result.json', $json(['finished' => $now - 40000, 'files' => mt_rand(3000, 12000), 'clamav' => null, 'wordpress' => $wordpress, 'seconds' => 38,
        'findings' => $id !== 8 ? [] : [$finding('wp-content/uploads/2026/11/cache.php', 1, 'eval_obfuscated', 'high'),
            $finding('wp-content/uploads/2026/11/cache.php', 0, 'php_in_uploads', 'high'), $finding('bilder/banner.gif', 3, 'php_in_image', 'medium')]]));
    if ($id === 8) {
        $put($storage . '/malware-jobs/8.quarantine.json', $json([['entry' => date('Ymd-His', $now - 8 * 86400) . '-a1b2c3', 'path' => 'wp-content/uploads/x.php', 'size' => 4120, 'moved' => $now - 8 * 86400]]));
    }
    if ($id === 6) {
        $put($storage . '/python-jobs/6.packages.json', $json(array_map(static fn (array $p): array => ['name' => $p[0], 'version' => $p[1]],
            [['requests', '2.32.5'], ['pillow', '12.0.0'], ['Jinja2', '3.1.6'], ['urllib3', '2.5.0'], ['certifi', '2025.11.12']])));
    }

    if ($main) {
        demo_logs($stage . '/var/log/sernuvio/' . $domain, $domain, $now, $put);
        demo_statistics($storage, $id, $now, $put, $json);
    }
}

/** Zugriffs- und Fehlerprotokoll samt gedrehten Kopien. */
function demo_logs(string $dir, string $domain, int $now, Closure $put): void
{
    $paths = ['/', '/', '/', '/speisekarte/', '/reservieren/', '/kontakt/', '/wp-content/themes/demo/style.css', '/wp-content/uploads/2026/12/theke.jpg', '/robots.txt', '/wp-login.php'];
    $agents = ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/143.0 Safari/537.36', DEMO_AGENT,
        'Mozilla/5.0 (iPhone; CPU iPhone OS 27_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1', 'Mozilla/5.0 (X11; Linux x86_64; rv:146.0) Gecko/20100101 Firefox/146.0'];
    $nets = ['203.0.113.', '198.51.100.', '192.0.2.'];
    $lines = '';
    for ($t = $now - 13 * 86400; $t < $now - 20; $t += mt_rand(60, 420)) {
        $status = [200, 200, 200, 200, 200, 200, 200, 304, 301, 404][mt_rand(0, 9)];
        $status = $status === 404 && mt_rand(0, 9) === 0 ? 500 : $status;
        $lines .= $nets[mt_rand(0, 2)] . mt_rand(2, 60) . ' - - [' . date('d/M/Y:H:i:s O', $t) . '] "GET ' . ($status === 404 ? '/alte-seite' : $paths[mt_rand(0, 9)])
            . ' HTTP/2.0" ' . $status . ' ' . ($status === 304 ? 0 : mt_rand(900, 48000)) . ' "-" "' . $agents[mt_rand(0, 3)] . "\"\n";
    }
    $put($dir . '/access.log', $lines);
    for ($k = 1; $k <= 3; $k++) {
        $put($dir . '/access.log.' . $k, '', 400000 + 9000 * $k);
    }
    $stamp = static fn (int $t): string => date('Y/m/d H:i:s', $t);
    $put($dir . '/error.log', $stamp($now - 7300) . ' [error] 812#812: *40213 open() "/var/www/vhosts/' . $domain . '/httpdocs/alte-seite" failed (2: No such file or directory)' . "\n"
        . $stamp($now - 1200) . ' [warn] 812#812: *40877 an upstream response is buffered to a temporary file' . "\n");
}

/** Besucherstatistik, wie sie das Panel aus Matomo zwischenspeichert. */
function demo_statistics(string $storage, int $id, int $now, Closure $put, Closure $json): void
{
    $row = static fn (string $label, int $v): array => ['label' => $label, 'nb_visits' => $v, 'nb_hits' => (int) ($v * 1.6), 'nb_actions' => (int) ($v * 2.2)];
    $german = str_contains(DEMO_DATABASE, '/de.');
    foreach ([7, 30, 90] as $span) {
        $days = [];
        for ($k = $span - 1; $k >= 0; $k--) {
            $v = (int) (120 + 9 * $id + 34 * sin($k / 2.1) + mt_rand(0, 40));
            $days[date('Y-m-d', $now - $k * 86400)] = ['nb_visits' => $v, 'nb_uniq_visitors' => (int) ($v * .8), 'nb_actions' => (int) ($v * 2.7)];
        }
        $sum = array_sum(array_column($days, 'nb_visits'));
        $share = static fn (float $f): int => (int) ($sum * $f);
        $list = static fn (array $a): array => array_map(static fn (string $l, float $f): array => $row($l, $share($f)), array_keys($a), array_values($a));
        $file = $storage . '/cache/analytics/' . $id . '-' . $span . '-' . basename(DEMO_DATABASE, '.sqlite') . '.json';
        $put($file, $json([
            'summary' => ['nb_visits' => $sum, 'nb_uniq_visitors' => $share(.7), 'nb_actions' => $share(2.7), 'nb_pageviews' => $share(2.6), 'nb_downloads' => $share(.06),
                'avg_time_on_site' => 134, 'bounce_rate' => '41%', 'nb_actions_per_visit' => 2.7],
            'days' => $days,
            'pages' => $list(['/' => .8, '/speisekarte' => .52, '/reservieren' => .31, '/veranstaltungen' => .17, '/kontakt' => .12, '/ueber-uns' => .08]),
            'referrers' => $list(['karte.example' => .09, 'stadtmagazin.example' => .05, 'veranstaltungen.example' => .03]),
            'channels' => $list($german ? ['Suchmaschinen' => .58, 'Direkter Zugriff' => .27, 'Webseiten' => .15] : ['Search engines' => .58, 'Direct entry' => .27, 'Websites' => .15]),
            'browsers' => $list(['Safari' => .41, 'Chrome' => .36, 'Firefox' => .15, 'Edge' => .08]),
            'devices' => $list(['Smartphone' => .57, 'Desktop' => .36, 'Tablet' => .07]),
            'downloads' => $list(['/speisekarte.pdf' => .06]),
            'fetched_at' => $now - 300, 'raw_visits' => null,
        ]));
        // In der Zukunft, damit das Panel den Zwischenspeicher während des ganzen Baus nimmt
        touch($file, $now + 86400);
    }
}

/** Verträge und Rechnungen: vier Monate, die letzte Rechnung offen. */
function demo_billing(PDO $db, Closure $insert, int $now, Closure $utc, string $lang): void
{
    $number = 0;
    $month = static fn (int $back): int => (int) strtotime(date('Y-m-01', $now) . ' -' . $back . ' months');
    foreach ([[1, 2, 1, 590], [2, 3, 2, 1490], [3, 4, 3, 3990]] as [$id, $user, $plan, $net]) {
        $name = (string) $db->query('SELECT name FROM plans WHERE id = ' . $plan)->fetchColumn();
        $insert('subscriptions', ['id' => $id, 'user_id' => $user, 'plan_id' => $plan, 'plan_name' => $name, 'period' => 'monthly', 'status' => 'active', 'currency' => 'EUR',
            'price_cents' => $net, 'vat_percent' => 1900, 'started_at' => $utc($month(5)), 'period_start' => date('Y-m-01', $now), 'period_end' => date('Y-m-t', $now), 'provider' => 'manual']);
        for ($back = 3; $back >= 0; $back--) {
            $number++;
            $start = $month($back);
            $vat = (int) round($net * .19);
            $paid = $back > 0;
            $insert('invoices', ['id' => $number, 'number' => sprintf('RE-%s-%04d', date('Y', $start), $number), 'user_id' => $user, 'subscription_id' => $id, 'status' => $paid ? 'paid' : 'open',
                'currency' => 'EUR', 'net_cents' => $net, 'vat_cents' => $vat, 'gross_cents' => $net + $vat, 'vat_percent' => 1900, 'bill_to' => '', 'period_start' => date('Y-m-01', $start),
                'period_end' => date('Y-m-t', $start), 'issued_at' => $utc($start), 'due_at' => $utc($start + 14 * 86400), 'paid_at' => $paid ? $utc($start + 4 * 86400) : null]);
            $insert('invoice_items', ['invoice_id' => $number, 'position' => 0, 'description' => demo_words($name . ', monatlich', $lang), 'quantity' => 1, 'unit_net_cents' => $net,
                'net_cents' => $net, 'vat_percent' => 1900]);
            if ($paid) {
                $insert('payments', ['invoice_id' => $number, 'provider' => 'manual', 'status' => 'settled', 'amount_cents' => $net + $vat, 'currency' => 'EUR', 'settled_at' => $utc($start + 4 * 86400)]);
            }
        }
    }
}
