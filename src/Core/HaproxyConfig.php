<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class HaproxyConfig
{
    public function render(array $routes): string
    {
        $proxy = $this->settings();
        $panelHost = $proxy['panel_host'] ?? '';
        $certificateDir = $proxy['certificate_dir'] ?? '';

        if (!is_string($panelHost) || !Hosting::isValidHostname($panelHost)) {
            throw new RuntimeException('cluster.proxy.panel_host ist kein gültiger Hostname.');
        }
        if (!is_string($certificateDir) || !Hosting::isValidPath($certificateDir)) {
            throw new RuntimeException('cluster.proxy.certificate_dir ist kein gültiger Pfad.');
        }

        $http = $this->socket($proxy['listen_address'] ?? '0.0.0.0', 80);
        $https = $this->socket($proxy['listen_address'] ?? '0.0.0.0', 443);

        $front = [
            'global',
            '    maxconn 4096',
            '',
            'defaults',
            '    mode http',
            '    timeout connect 5s',
            '    timeout client 60s',
            '    timeout server 60s',
            '',
            'frontend sernuvio_public',
            '    bind ' . $http,
            '    bind ' . $https . ' ssl crt ' . $certificateDir . ' ssl-min-ver TLSv1.2',
            '    http-request return status 404 if { path_beg /_sernuvio/ }',
            '    http-request del-header Forwarded',
            '    http-request set-header X-Forwarded-For %[src]',
            '    http-request set-header X-Forwarded-Proto https if { ssl_fc }',
            '    http-request set-header X-Forwarded-Proto http unless { ssl_fc }',
            '    acl host_panel req.hdr(host),field(1,:) -i ' . $panelHost,
            '    http-request redirect scheme https code 308 if host_panel !{ ssl_fc }',
        ];
        $switches = ['    use_backend panel if host_panel'];
        $backends = $this->backend('panel', $panelHost, array_keys(ClusterServers::available()), null);

        foreach ($routes as $route) {
            if (in_array($panelHost, $route['hosts'], true)) {
                throw new RuntimeException('Der Panel-Hostname ist bereits einer Webseite zugeordnet: ' . $panelHost);
            }

            $name = 'site_' . $route['website_id'];
            $acl = 'host_' . $name;
            $front[] = '    acl ' . $acl . ' req.hdr(host),field(1,:) -i ' . implode(' ', $route['hosts']);
            if ($route['suspended']) {
                $front[] = '    http-request return status 503 if ' . $acl;
                continue;
            }
            if ($route['https']) {
                $front[] = '    http-request redirect scheme https code 308 if ' . $acl . ' !{ ssl_fc }';
            }

            $switches[] = '    use_backend ' . $name . ' if ' . $acl;
            array_push($backends, ...$this->backend($name, $route['hosts'][0], $route['servers'], $route['website_id']));
        }

        return implode("\n", [...$front, ...$switches, '    default_backend unknown_host', ...$backends,
            '', 'backend unknown_host', '    http-request return status 404', '']);
    }

    public function webPort(string $server): int
    {
        $origin = $this->origin($server);
        $port = $origin['web_port'] ?? 8080;
        $this->socket($origin['address'] ?? '', $port);

        return $port;
    }

    private function backend(string $name, string $host, array $servers, ?int $websiteId): array
    {
        if ($servers === []) {
            throw new RuntimeException('Keine Zielserver für ' . $host . ' konfiguriert.');
        }

        $healthPath = $websiteId === null ? ClusterRuntime::HEALTH_PATH : ClusterRuntime::siteHealthPath($websiteId);
        $lines = [
            '',
            'backend ' . $name,
            '    balance roundrobin',
            '    option httpchk',
            '    http-check send meth GET uri ' . $healthPath . ' ver HTTP/1.1 hdr Host ' . $host,
            '    http-check expect status 204',
        ];

        foreach ($servers as $server) {
            $origin = $this->origin($server);
            $port = $websiteId === null ? ($origin['panel_port'] ?? 8443) : $this->webPort($server);
            $lines[] = '    server ' . $server . ' ' . $this->socket($origin['address'] ?? '', $port)
                . ' check inter 2s fall 2 rise 2';
        }

        return $lines;
    }

    private function settings(): array
    {
        $value = App::config('cluster.proxy', []);

        return is_array($value) ? $value : [];
    }

    private function origin(string $server): array
    {
        $origin = $this->settings()['origins'][$server] ?? null;
        if (!is_array($origin)) {
            throw new RuntimeException('Für den Server fehlen private Proxy-Zieldaten: ' . $server);
        }

        return $origin;
    }

    private function socket(mixed $address, mixed $port): string
    {
        if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP)
            || !is_int($port) || $port < 1 || $port > 65535) {
            throw new RuntimeException('Proxy-Adressen benötigen eine gültige IP-Adresse und einen TCP-Port.');
        }

        return (str_contains($address, ':') ? '[' . $address . ']' : $address) . ':' . $port;
    }
}
