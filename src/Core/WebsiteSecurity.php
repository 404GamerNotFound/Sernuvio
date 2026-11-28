<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Sicherheitsempfehlungen für eine Webseite, abgeleitet aus ihrer Einrichtung.
 *
 * Zwei Schritte: WebsiteController sammelt die Fakten (was eingeschaltet ist,
 * wie alt die letzte Sicherung ist, welche PHP-Version läuft), advise() macht
 * daraus die Empfehlungen. advise() ist rein, damit die Tests jede Regel ohne
 * Server prüfen können.
 *
 * Ein Fakt, der fehlt (null), heißt "unbekannt" und erzeugt keine Empfehlung:
 * lieber nichts sagen als etwas Falsches.
 */
final class WebsiteSecurity
{
    public const HIGH = 'high';
    public const MEDIUM = 'medium';
    public const LOW = 'low';

    private const ORDER = [self::HIGH => 0, self::MEDIUM => 1, self::LOW => 2];

    /** Ab so vielen Tagen ohne neue Sicherung wird es eine Empfehlung. */
    public const BACKUP_MAX_AGE_DAYS = 7;

    /**
     * @param array<string, mixed> $f Fakten, siehe WebsiteController::sicherheitsFakten()
     * @return list<array{level: string, key: string, params: array<string, string>, tab: string}>
     *         key ist der Übersetzungsschlüssel ohne Präfix websec., tab der Reiter für die Abhilfe
     */
    public static function advise(array $f): array
    {
        $aus = [];
        $add = static function (string $stufe, string $schluessel, string $reiter, array $werte = []) use (&$aus): void {
            $aus[] = ['level' => $stufe, 'key' => $schluessel, 'params' => array_map('strval', $werte), 'tab' => $reiter];
        };

        // Gesperrte Webseiten liefern nichts aus; was dort fehlt, ist kein offenes Risiko
        if (($f['status'] ?? 'active') !== 'active') {
            return [];
        }

        // Verschlüsselung
        if (($f['ssl_enabled'] ?? null) === false) {
            $add(self::HIGH, 'ssl_off', 'ssl');
        } elseif (($f['ssl_enabled'] ?? null) === true) {
            $zustand = $f['cert_state'] ?? null;
            if ($zustand === 'none') {
                $add(self::HIGH, 'cert_missing', 'ssl');
            } elseif ($zustand === 'expired') {
                $add(self::HIGH, 'cert_expired', 'ssl');
            } elseif ($zustand === 'expiring') {
                $add(self::MEDIUM, 'cert_expiring', 'ssl', ['days' => (int) ($f['cert_days'] ?? 0)]);
            }
            if (($f['cert_covers'] ?? true) === false && in_array($zustand, ['valid', 'expiring'], true)) {
                $add(self::MEDIUM, 'cert_names', 'ssl');
            }
        }

        // Webserver-Konfiguration: ältere Fassungen kennen u. a. die Sperre für .git und .env nicht
        if (($f['vhost_managed'] ?? false) === true && ($f['vhost_status'] ?? null) === VhostManager::STATUS_OUTDATED) {
            $add(self::MEDIUM, 'vhost_outdated', 'webserver');
        }

        // PHP
        $phase = $f['php_phase'] ?? null;
        if ($phase === PhpReleases::EOL) {
            $add(self::HIGH, 'php_eol', 'php', ['version' => (string) ($f['php_version'] ?? '')]);
        } elseif ($phase === PhpReleases::SECURITY) {
            $add(self::LOW, 'php_security', 'php', ['version' => (string) ($f['php_version'] ?? '')]);
        }
        if (($f['display_errors'] ?? false) === true) {
            $add(self::MEDIUM, 'display_errors', 'php');
        }

        // Trennung von anderen Webseiten
        if (($f['isolated'] ?? null) === false) {
            if (($f['isolation_available'] ?? false) === true) {
                $add(self::MEDIUM, 'not_isolated', 'access');
            } elseif (($f['fpm_pool'] ?? null) === false) {
                $add(self::LOW, 'no_fpm_pool', 'php');
            }
        }

        // Webanwendungsfirewall
        if (($f['waf_available'] ?? false) === true) {
            $modus = $f['waf_mode'] ?? Waf::OFF;
            if ($modus === Waf::OFF) {
                $add(self::MEDIUM, 'waf_off', 'settings');
            } elseif ($modus === Waf::DETECT) {
                $add(self::LOW, 'waf_detect', 'settings');
            }
        }

        // Sicherungen
        if (($f['backups_enabled'] ?? false) === true) {
            $alter = $f['backup_age_days'] ?? null;
            $plan = (string) ($f['backup_schedule'] ?? '');
            if (($f['backup_count'] ?? 0) === 0) {
                $add(self::HIGH, 'no_backup', 'backups');
            } elseif ($plan === '' && is_int($alter) && $alter > self::BACKUP_MAX_AGE_DAYS) {
                $add(self::MEDIUM, 'backup_old', 'backups', ['days' => $alter]);
            }
            if ($plan === '') {
                $add(self::MEDIUM, 'no_schedule', 'backups');
            }
            if (($f['backup_offsite'] ?? null) === false) {
                $add(self::LOW, 'no_offsite', 'backups');
            }
        }

        // Zugänge
        if ((int) ($f['ftp_credentials'] ?? 0) > 0) {
            $add(self::LOW, 'ftp', 'access', ['count' => (int) $f['ftp_credentials']]);
        }
        if (($f['owner_2fa'] ?? null) === false) {
            $add(self::LOW, 'owner_no_2fa', '');
        }

        usort($aus, static fn (array $a, array $b): int => self::ORDER[$a['level']] <=> self::ORDER[$b['level']]);

        return $aus;
    }

    /** Wie viele Empfehlungen sind wichtig genug für ein Abzeichen am Reiter? */
    public static function urgent(array $empfehlungen): int
    {
        return count(array_filter($empfehlungen, static fn (array $e): bool => $e['level'] !== self::LOW));
    }
}
