<?php
declare(strict_types=1);

use Sernuvio\Core\App;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\WebsiteDiscovery;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Core\Translator;

require dirname(__DIR__) . '/vendor/autoload.php';

$server = $argv[1] ?? '';
$mode = $argv[2] ?? '--dry-run';
$panelHost = strtolower($argv[3] ?? '');
if (!in_array($server, Hosting::WEBSERVERS, true) || !in_array($mode, ['--dry-run', '--apply'], true)) {
    fwrite(STDERR, Translator::cli('Usage: php bin/import-websites.php apache|nginx [--dry-run|--apply] [panel-host]', 'Aufruf: php bin/import-websites.php apache|nginx [--dry-run|--apply] [panel-host]') . "\n");
    exit(2);
}

App::init(dirname(__DIR__));

try {
    $dump = stream_get_contents(STDIN);
    $blocks = $server === 'apache' ? WebsiteDiscovery::apache($dump) : WebsiteDiscovery::nginx($dump);
    $sites = WebsiteDiscovery::websites($blocks, App::root() . '/public', $panelHost);
    $repository = new WebsiteRepository();
    $occupied = [];
    foreach ($repository->all() as $website) {
        $domain = strtolower($website['domain']);
        $occupied[$domain] = true;
        foreach (Hosting::parseAliases($website['aliases'], $domain) as $alias) {
            $occupied[$alias] = true;
        }
    }

    $primaryDomains = array_keys($sites);
    $new = 0;
    foreach ($sites as $domain => $site) {
        if (isset($occupied[$domain])) {
            continue;
        }
        $aliases = array_diff($site['aliases'], $primaryDomains, array_keys($occupied));

        if ($mode === '--apply') {
            try {
                $repository->create($domain, $domain, $site['root'], implode(' ', $aliases), false, $site['ssl'], $site['php']);
            } catch (PDOException $exception) {
                // Another import or a manual entry may have just inserted this domain.
                if ($exception->getCode() === '23000') {
                    continue;
                }
                throw $exception;
            }
        }

        foreach ($aliases as $alias) {
            $occupied[$alias] = true;
        }
        printf("    %s → %s\n", $domain, $site['root']);
        $new++;
    }

    printf(Translator::cli('%d %s website(s), %d found in active virtual hosts.', '%d %s Webseite(n), %d aus aktiven vHosts erkannt.') . "\n",
        $new, $mode === '--apply' ? Translator::cli('imported', 'übernommene') : Translator::cli('new', 'neue'), count($sites));
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
