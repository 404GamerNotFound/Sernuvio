<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\UptimeRepository;

/**
 * Zahlen für die Übersicht einer Webseite (templates/websites/overview.php).
 *
 * Nur Rechnen mit Werten, die ohnehin gespeichert sind: Der Planer zählt Traffic, prüft die Erreichbarkeit und misst
 * die Belegung. Beim Öffnen der Seite wird nichts gemessen und nichts über das Netz geholt.
 */
final class WebsiteOverview
{
    public const UPTIME_DAYS = 30;
    public const BACKUP_DAYS = 14;

    /**
     * Summen der letzten Tage und der Vergleich der letzten sieben vollen Tage mit den sieben davor.
     *
     * @param list<array<string, mixed>> $days je Tag bytes, requests, errors; der letzte ist heute
     * @return array{requests: int, bytes: int, errors: int, error_rate: ?float, trend: ?int, today: int}
     */
    public static function traffic(array $days): array
    {
        $summe = static fn (array $teil, string $feld): int => array_sum(array_map(static fn (array $t): int => (int) $t[$feld], $teil));
        $anfragen = $summe($days, 'requests');
        $voll = array_slice($days, 0, -1); // heute ist noch nicht vorbei
        $neu = $summe(array_slice($voll, -7), 'requests');
        $alt = $summe(array_slice($voll, -14, 7), 'requests');

        return [
            'requests' => $anfragen,
            'bytes' => $summe($days, 'bytes'),
            'errors' => $summe($days, 'errors'),
            'error_rate' => $anfragen > 0 ? round($summe($days, 'errors') / $anfragen * 100, 1) : null,
            // Bei einer Handvoll Anfragen sagt ein Prozentwert nichts
            'trend' => count($voll) >= 14 && $alt >= 50 ? (int) round(($neu - $alt) / $alt * 100) : null,
            'today' => $days === [] ? 0 : (int) $days[array_key_last($days)]['requests'],
        ];
    }

    /** @return array{days: list<array{day: string, percent: ?float}>, ms: list<?float>} */
    public static function uptime(int $websiteId, int $now): array
    {
        return self::uptimeFrom(
            (new UptimeRepository())->hours($websiteId, gmdate('Y-m-d H', $now - self::UPTIME_DAYS * 86400)), $now);
    }

    /**
     * @param list<array<string, mixed>> $hours hour (UTC, "2026-12-26 13"), checks, ok, ms_sum
     * @return array{days: list<array{day: string, percent: ?float}>, ms: list<?float>}
     */
    public static function uptimeFrom(array $hours, int $now): array
    {
        $tage = [];
        $jeStunde = [];
        foreach ($hours as $z) {
            $tag = substr((string) $z['hour'], 0, 10);
            $tage[$tag][0] = ($tage[$tag][0] ?? 0) + (int) $z['checks'];
            $tage[$tag][1] = ($tage[$tag][1] ?? 0) + (int) $z['ok'];
            $jeStunde[(string) $z['hour']] = (int) $z['ok'] > 0 ? (float) round((int) $z['ms_sum'] / (int) $z['ok']) : null;
        }
        $aus = [];
        for ($i = self::UPTIME_DAYS - 1; $i >= 0; $i--) {
            $tag = gmdate('Y-m-d', $now - $i * 86400);
            [$geprueft, $gut] = $tage[$tag] ?? [0, 0];
            $aus[] = ['day' => $tag, 'percent' => $geprueft > 0 ? round($gut / $geprueft * 100, 2) : null];
        }
        $ms = [];
        for ($i = 23; $i >= 0; $i--) {
            $ms[] = $jeStunde[gmdate('Y-m-d H', $now - $i * 3600)] ?? null;
        }

        return ['days' => $aus, 'ms' => $ms];
    }

    /**
     * Größte Sicherung je Tag. Eine Lücke in der Reihe ist ein Tag ohne Sicherung.
     *
     * @param list<array<string, mixed>> $list created_at (Ortszeit), size_bytes
     * @return list<array{day: string, bytes: int}>
     */
    public static function backupDays(array $list, int $now): array
    {
        $tage = [];
        foreach ($list as $z) {
            $tag = substr((string) $z['created_at'], 0, 10);
            $tage[$tag] = max($tage[$tag] ?? 0, (int) $z['size_bytes']);
        }
        $aus = [];
        for ($i = self::BACKUP_DAYS - 1; $i >= 0; $i--) {
            $tag = date('Y-m-d', strtotime('-' . $i . ' days', $now) ?: $now);
            $aus[] = ['day' => $tag, 'bytes' => $tage[$tag] ?? 0];
        }

        return $aus;
    }

    /**
     * Ereignisse nach Zeit, das neueste zuerst.
     *
     * @param list<array{time: int, icon: string, text: string, ok: bool, url: string}> $events
     * @return list<array{time: int, icon: string, text: string, ok: bool, url: string}>
     */
    public static function recent(array $events, int $limit = 6): array
    {
        $events = array_values(array_filter($events, static fn (array $e): bool => $e['time'] > 0));
        usort($events, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return array_slice($events, 0, $limit);
    }

    /** „vor 3 Std.“, nach einem Monat das Datum. */
    public static function ago(int $time, int $now): string
    {
        $sekunden = max(0, $now - $time);

        return match (true) {
            $sekunden < 60 => t('overview.ago_now'),
            $sekunden < 3600 => t('overview.ago_minutes', ['count' => intdiv($sekunden, 60)]),
            $sekunden < 172800 => t('overview.ago_hours', ['count' => intdiv($sekunden, 3600)]),
            $sekunden < 2592000 => t('overview.ago_days', ['count' => intdiv($sekunden, 86400)]),
            default => date('d.m.Y', $time),
        };
    }
}
