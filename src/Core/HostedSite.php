<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class HostedSite
{
    public static function validKey(mixed $key): bool
    {
        return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1;
    }

    public static function needsRemoteView(array $site): bool
    {
        return $site['hosting_server_id'] !== null || (self::validKey($site['hosting_key'] ?? null)
            && (!SiteIsolation::enabled($site) || (!empty($site['hosted_cms']) && CmsInstaller::busy((int) $site['id']))));
    }

    public static function assertDomainAvailable(string $domain): void
    {
        if (!Hosting::isValidHostname($domain)
            || in_array($domain, ['localhost.localdomain', 'localhost.local'], true)) {
            throw new RuntimeException(t('flash.website_invalid'));
        }
        $origin = ClusterLogin::settings()['origin'] ?? '';
        $reserved = parse_url($origin, PHP_URL_HOST);
        $discovery = new DiscoveryManager();
        if ($domain === $reserved || $domain === App::config('discovery.panel_host', '')
            || isset($discovery->knownHostnames()[$domain])) {
            throw new RuntimeException(t('flash.website_exists'));
        }
        if (DiscoveryManager::isEnabled() && $discovery->helperInstalled()) {
            $scan = $discovery->scan();
            if (!$scan['ok']) {
                // Den Grund nur Administratoren zeigen, er kann Pfade des Servers nennen
                throw new RuntimeException(t('hosting.webserver_failed') . (Auth::isAdmin() ? ' ' . mb_substr(trim($scan['error']), 0, 500) : ''));
            }
            foreach ($scan['sites'] as $entry) {
                if ($domain === $entry['domain'] || in_array($domain, (array) ($entry['aliases'] ?? []), true)) {
                    throw new RuntimeException(t('flash.website_exists'));
                }
            }
        }
    }

    public static function provision(array $site, bool $addPlaceholder = true): array
    {
        if ($site['status'] === 'active') {
            return ['root' => $site['document_root'], 'php_version' => $site['php_version']];
        }
        if (!SiteIsolation::available()) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        $isolation = new SiteIsolation();
        $version = Hosting::phpVersion((string) $site['php_version']);
        $root = SiteIsolation::root($site);
        $isolation->run($site, 'prepare', ['version' => $version]);
        $isolation->run($site, 'sqlite-prepare', ['isolated' => true]);
        if (realpath($root) !== $root || !is_writable($root)) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        if ($addPlaceholder && @scandir($root) === ['.', '..']
            && (!Hosting::ensureDocumentRoot($root, (string) $site['domain']) || !is_file($root . '/index.html'))) {
            throw new RuntimeException(t('hosting.unavailable'));
        }

        $candidate = array_replace($site, ['status' => 'active', 'document_root' => $root, 'php_version' => $version]);
        $vhosts = new VhostManager();
        try {
            $vhosts->write($candidate);
            if (!$vhosts->apply()['ok']) {
                throw new RuntimeException(t('hosting.webserver_failed'));
            }
            (new WebsiteRepository())->publishHosted((int) $site['id'], $root, $version);
        } catch (Throwable $error) {
            $vhosts->write($site);
            $vhosts->apply();
            throw $error;
        }

        return ['root' => $root, 'php_version' => $version];
    }

    /** The reserved directory belongs to the same account that will run the site. */
    public static function fileRoot(array $site): string
    {
        if ($site['hosting_server_id'] !== null || !self::validKey($site['hosting_key'] ?? null)
            || !in_array($site['status'], ['active', 'suspended'], true)
            || ($site['status'] === 'active' && !SiteIsolation::enabled($site))) {
            throw new RuntimeException(t('flash.website_not_found'));
        }
        $root = SiteIsolation::root($site);
        if ($site['status'] === 'suspended' && realpath($root) !== $root) {
            (new SiteIsolation())->run($site, 'prepare-files', ['version' => Hosting::phpVersion((string) $site['php_version'])]);
        }
        clearstatcache(true, $root);
        if (realpath($root) !== $root || !is_readable($root) || !is_writable($root)) {
            throw new RuntimeException(t('hosting.unavailable'));
        }

        return $root;
    }

    /**
     * Webseite auf diesem Server stilllegen. Mit $purge verschwindet alles (WebsiteRemoval); ohne bleiben Dateien liegen, und
     * vorhandene Datenbanken brechen ab. So fragt ein Hauptserver, der älter ist als dieser Knoten.
     *
     * @return list<string> Was übrig blieb
     */
    public static function retire(array $site, bool $purge = false): array
    {
        if ($purge) {
            return WebsiteRemoval::run($site);
        }
        $id = (int) $site['id'];
        if (CmsInstaller::busy($id) && $site['status'] === 'active') {
            throw new RuntimeException(t('cms.working'));
        }
        $domain = (string) $site['domain'];
        if ((new DatabaseRepository())->countForWebsite($id) > 0
            || WebsiteSqlite::info($domain) !== null || WebsiteSqlite::managed($site) !== []) {
            throw new RuntimeException(t('flash.website_has_databases'));
        }

        // Eine laufende Node.js-Anwendung zuerst abbauen: danach kennt sie niemand mehr
        NodeApps::retire($site);
        PhpApp::retire($site);
        DockerApps::retire($site);

        $vhosts = new VhostManager();
        $path = $vhosts->stagedPath($domain);
        if (is_file($path)) {
            $previous = file_get_contents($path);
            if ($previous === false || !$vhosts->remove($domain)) {
                throw new RuntimeException(t('hosting.webserver_failed'));
            }
            if (!$vhosts->apply()['ok']) {
                file_put_contents($path, $previous, LOCK_EX);
                throw new RuntimeException(t('hosting.webserver_failed'));
            }
        }
        if (is_dir(SiteIsolation::root($site))) {
            (new SiteIsolation())->run($site, 'retire');
        }
        (new WebsiteRepository())->delete($id);
        CmsInstaller::forget($id);

        return [];
    }
}
