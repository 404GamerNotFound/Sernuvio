<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use RuntimeException;

/**
 * Sicherung des ganzen Servers. Die Arbeit macht der root-Helfer sernuvio-serverbackup mit restic; hier stehen
 * Prüfung der Eingaben, Zeitplan und Anzeige. Zugangsdaten zum Ziel behält der Helfer, das Panel speichert sie nicht.
 */
final class ServerBackup
{
    public const HELPER = '/usr/local/sbin/sernuvio-serverbackup';
    public const ERRORS = ['busy', 'failed', 'not_configured', 'request', 'restic', 'root', 'start', 'target_endpoint', 'target_host', 'target_hostkey', 'target_key_id', 'target_missing',
        'target_path', 'target_place', 'target_port', 'target_refused', 'target_region', 'target_secret', 'target_type', 'target_user', 'unreachable', 'write'];
    public const TYPES = ['sftp', 's3', 'local'];
    /** In panel_settings: Kennung der zuletzt heruntergeladenen Wiederherstellungsdatei */
    private const RECOVERY = 'server_backup_recovery';
    /** So lange darf die letzte gute Sicherung her sein */
    private const STALE_SECONDS = 3 * 86400;

    public static function ready(): bool
    {
        return is_executable(self::HELPER);
    }

    /** @return array<string, mixed> Stand für Seite, Hinweise und Planer */
    public static function status(): array
    {
        $stand = self::normalize(self::call(['action' => 'status']));
        @file_put_contents(self::cache(), json_encode($stand), LOCK_EX);

        return $stand;
    }

    /** Stand des letzten Takts, ohne den Helfer zu fragen. @return ?array<string, mixed> */
    public static function lastStatus(): ?array
    {
        $daten = self::ready() ? json_decode((string) @file_get_contents(self::cache()), true) : null;

        return is_array($daten) ? self::normalize($daten) : null;
    }

    private static function cache(): string
    {
        return App::root() . '/storage/server-backup.json';
    }

    /**
     * Feste Typen für die Vorlage. Rein, für Tests.
     *
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function normalize(array $r): array
    {
        $z = is_array($r['target'] ?? null) ? $r['target'] : [];
        $lauf = is_array($r['run'] ?? null) ? $r['run'] : [];
        $text = static fn (array $von, string $feld): string => is_scalar($von[$feld] ?? null) ? (string) $von[$feld] : '';

        return [
            'configured' => ($r['configured'] ?? false) === true,
            'restic' => ($r['restic'] ?? false) === true,
            'enabled' => ($r['enabled'] ?? true) === true,
            'same_disk' => ($r['same_disk'] ?? false) === true,
            'hour' => max(0, min(23, (int) ($r['hour'] ?? 2))),
            'daily' => max(1, (int) ($r['daily'] ?? 7)),
            'weekly' => max(0, (int) ($r['weekly'] ?? 4)),
            'monthly' => max(0, (int) ($r['monthly'] ?? 6)),
            'recovery_id' => $text($r, 'recovery_id'),
            'public_key' => $text($r, 'public_key'),
            'target' => ['type' => in_array($z['type'] ?? '', self::TYPES, true) ? $z['type'] : 'sftp', 'host' => $text($z, 'host'), 'port' => (int) ($z['port'] ?? 22), 'user' => $text($z, 'user'),
                'path' => $text($z, 'path'), 'hostkey' => $text($z, 'hostkey'), 'endpoint' => $text($z, 'endpoint'), 'region' => $text($z, 'region'), 'key_id' => $text($z, 'key_id')],
            'run' => ['state' => in_array($lauf['state'] ?? '', ['running', 'ok', 'failed'], true) ? $lauf['state'] : '', 'started' => (int) ($lauf['started'] ?? 0), 'ok_at' => (int) ($lauf['ok_at'] ?? 0),
                'seconds' => (int) ($lauf['seconds'] ?? 0), 'added' => $text($lauf, 'added'),
                'error' => $text($lauf, 'error') === 'interrupted' ? t('server_backup.interrupted') : $text($lauf, 'error'),
                'warnings' => array_values(array_filter((array) ($lauf['warnings'] ?? []), is_string(...))),
                'snapshots' => array_values(array_map(static fn (array $s): array => ['id' => (string) ($s['id'] ?? ''), 'time' => (int) strtotime((string) ($s['time'] ?? ''))],
                    array_filter((array) ($lauf['snapshots'] ?? []), is_array(...))))],
        ];
    }

    /**
     * Auftrag aus dem Formular. Der Helfer prüft jedes Feld noch einmal.
     *
     * @param array<string, string> $i
     * @return array<string, mixed>
     */
    public static function request(array $i): array
    {
        $f = static fn (string $name): string => trim($i[$name] ?? '');
        $ziel = match ($f('type')) {
            'sftp' => ['type' => 'sftp', 'host' => strtolower($f('host')), 'port' => (int) ($f('port') === '' ? 22 : $f('port')), 'user' => $f('user'), 'path' => rtrim($f('sftp_path'), '/')],
            // Oft eingefügt wird die ganze Adresse
            's3' => ['type' => 's3', 'endpoint' => rtrim(strtolower((string) preg_replace('#^https?://#i', '', $f('endpoint'))), '/'), 'path' => trim($f('bucket'), '/'),
                'region' => $f('region') === '' ? 'us-east-1' : strtolower($f('region')), 'key_id' => $f('key_id'), 'secret' => $f('secret')],
            'local' => ['type' => 'local', 'path' => rtrim($f('local_path'), '/')],
            default => throw new RuntimeException(t('server_backup.error.target_type')),
        };

        return ['action' => 'save', 'target' => $ziel, 'hour' => (int) $f('hour'), 'daily' => (int) $f('daily'), 'weekly' => (int) $f('weekly'), 'monthly' => (int) $f('monthly'),
            'enabled' => $f('enabled') === '1'];
    }

    /** @param array<string, mixed> $auftrag aus request() */
    public static function save(array $auftrag): void
    {
        // Beim ersten Mal installiert der Helfer restic und legt die Ablage an
        self::call($auftrag, 300);
        AuditLog::record('server_backup_saved', $auftrag['target']['type'], $auftrag['target']['host'] ?? $auftrag['target']['endpoint'] ?? $auftrag['target']['path']);
    }

    /** @return array{hostkey: string, fingerprint: string} */
    public static function scan(string $host, int $port): array
    {
        $r = self::call(['action' => 'scan', 'host' => $host, 'port' => $port]);

        return ['hostkey' => (string) ($r['hostkey'] ?? ''), 'fingerprint' => (string) ($r['fingerprint'] ?? '')];
    }

    public static function createKey(): void
    {
        self::call(['action' => 'key']);
    }

    public static function start(): void
    {
        self::call(['action' => 'run']);
        AuditLog::record('server_backup_started');
    }

    /** Inhalt der Wiederherstellungsdatei: Zugangsdaten und Kennwort im Klartext. Nur nach Eingabe des eigenen Kennworts aufrufen. */
    public static function recovery(): string
    {
        $datei = (string) self::call(['action' => 'recovery'])['file'];
        SecuritySettings::save([self::RECOVERY => self::status()['recovery_id']]);
        AuditLog::record('server_backup_recovery');

        return $datei;
    }

    /** Hat jemand die passende Wiederherstellungsdatei? @param array<string, mixed> $stand */
    public static function recoverySaved(array $stand): bool
    {
        return $stand['recovery_id'] !== '' && hash_equals($stand['recovery_id'], SecuritySettings::get(self::RECOVERY));
    }

    /**
     * Ist die Sicherung dieses Tages noch offen? Holt nach, wenn der Server zur eingestellten Stunde aus war. Rein, für Tests.
     *
     * @param array<string, mixed> $stand
     */
    public static function due(array $stand, DateTimeImmutable $jetzt): bool
    {
        if (!$stand['configured'] || !$stand['enabled'] || $stand['run']['state'] === 'running') {
            return false;
        }
        $termin = $jetzt->setTime($stand['hour'], 0);

        return $stand['run']['started'] < ($termin > $jetzt ? $termin->modify('-1 day') : $termin)->getTimestamp();
    }

    /** Was stimmt nicht? Leer: alles in Ordnung. Rein, für Tests. @param array<string, mixed> $stand */
    public static function problem(array $stand, int $jetzt): string
    {
        return match (true) {
            !$stand['configured'] => '',
            $stand['run']['state'] === 'failed' => 'failed',
            $stand['enabled'] && $stand['run']['ok_at'] > 0 && $stand['run']['ok_at'] < $jetzt - self::STALE_SECONDS => 'stale',
            default => '',
        };
    }

    /** Planer, alle fünf Minuten. */
    public static function tick(DateTimeImmutable $jetzt): void
    {
        $stand = self::status();
        if (self::due($stand, $jetzt)) {
            self::call(['action' => 'run']);
        }
        if ($stand['run']['state'] !== 'running') {
            (new NotificationManager())->serverBackup(self::problem($stand, $jetzt->getTimestamp()) !== '', $stand['run']['error']);
        }
    }

    /** @param array<string, mixed> $auftrag @return array<string, mixed> */
    private static function call(array $auftrag, int $sekunden = 60): array
    {
        return RootHelper::call(self::HELPER, $auftrag, 'server_backup', self::ERRORS, $sekunden);
    }
}
