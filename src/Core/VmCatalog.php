<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Betriebssysteme für virtuelle Maschinen. Welche Datei dahintersteckt, weiß nur der root-Helfer
 * (IMAGES in deploy/sernuvio-vm); ein Test vergleicht die Kennungen.
 */
final class VmCatalog
{
    public const IMAGES = [
        'debian-13' => 'Debian 13',
        'debian-12' => 'Debian 12',
        'ubuntu-26.04' => 'Ubuntu 26.04 LTS',
        'ubuntu-24.04' => 'Ubuntu 24.04 LTS',
        'almalinux-10' => 'AlmaLinux 10',
        'almalinux-9' => 'AlmaLinux 9',
        'rockylinux-10' => 'Rocky Linux 10',
        'rockylinux-9' => 'Rocky Linux 9',
    ];

    public static function name(string $image): string
    {
        return self::IMAGES[$image] ?? $image;
    }
}
