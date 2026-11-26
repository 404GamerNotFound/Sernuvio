<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\WebsiteServerRepository;

final class ClusterPlan
{
    /** @return array<int, array{website: array<string, mixed>, hosts: list<string>, servers: list<string>}> */
    public function websites(): array
    {
        $inventory = ClusterServers::available();
        if ($inventory === []) {
            throw new RuntimeException('Es sind keine Cluster-Server konfiguriert.');
        }

        $websites = [];
        $knownHosts = [];

        foreach ((new WebsiteServerRepository())->assignments() as $assignment) {
            $id = (int) $assignment['id'];
            $server = $assignment['server_id'];
            unset($assignment['server_id']);

            if (!isset($inventory[$server])) {
                throw new RuntimeException('Cluster-Server ist nicht mehr konfiguriert: ' . $server);
            }

            if (!isset($websites[$id])) {
                $domain = (string) $assignment['domain'];
                if (!Hosting::isValidHostname($domain)) {
                    throw new RuntimeException('Ungültige Domain im Cluster-Plan: ' . $domain);
                }

                $hosts = [$domain, ...Hosting::parseAliases((string) $assignment['aliases'], $domain)];
                foreach ($hosts as $host) {
                    if (isset($knownHosts[$host])) {
                        throw new RuntimeException('Hostname ist mehreren Cluster-Webseiten zugeordnet: ' . $host);
                    }
                    $knownHosts[$host] = true;
                }

                $websites[$id] = ['website' => $assignment, 'hosts' => $hosts, 'servers' => []];
            }

            $websites[$id]['servers'][] = $server;
        }

        foreach ($websites as $site) {
            if (count($site['servers']) > 1 && !ClusterRuntime::usesSharedWebsiteRoot((string) $site['website']['document_root'])) {
                throw new RuntimeException('Mehrere Zielserver benötigen ein Dokumentenverzeichnis im gemeinsamen Speicher: '
                    . $site['website']['domain']);
            }
        }

        return $websites;
    }

    /** @return list<array<string, mixed>> */
    public function routes(): array
    {
        return array_values(array_map(static fn (array $site): array => [
            'website_id' => (int) $site['website']['id'],
            'hosts' => $site['hosts'],
            'servers' => $site['servers'],
            'mode' => count($site['servers']) === 1 ? 'single' : 'balanced',
            'suspended' => $site['website']['status'] === 'suspended',
            'https' => (bool) $site['website']['ssl_enabled'],
        ], $this->websites()));
    }

    /** @return array<string, string> Configuration filename => contents */
    public function vhosts(string $server): array
    {
        if (!isset(ClusterServers::available()[$server])) {
            throw new RuntimeException('Unbekannter Cluster-Server: ' . $server);
        }

        $port = (new HaproxyConfig())->webPort($server);
        $manager = new VhostManager();
        $files = [];

        foreach ($this->websites() as $site) {
            $website = $site['website'];
            if (in_array($server, $site['servers'], true) && (bool) $website['vhost_managed']) {
                $files[$manager->fileName((string) $website['domain'])] = $manager->render($website, $port);
            }
        }

        return $files;
    }
}
