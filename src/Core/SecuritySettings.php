<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use PDOException;

/**
 * Sicherheitseinstellungen der Oberfläche (Tabelle panel_settings, Name und Wert).
 *
 * Fehlt die Tabelle, weil die Migration noch nicht lief, gilt alles als aus:
 * lieber ungeschützt als ausgesperrt, wie bei LoginGuard.
 */
final class SecuritySettings
{
    public const ADMIN_NETWORKS = 'admin_networks';
    public const REQUIRE_ADMIN_2FA = 'require_admin_2fa';
    public const ALERTS = 'security_alerts';
    public const LOGIN_ALERT = 'login_alert_threshold';
    /** Kennungen der bekannten Administratoren, für die Meldung "neuer Administrator". */
    public const KNOWN_ADMINS = 'known_admins';

    public const LOGIN_ALERT_DEFAULT = 30;

    /** @var array<string, string>|null */
    private static ?array $cache = null;

    /** @return array<string, string> */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        try {
            $zeilen = Database::connection()->query('SELECT name, value FROM panel_settings')->fetchAll();
        } catch (PDOException) {
            return self::$cache = [];
        }

        $werte = [];
        foreach ($zeilen as $zeile) {
            $werte[(string) $zeile['name']] = (string) $zeile['value'];
        }

        return self::$cache = $werte;
    }

    public static function get(string $name, string $default = ''): string
    {
        return self::all()[$name] ?? $default;
    }

    /** @param array<string, string> $values */
    public static function save(array $values): void
    {
        $statement = Database::connection()->prepare(
            'INSERT INTO panel_settings (name, value, updated_at) VALUES (?, ?, ?)
             ON CONFLICT(name) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at'
        );
        $jetzt = gmdate('Y-m-d H:i:s');
        foreach ($values as $name => $wert) {
            $statement->execute([$name, $wert, $jetzt]);
        }
        self::$cache = null;
    }

    /** @param list<string> $names */
    public static function remove(array $names): void
    {
        if ($names === []) {
            return;
        }
        $statement = Database::connection()->prepare('DELETE FROM panel_settings WHERE name = ?');
        foreach ($names as $name) {
            $statement->execute([$name]);
        }
        self::$cache = null;
    }

    /** @return list<string> */
    public static function adminNetworks(): array
    {
        return AdminNetworks::parse(self::get(self::ADMIN_NETWORKS))['networks'];
    }

    /** Darf ein Administrator von dieser Adresse aus arbeiten? Ohne Liste: ja. */
    public static function adminIpAllowed(string $ip): bool
    {
        $netze = self::adminNetworks();
        if ($netze === [] || AdminNetworks::isLoopback($ip)) {
            return true;
        }

        return AdminNetworks::contains($ip, $netze);
    }

    public static function requireAdmin2fa(): bool
    {
        return self::get(self::REQUIRE_ADMIN_2FA) === '1';
    }

    /** Sicherheitsmeldungen sind an, solange niemand sie ausschaltet. */
    public static function alertsEnabled(): bool
    {
        return self::get(self::ALERTS, '1') === '1';
    }

    /** Fehlgeschlagene Anmeldungen je Stunde, ab denen gemeldet wird. */
    public static function loginAlertThreshold(): int
    {
        $wert = (int) self::get(self::LOGIN_ALERT, (string) self::LOGIN_ALERT_DEFAULT);

        return max(5, min(100000, $wert));
    }

    /** Für Tests und nach Änderungen außerhalb von save(). */
    public static function forget(): void
    {
        self::$cache = null;
    }
}
