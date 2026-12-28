<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Feste Grenzen getrennter Webseiten, vom Betriebssystem durchgesetzt: Prozessor und Arbeitsspeicher über eine eigene
 * systemd-Slice (PHP, Node.js und Laravel-Dienste der Webseite zusammen), Speicherplatz über die Gruppen-Quote des
 * Dateisystems, wenn der Server sie eingerichtet hat (deploy/disk-quota.sh).
 *
 * Prozessor und Arbeitsspeicher gelten aus dem Paket sofort, auch nach einem Paketwechsel; an der Webseite lässt sich
 * abweichen. Gesetzt wird vom Planer, sobald sich etwas geändert hat (tick()).
 */
final class SiteLimits
{
    public const MIN_CPU = 5;
    public const MIN_MEMORY = 64;
    private const PER_TICK = 10;
    private const RETRY = 3600;
    /** Protokolle, Sitzungen und Zwischendateien zählen für das Dateisystem mit, für das Panel nicht. */
    private const DISK_SLACK_MB = 64;

    /**
     * Was für eine Webseite gelten soll. Rein.
     *
     * @param array<string, mixed> $site
     * @param array<string, mixed>|null $plan Paket des Besitzers
     * @return array{cpu: int, memory: int, disk: int} 0 = keine Grenze
     */
    public static function effective(array $site, ?array $plan): array
    {
        $wert = static fn (string $an, string $aus, int $min): int => ($zahl = (int) ($site[$an] ?? $plan[$aus] ?? 0)) <= 0 ? 0 : max($min, $zahl);
        // Ohne eigene Grenze darf eine Webseite allein nicht mehr belegen als das ganze Konto
        $platte = (int) ($site['quota_disk_mb'] ?? 0) ?: (int) ($plan['max_disk_mb'] ?? 0);

        return ['cpu' => min(6400, $wert('quota_cpu_percent', 'site_cpu_percent', self::MIN_CPU)), 'memory' => min(1048576, $wert('quota_memory_mb', 'site_memory_mb', self::MIN_MEMORY)),
            'disk' => $platte > 0 ? $platte + self::DISK_SLACK_MB : 0];
    }

    /** @return ?int eine Eingabe aus dem Formular: leer = aus dem Paket */
    public static function input(string $wert, int $min, int $max): ?int
    {
        return trim($wert) === '' ? null : ((int) $wert <= 0 ? 0 : min($max, max($min, (int) $wert)));
    }

    /** Vom Planer, jede Minute: Was sich geändert hat, auf den Server bringen. */
    public static function tick(): void
    {
        $webseiten = new WebsiteRepository();
        $pakete = $besitzer = [];
        foreach ((new PlanRepository())->all() as $p) {
            $pakete[(int) $p['id']] = $p;
        }
        foreach ((new UserRepository())->all() as $u) {
            $besitzer[(int) $u['id']] = Role::isAdmin((string) $u['role']) ? null : ($pakete[(int) $u['plan_id']] ?? null);
        }
        $getan = 0;
        foreach ($webseiten->all() as $site) {
            $entfernt = $site['hosting_server_id'] !== null;
            if ($site['status'] !== 'active' || (!$entfernt && !SiteIsolation::enabled($site)) || (int) $site['limits_retry_at'] > time() || (int) $site['limits_fixed'] === 1) {
                continue;
            }
            $soll = self::effective($site, $besitzer[(int) $site['owner_id']] ?? null);
            $stand = implode(' ', $soll);
            // Nie gesetzt und nichts verlangt: der Dienst behält seine Vorgabe
            if ($site['limits_applied'] === $stand || ($site['limits_applied'] === '' && $stand === '0 0 0')) {
                continue;
            }
            try {
                if ($entfernt) {
                    ClusterHosting::request($site, 'site-limits', $soll);
                } else {
                    (new SiteIsolation())->run($site, 'limits', $soll);
                }
                $webseiten->limitsApplied((int) $site['id'], $stand, 0);
            } catch (Throwable $fehler) {
                // Ein Hosting-Server mit älterer Fassung kennt den Auftrag nicht: stündlich wieder versuchen
                $webseiten->limitsApplied((int) $site['id'], (string) $site['limits_applied'], time() + self::RETRY);
                error_log('Grenzen für ' . $site['domain'] . ': ' . $fehler->getMessage());
            }
            if (++$getan >= self::PER_TICK) {
                return;
            }
        }
    }

    /**
     * Was die Webseite gerade braucht, aus der cgroup. Null, wenn es dort nichts gibt.
     *
     * @param array<string, mixed> $site
     * @return array{memory: int, killed: int, throttled: float}|null killed: wegen Speichermangel beendet; throttled: Anteil gebremster Zeitscheiben
     */
    public static function usage(array $site): ?array
    {
        if (($site['hosting_server_id'] ?? null) !== null || !SiteIsolation::enabled($site)) {
            return null;
        }
        $ordner = '/sys/fs/cgroup/sernuvio.slice/sernuvio-' . SiteIsolation::account($site) . '.slice/';
        $speicher = @file_get_contents($ordner . 'memory.current');
        if ($speicher === false) {
            return null;
        }
        $lies = static function (string $datei, string $name) use ($ordner): int {
            return preg_match('/^' . $name . ' (\d+)$/m', (string) @file_get_contents($ordner . $datei), $treffer) === 1 ? (int) $treffer[1] : 0;
        };
        $perioden = $lies('cpu.stat', 'nr_periods');

        return ['memory' => (int) $speicher, 'killed' => $lies('memory.events', 'oom_kill'), 'throttled' => $perioden > 0 ? 100 * $lies('cpu.stat', 'nr_throttled') / $perioden : 0.0];
    }

    /** Setzt das Dateisystem die Grenzen durch? Merkt sich deploy/disk-quota.sh. */
    public static function diskEnforced(): bool
    {
        return is_file('/etc/sernuvio/disk-quota');
    }
}
