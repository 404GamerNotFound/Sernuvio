<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** Pacemaker owns promotion and fencing. Sernuvio only checks the mounted volume. */
final class ClusterRuntime
{
    public const HEALTH_PATH = '/_sernuvio/panel-health';

    public static function siteHealthPath(int $websiteId): string
    {
        return '/_sernuvio/site-' . $websiteId;
    }

    public static function enabled(): bool
    {
        return App::config('cluster.panel_device', '') !== '';
    }

    public static function usesSharedWebsiteRoot(string $documentRoot): bool
    {
        $sharedRoot = App::config('cluster.website_root', '');
        if (!is_string($sharedRoot) || !Hosting::isValidPath($sharedRoot) || !Hosting::isValidPath($documentRoot)) {
            return false;
        }

        $prefix = rtrim($sharedRoot, '/') . '/';
        if ($prefix === '/' || !str_starts_with($documentRoot, $prefix)) {
            return false;
        }

        $resolvedRoot = realpath($sharedRoot);
        $resolvedDocumentRoot = realpath($documentRoot);

        return $resolvedDocumentRoot === false || ($resolvedRoot !== false
            && str_starts_with($resolvedDocumentRoot, rtrim($resolvedRoot, '/') . '/'));
    }

    public static function canRunPanel(): bool
    {
        if (!self::enabled()) {
            return true;
        }

        $device = App::config('cluster.panel_device');
        if (!is_string($device) || !str_starts_with($device, '/dev/') || !Hosting::isValidPath($device)) {
            return false;
        }

        $mounts = @file_get_contents('/proc/self/mountinfo');
        $mountpoint = realpath(App::root() . '/storage');

        return $mounts !== false && $mountpoint !== false && self::writableMount($mounts, $mountpoint, $device);
    }

    public static function writableMount(string $mounts, string $mountpoint, string $device): bool
    {
        $ready = false;
        $resolvedDevice = realpath($device);

        foreach (self::mountEntries($mounts) as $mount) {
            if ($mount['path'] !== $mountpoint) {
                continue;
            }

            $mountedDevice = $mount['device'];
            $ready = $mount['root'] === '/' && in_array('rw', $mount['options'], true)
                && ($mountedDevice === $device || ($resolvedDevice !== false && realpath($mountedDevice) === $resolvedDevice));
        }

        return $ready;
    }

    /** @return iterable<array{root: string, path: string, options: list<string>, type: string, device: string}> */
    public static function mountEntries(string $mounts): iterable
    {
        $escapes = ['\\040' => ' ', '\\011' => "\t", '\\012' => "\n", '\\134' => '\\'];

        foreach (explode("\n", $mounts) as $line) {
            $parts = explode(' - ', $line, 2);
            $mount = explode(' ', $parts[0]);
            $source = explode(' ', $parts[1] ?? '');
            if (!isset($mount[5], $source[1])) {
                continue;
            }

            yield [
                'root' => strtr($mount[3], $escapes),
                'path' => strtr($mount[4], $escapes),
                'options' => explode(',', $mount[5]),
                'type' => $source[0],
                'device' => strtr($source[1], $escapes),
            ];
        }
    }

    public static function requirePanelVolume(): void
    {
        if (!self::canRunPanel()) {
            throw new RuntimeException('Das replizierte Panel-Volume ist auf diesem Server nicht aktiv.');
        }
    }
}
