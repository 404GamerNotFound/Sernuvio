<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class ClusterSetup
{
    public const CONFIG_PATH = '/etc/sernuvio/cluster.json';
    public const MIN_SERVERS = 3;

    private const SERVER_FIELDS = ['id', 'name', 'address', 'web_port', 'panel_port'];
    private const INFRASTRUCTURE_FIELDS = ['panel_device', 'website_root', 'panel_host', 'listen_address', 'certificate_dir'];

    /** @return list<array<string, string>> */
    public static function serverInput(mixed $input, int $count): array
    {
        $rows = [];
        for ($index = 0; $index < $count; $index++) {
            $rows[] = self::fields(is_array($input) ? ($input[$index] ?? null) : null, self::SERVER_FIELDS);
        }

        return $rows;
    }

    /** @return array<string, string> */
    public static function infrastructureInput(mixed $input): array
    {
        return self::fields($input, self::INFRASTRUCTURE_FIELDS);
    }

    /** @return array<string, string> */
    private static function fields(mixed $input, array $names): array
    {
        $fields = [];
        foreach ($names as $name) {
            $value = is_array($input) ? ($input[$name] ?? null) : null;
            $fields[$name] = is_string($value) || is_int($value) ? substr(trim((string) $value), 0, 4097) : '';
        }

        return $fields;
    }

    /** @return array{servers: list<array<string, string>>, infrastructure: array<string, string>} */
    public static function formFor(array $config): array
    {
        $inventory = $config['servers'] ?? null;
        $proxy = is_array($config['proxy'] ?? null) ? $config['proxy'] : [];
        $origins = is_array($proxy['origins'] ?? null) ? $proxy['origins'] : [];
        $servers = [];

        foreach (is_array($inventory) ? $inventory : [] as $id => $name) {
            $origin = is_array($origins[$id] ?? null) ? $origins[$id] : [];
            $servers[] = self::fields([
                'id' => $id,
                'name' => $name,
                'address' => $origin['address'] ?? '',
                'web_port' => $origin['web_port'] ?? 8080,
                'panel_port' => $origin['panel_port'] ?? 8443,
            ], self::SERVER_FIELDS);
        }

        return [
            'servers' => $servers,
            'infrastructure' => self::infrastructureInput([
                'panel_device' => $config['panel_device'] ?? '',
                'website_root' => $config['website_root'] ?? '',
                'panel_host' => $proxy['panel_host'] ?? '',
                'listen_address' => $proxy['listen_address'] ?? '0.0.0.0',
                'certificate_dir' => $proxy['certificate_dir'] ?? '',
            ]),
        ];
    }

    /** @return array<int, array<string, string>> */
    public static function serverErrors(array $servers): array
    {
        $errors = [];
        $ids = [];
        $addresses = [];

        foreach ($servers as $index => $server) {
            $id = $server['id'];
            if (!ClusterServers::validId($id)) {
                $errors[$index]['id'] = 'cluster_setup.invalid_id';
            } elseif (isset($ids[$id])) {
                $errors[$index]['id'] = 'cluster_setup.duplicate_id';
            }
            $ids[$id] = true;

            if ($server['name'] === '' || strlen($server['name']) > 120
                || preg_match('/^[^\p{Cc}]+$/uD', $server['name']) !== 1) {
                $errors[$index]['name'] = 'cluster_setup.invalid_name';
            }

            $address = self::canonicalAddress($server['address']);
            if ($address === null || in_array($address, ['0.0.0.0', '::', '::1'], true) || str_starts_with($address, '127.')) {
                $errors[$index]['address'] = 'cluster_setup.invalid_origin';
            } elseif (isset($addresses[$address])) {
                $errors[$index]['address'] = 'cluster_setup.duplicate_address';
            } else {
                $addresses[$address] = true;
            }

            foreach (['web_port', 'panel_port'] as $field) {
                $port = $server[$field];
                if (preg_match('/^[0-9]{1,5}$/D', $port) !== 1 || (int) $port < 1 || (int) $port > 65535) {
                    $errors[$index][$field] = 'cluster_setup.invalid_port';
                }
            }
            if (!isset($errors[$index]['web_port']) && !isset($errors[$index]['panel_port'])
                && (int) $server['web_port'] === (int) $server['panel_port']) {
                $errors[$index]['panel_port'] ??= 'cluster_setup.port_collision';
            }
        }

        return $errors;
    }

    /** @return array<string, string> */
    public static function infrastructureErrors(array $values): array
    {
        $errors = [];
        $device = rtrim($values['panel_device'], '/');
        if (!str_starts_with($device, '/dev/') || !Hosting::isValidPath($device)) {
            $errors['panel_device'] = 'cluster_setup.invalid_device';
        }

        foreach (['website_root', 'certificate_dir'] as $field) {
            if (!Hosting::isValidPath($values[$field]) || rtrim($values[$field], '/') === '') {
                $errors[$field] = 'cluster_setup.invalid_path';
            }
        }

        if (!Hosting::isValidHostname(strtolower($values['panel_host']))) {
            $errors['panel_host'] = 'cluster_setup.invalid_host';
        }
        if (self::canonicalAddress($values['listen_address']) === null) {
            $errors['listen_address'] = 'cluster_setup.invalid_ip';
        }

        return $errors;
    }

    /** Builds the runtime configuration from validated form values. */
    public static function configuration(array $servers, array $infrastructure): array
    {
        $inventory = [];
        $origins = [];
        foreach ($servers as $server) {
            $inventory[$server['id']] = $server['name'];
            $origins[$server['id']] = [
                'address' => self::canonicalAddress($server['address']),
                'web_port' => (int) $server['web_port'],
                'panel_port' => (int) $server['panel_port'],
            ];
        }

        return [
            'servers' => $inventory,
            'panel_device' => rtrim($infrastructure['panel_device'], '/'),
            'website_root' => rtrim($infrastructure['website_root'], '/'),
            'proxy' => [
                'panel_host' => strtolower($infrastructure['panel_host']),
                'listen_address' => self::canonicalAddress($infrastructure['listen_address']),
                'certificate_dir' => rtrim($infrastructure['certificate_dir'], '/'),
                'origins' => $origins,
            ],
        ];
    }

    public static function json(array $config): string
    {
        return json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** Updates supported values while preserving additional configuration keys. */
    public static function normalized(array $config, array $form): array
    {
        return array_replace_recursive($config, self::configuration($form['servers'], $form['infrastructure']));
    }

    /** Appends a validated server to the current cluster configuration. */
    public static function withServer(array $config, array $server): array
    {
        $form = self::formFor($config);
        $form['servers'][] = $server;

        return self::normalized($config, $form);
    }

    /** Returns the added ID only when every existing setting matches. */
    public static function addedServer(array $current, array $candidate): ?string
    {
        $added = array_diff_key($candidate['servers'], $current['servers']);
        if (count($added) !== 1) {
            return null;
        }

        $id = array_key_first($added);
        if (!is_string($id) || isset($current['proxy']['origins'][$id]) || !isset($candidate['proxy']['origins'][$id])) {
            return null;
        }
        unset($candidate['servers'][$id], $candidate['proxy']['origins'][$id]);

        return self::same($current, $candidate) ? $id : null;
    }

    public static function same(array $left, array $right): bool
    {
        if (count($left) !== count($right) || array_is_list($left) !== array_is_list($right)) {
            return false;
        }

        foreach ($left as $key => $value) {
            if (!array_key_exists($key, $right)) {
                return false;
            }
            $other = $right[$key];
            if (is_array($value) && is_array($other) ? !self::same($value, $other) : $value !== $other) {
                return false;
            }
        }

        return true;
    }

    private static function canonicalAddress(string $address): ?string
    {
        return filter_var($address, FILTER_VALIDATE_IP) !== false ? inet_ntop(inet_pton($address)) : null;
    }
}
