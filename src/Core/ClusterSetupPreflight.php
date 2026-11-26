<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class ClusterSetupPreflight
{
    /** @return array{panel: string, webroot: string, tls: string} */
    public static function local(array $config, string $root): array
    {
        $mounts = @file_get_contents('/proc/self/mountinfo');
        $storage = realpath($root . '/storage');
        $device = $config['panel_device'];
        $webroot = realpath($config['website_root']);

        if ($mounts === false) {
            $panel = 'unavailable';
        } elseif ($storage !== false && ClusterRuntime::writableMount($mounts, $storage, $device)) {
            $panel = is_file($storage . '/sernuvio.sqlite') ? 'active' : 'no_database';
        } elseif ($storage === false || self::filesystem($mounts, $storage, exact: true) !== null
            || !self::rootOwnedDirectory($storage)) {
            $panel = 'unprepared';
        } elseif (($devicePath = realpath($device)) === false || @filetype($devicePath) !== 'block') {
            $panel = 'no_device';
        } else {
            $panel = 'standby';
        }

        $filesystem = $webroot !== false && $mounts !== false ? self::filesystem($mounts, $webroot) : null;
        $shared = match (true) {
            $webroot === false || !is_dir($webroot) => 'missing',
            $filesystem === null || !str_contains($filesystem, 'ceph') => 'unverified',
            default => 'ready',
        };

        return [
            'panel' => $panel,
            'webroot' => $shared,
            'tls' => is_dir($config['proxy']['certificate_dir']) ? 'present' : 'missing',
        ];
    }

    /** @return list<array{label: string, status: string, ok: bool}> */
    public static function summary(array $checks): array
    {
        return [
            [
                'label' => t('cluster_setup.panel_device'),
                'status' => match ($checks['panel']) {
                    'active' => t('cluster_setup.panel_active'),
                    'standby' => t('cluster_setup.panel_standby'),
                    'no_database' => t('cluster_setup.panel_no_database'),
                    'no_device' => t('cluster_setup.panel_no_device'),
                    'unavailable' => t('cluster_setup.panel_unavailable'),
                    default => t('cluster_setup.panel_unprepared'),
                },
                'ok' => in_array($checks['panel'], ['active', 'standby'], true),
            ],
            [
                'label' => t('cluster_setup.website_root'),
                'status' => match ($checks['webroot']) {
                    'ready' => t('cluster_setup.webroot_ready'),
                    'missing' => t('cluster_setup.webroot_missing'),
                    default => t('cluster_setup.webroot_unverified'),
                },
                'ok' => $checks['webroot'] === 'ready',
            ],
            [
                'label' => t('cluster_setup.certificate_dir'),
                'status' => $checks['tls'] === 'present' ? t('cluster_setup.tls_present') : t('cluster_setup.tls_missing'),
                'ok' => $checks['tls'] === 'present',
            ],
        ];
    }

    private static function filesystem(string $mounts, string $path, bool $exact = false): ?string
    {
        $filesystem = null;
        $longest = 0;

        foreach (ClusterRuntime::mountEntries($mounts) as $mount) {
            $point = $mount['path'];
            if (strlen($point) >= $longest && ($point === $path || (!$exact && str_starts_with($path, rtrim($point, '/') . '/')))) {
                $filesystem = $mount['type'];
                $longest = strlen($point);
            }
        }

        return $filesystem;
    }

    public static function install(array $config, string $root, string $expectedRole, bool $extend = false): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            throw new RuntimeException(t('cluster_setup.install_root'));
        }

        $path = ClusterSetup::CONFIG_PATH;
        $override = getenv('SERNUVIO_CLUSTER_CONFIG_FILE');
        if ($override !== false && $override !== '' && $override !== $path) {
            throw new RuntimeException(t('cluster_setup.install_override', ['path' => $path]));
        }

        $directory = dirname($path);
        if (!self::rootOwnedDirectory($directory)) {
            throw new RuntimeException(t('cluster_setup.install_directory', ['path' => $directory]));
        }

        $lock = @fopen($directory . '/.cluster-setup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException(t('cluster_setup.install_write', ['path' => $path]));
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException(t('cluster_setup.install_write', ['path' => $path]));
            }

            clearstatcache(true, $path);
            if (!$extend && (file_exists($path) || is_link($path))) {
                throw new RuntimeException(t('cluster_setup.install_exists', ['path' => $path]));
            }

            if (self::local($config, $root)['panel'] !== $expectedRole) {
                throw new RuntimeException(t('cluster_setup.install_role'));
            }

            if ($extend && !self::validateExtension($path, $config)) {
                return;
            }

            self::write($path, $config, $extend);
        } finally {
            fclose($lock);
        }
    }

    /** Returns false when the extension is already installed. */
    private static function validateExtension(string $path, array $candidate): bool
    {
        $mode = @fileperms($path);
        if (is_link($path) || !is_file($path) || @fileowner($path) !== 0 || $mode === false || ($mode & 0022) !== 0) {
            throw new RuntimeException(t('cluster_setup.extend_current', ['path' => $path]));
        }

        $json = @file_get_contents($path, false, null, 0, 65537);
        $input = $json === false || strlen($json) > 65536 ? null : json_decode($json, true);
        if (!is_array($input)) {
            throw new RuntimeException(t('cluster_setup.extend_current', ['path' => $path]));
        }
        $form = ClusterSetup::formFor($input);
        if ($form['servers'] === [] || ClusterSetup::serverErrors($form['servers']) !== []
            || ClusterSetup::infrastructureErrors($form['infrastructure']) !== []) {
            throw new RuntimeException(t('cluster_setup.extend_current', ['path' => $path]));
        }

        $current = ClusterSetup::normalized($input, $form);
        if (ClusterSetup::same($current, $candidate)) {
            return false;
        }
        if (ClusterSetup::addedServer($current, $candidate) === null) {
            throw new RuntimeException(t('cluster_setup.extend_invalid'));
        }

        return true;
    }

    private static function write(string $path, array $config, bool $extend): void
    {
        $directory = dirname($path);
        $mode = $extend ? @fileperms($path) : 0644;
        $group = $extend ? @filegroup($path) : null;
        if ($mode === false || $group === false) {
            throw new RuntimeException(t('cluster_setup.install_write', ['path' => $path]));
        }

        $json = ClusterSetup::json($config);
        $temporary = @tempnam($directory, '.cluster-');
        if ($temporary === false) {
            throw new RuntimeException(t('cluster_setup.install_write', ['path' => $path]));
        }

        try {
            if (realpath(dirname($temporary)) !== realpath($directory)
                || @file_put_contents($temporary, $json) !== strlen($json)
                || ($group !== null && !@chgrp($temporary, $group)) || !@chmod($temporary, $mode & 0777)
                || !($extend ? @rename($temporary, $path) : @link($temporary, $path))) {
                throw new RuntimeException(t('cluster_setup.install_write', ['path' => $path]));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private static function rootOwnedDirectory(string $directory): bool
    {
        $mode = @fileperms($directory);

        return is_dir($directory) && !is_link($directory) && @fileowner($directory) === 0
            && $mode !== false && ($mode & 0022) === 0;
    }
}
