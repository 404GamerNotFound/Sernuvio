<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Hochgeladene Ordner für das Panel wieder beschreibbar machen. SFTP-Programme legen Ordner meist mit 0755 an; dann darf
 * nur das Konto der Webseite hinein schreiben. Ändern kann das nur der Besitzer, deshalb läuft es über sernuvio-sitetool
 * im Konto der Webseite. Was für die Gruppe gar nicht lesbar ist (0600, 0700), bleibt so: Dort liegen oft Schlüssel.
 */
final class FileAccess
{
    private const HELPER = '/usr/local/sbin/sernuvio-sitetool';

    public static function available(): bool
    {
        return is_file(self::HELPER) && is_executable(self::HELPER);
    }

    /**
     * @param array<string, mixed> $website
     * @return array{changed: int, left: int, example: string} left: gehört jemand anderem, etwa root
     */
    public static function repair(array $website): array
    {
        if (!self::available() || ($website['hosting_server_id'] ?? null) !== null) {
            throw new RuntimeException(t('files.repair_unavailable'));
        }
        $lauf = ProcessRunner::run(['sudo', '-n', self::HELPER], null, [
            'SERNUVIO_SITETOOL' => json_encode([
                'action' => 'files-access',
                'id' => (int) $website['id'],
                'domain' => SiteIsolation::origin($website),
                'host' => (string) $website['domain'],
                'scope' => SiteIsolation::enabled($website) ? 'site' : 'web',
                'root' => (string) $website['document_root'],
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin',
        ], 120, 65536, t('files.repair_unavailable'));

        return self::parse($lauf['code'], $lauf['output']);
    }

    /** @return array{changed: int, left: int, example: string} */
    public static function parse(int $code, string $output): array
    {
        $stelle = strrpos($output, PackageJobs::MARKER);
        $daten = $stelle === false ? null : json_decode(strtok(substr($output, $stelle + strlen(PackageJobs::MARKER)), "\n") ?: '', true);
        if ($code !== 0 || !is_array($daten['access'] ?? null)) {
            throw new RuntimeException(t('files.repair_failed') . ' ' . mb_substr(trim($stelle === false ? $output : substr($output, 0, $stelle)), 0, 300));
        }

        return ['changed' => (int) ($daten['access']['changed'] ?? 0), 'left' => (int) ($daten['access']['left'] ?? 0),
            'example' => (string) ($daten['access']['example'] ?? '')];
    }
}
