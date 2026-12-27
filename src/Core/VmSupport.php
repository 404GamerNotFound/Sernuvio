<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Kann dieser Server virtuelle Maschinen betreiben? Antwortet ohne root und ohne dass etwas installiert ist,
 * damit die Seite es sofort sagt und nicht erst nach einer gescheiterten Einrichtung.
 */
final class VmSupport
{
    /** Virtuelle Maschinen und Container */
    public const FULL = 'full';
    /** Nur Container: Der Prozessor oder der Anbieter gibt die Virtualisierung nicht her */
    public const CONTAINER = 'container';
    public const NONE = 'none';

    /** @return array{level: string, reason: string} reason ist ein Schlüssel für vms.support_*, leer bei FULL */
    public static function check(): array
    {
        $os = @parse_ini_string((string) @file_get_contents('/etc/os-release'), false, INI_SCANNER_RAW) ?: [];
        $cpu = (string) @file_get_contents('/proc/cpuinfo', false, null, 0, 65536);

        return self::decide([
            'linux' => PHP_OS_FAMILY === 'Linux',
            'container' => is_file('/run/systemd/container') || is_dir('/proc/vz') || is_file('/.dockerenv'),
            'arch' => php_uname('m'),
            'os' => (string) ($os['ID'] ?? ''),
            'version' => (string) ($os['VERSION_ID'] ?? ''),
            // Der zweite Weg gilt auch, wenn der PHP-Dienst ein eigenes /dev hat
            'kvm' => file_exists('/dev/kvm') || file_exists('/sys/class/misc/kvm'),
            'cpu' => preg_match('/^flags\s*:.*\b(vmx|svm)\b/m', $cpu) === 1,
            'rented' => preg_match('/^flags\s*:.*\bhypervisor\b/m', $cpu) === 1,
        ]);
    }

    /**
     * Rein, für Tests.
     *
     * @param array{linux: bool, container: bool, arch: string, os: string, version: string, kvm: bool, cpu: bool, rented: bool} $f
     * @return array{level: string, reason: string}
     */
    public static function decide(array $f): array
    {
        $mindestens = ['debian' => '13', 'ubuntu' => '24.04'][$f['os']] ?? null;

        return match (true) {
            $f['container'] => ['level' => self::NONE, 'reason' => 'inside'],
            !$f['linux'] || $mindestens === null || version_compare($f['version'] === '' ? '99' : $f['version'], $mindestens, '<') => ['level' => self::NONE, 'reason' => 'os'],
            !in_array($f['arch'], ['x86_64', 'aarch64'], true) => ['level' => self::NONE, 'reason' => 'arch'],
            $f['kvm'] => ['level' => self::FULL, 'reason' => ''],
            // Der Prozessor kann es, nur das Kernelmodul fehlt oder das BIOS sperrt es
            $f['cpu'] => ['level' => self::CONTAINER, 'reason' => 'module'],
            $f['rented'] || $f['arch'] === 'aarch64' => ['level' => self::CONTAINER, 'reason' => 'nested'],
            default => ['level' => self::CONTAINER, 'reason' => 'bios'],
        };
    }
}
