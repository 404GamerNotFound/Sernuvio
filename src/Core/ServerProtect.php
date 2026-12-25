<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** Fail2ban und automatische Sicherheitsupdates über den root-Helfer sernuvio-protect. */
final class ServerProtect
{
    public const HELPER = '/usr/local/sbin/sernuvio-protect';
    /** Dieselbe Liste prüft der Helfer. */
    public const TIMES = ['10m', '30m', '1h', '6h', '1d', '1w'];
    public const MIN_RETRY = 3;
    public const MAX_RETRY = 20;
    public const ERRORS = ['config', 'network', 'no_updates', 'not_effective', 'not_running', 'reload', 'request', 'root',
        'unban', 'write'];

    /** @return array<string, mixed> der Stand nach dem Auftrag, siehe normalize() */
    public static function status(): array
    {
        return self::call(['action' => 'status']);
    }

    /** @return array<string, mixed> */
    public static function unban(string $ip): array
    {
        return self::call(['action' => 'unban', 'ip' => $ip]);
    }

    /** @param list<string> $ignore @return array<string, mixed> */
    public static function saveBans(string $bantime, string $findtime, int $maxretry, array $ignore): array
    {
        return self::call(['action' => 'fail2ban', 'bantime' => $bantime, 'findtime' => $findtime,
            'maxretry' => $maxretry, 'ignore' => $ignore]);
    }

    /** @return array<string, mixed> */
    public static function setUpdates(bool $enabled): array
    {
        return self::call(['action' => 'updates', 'enabled' => $enabled]);
    }

    /**
     * @param array<string, mixed> $daten Antwort des Helfers
     * @return array{installed: bool, running: bool, jails: list<array{name: string, failed: int, banned: int, total: int, ips: list<string>}>,
     *               bantime: string, findtime: string, maxretry: int, ignore: list<string>, ignore_base: list<string>,
     *               updates: ?bool, reboot: bool}
     */
    public static function normalize(array $daten): array
    {
        $texte = static fn (mixed $liste): array => is_array($liste) ? array_values(array_filter($liste, 'is_string')) : [];
        $jails = [];
        foreach (is_array($daten['jails'] ?? null) ? $daten['jails'] : [] as $jail) {
            if (is_array($jail) && is_string($jail['name'] ?? null)) {
                $jails[] = ['name' => $jail['name'], 'failed' => (int) ($jail['failed'] ?? 0),
                    'banned' => (int) ($jail['banned'] ?? 0), 'total' => (int) ($jail['total'] ?? 0),
                    'ips' => array_values(array_filter($texte($jail['ips'] ?? null),
                        static fn (string $ip): bool => filter_var($ip, FILTER_VALIDATE_IP) !== false))];
            }
        }

        return [
            'installed' => ($daten['installed'] ?? false) === true,
            'running' => ($daten['running'] ?? false) === true,
            'jails' => $jails,
            'bantime' => (string) ($daten['bantime'] ?? ''),
            'findtime' => (string) ($daten['findtime'] ?? ''),
            'maxretry' => (int) ($daten['maxretry'] ?? 0),
            'ignore' => $texte($daten['ignore'] ?? null),
            'ignore_base' => $texte($daten['ignore_base'] ?? null),
            'updates' => is_bool($daten['updates'] ?? null) ? $daten['updates'] : null,
            'reboot' => ($daten['reboot'] ?? false) === true,
        ];
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag): array
    {
        if (!is_file(self::HELPER)) {
            throw new RuntimeException(t('protect.error.missing'));
        }
        $ergebnis = ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            ['SERNUVIO_PROTECT' => json_encode($auftrag, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 60, 1048576, t('protect.error.unknown'));
        $daten = NodeApps::lastJson($ergebnis['output']);
        $fehler = (string) ($daten['error'] ?? '');
        if ($ergebnis['code'] !== 0 || $fehler !== '' || !isset($daten['installed'])) {
            throw new RuntimeException(t('protect.error.' . (in_array($fehler, self::ERRORS, true) ? $fehler : 'unknown')));
        }

        return self::normalize($daten);
    }
}
