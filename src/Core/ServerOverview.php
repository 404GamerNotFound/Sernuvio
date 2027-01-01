<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/** Read-only capacity overview for the dashboard. */
final class ServerOverview
{
    public const WARNING_PERCENT = 75;
    public const CRITICAL_PERCENT = 90;

    public static function current(): array
    {
        $topology = ['name' => gethostname() ?: 'Sernuvio', 'peers' => []];
        $local = [];

        try {
            $topology = ['peers' => ClusterOverview::peers()] + SyncStatus::overview();
        } catch (RuntimeException) {
            // The dashboard also has to work while the sync schema is being installed.
        }

        try {
            $local = SyncStatus::values((new MonitorManager())->current());
        } catch (RuntimeException) {
            // Cached peer readings remain available when local measurement fails.
        }

        return self::summarize($topology['name'], $local, $topology['peers'], time());
    }

    /**
     * @param array<string, int|float|null> $localValues
     * @param list<array{name: string, status: ?array{taken_at: int, values: array<string, int|float|null>}}> $peers
     */
    public static function summarize(string $localName, array $localValues, array $peers, int $now): array
    {
        $nodes = [
            ['name' => $localName, 'status' => ['taken_at' => $now, 'values' => $localValues]],
            ...$peers,
        ];
        $totals = array_fill_keys(['cpu', 'memory', 'disk'], ['used' => 0, 'total' => 0, 'count' => 0]);
        $servers = [];
        $alerts = [];
        $current = 0;

        foreach ($nodes as $index => $node) {
            $status = $node['status'];
            $stale = $status !== null && $status['taken_at'] < $now - SyncStatus::FRESH_SECONDS;
            $values = $stale ? [] : ($status['values'] ?? []);
            $cpu = $values['cpu_percent'] ?? null;
            $cpu = $cpu !== null && $cpu >= 0 && $cpu <= 100 ? $cpu : null;
            $cores = (int) ($values['cores'] ?? 0);
            $memory = self::capacity($values['mem_used'] ?? null, $values['mem_total'] ?? null);
            $disk = self::capacity($values['disk_used'] ?? null, $values['disk_total'] ?? null);

            $shares = [
                'cpu' => $cpu === null || $cores <= 0 ? null : ['used' => $cpu / 100 * $cores, 'total' => $cores],
                'memory' => $memory,
                'disk' => $disk,
            ];
            $percent = [
                'cpu' => $cpu === null ? null : round($cpu, 1),
                'memory' => $memory['percent'] ?? null,
                'disk' => $disk['percent'] ?? null,
            ];
            $hasReading = $cpu !== null || $memory !== null || $disk !== null;
            $current += (int) $hasReading;
            $servers[] = [
                'name' => $node['name'],
                'local' => $index === 0,
                'state' => $stale ? 'stale' : ($hasReading ? 'current' : 'pending'),
                'percent' => $percent,
                'values' => $values,
                'free' => [
                    'memory' => $memory === null ? null : $memory['total'] - $memory['used'],
                    'disk' => $disk === null ? null : $disk['total'] - $disk['used'],
                ],
            ];

            foreach ($shares as $resource => $share) {
                if ($share !== null) {
                    $totals[$resource]['used'] += $share['used'];
                    $totals[$resource]['total'] += $share['total'];
                    $totals[$resource]['count']++;
                }
                $value = $percent[$resource];
                if ($value !== null && $value >= self::WARNING_PERCENT) {
                    $alerts[] = ['name' => $node['name'], 'resource' => $resource, 'percent' => $value];
                }
            }
        }

        foreach ($totals as &$total) {
            $total['percent'] = $total['total'] > 0 ? round($total['used'] / $total['total'] * 100, 1) : null;
        }
        unset($total);
        usort($alerts, static fn (array $a, array $b): int => $b['percent'] <=> $a['percent']);

        return ['totals' => $totals, 'servers' => $servers, 'current' => $current, 'alerts' => $alerts];
    }

    /** @return array{used: int, total: int, percent: float}|null */
    private static function capacity(int|float|null $used, int|float|null $total): ?array
    {
        if ($used === null || $used < 0 || $total === null || $total < 1 || $used > $total) {
            return null;
        }

        return ['used' => (int) $used, 'total' => (int) $total, 'percent' => percent_of((int) $used, (int) $total)];
    }
}
