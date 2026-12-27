<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GameServerRepository;

final class GameQuota
{
    public const DEFAULTS = ['max_games' => 1, 'max_game_memory_mb' => 1024, 'max_game_disk_mb' => 3072, 'max_game_cpu_percent' => 100];
    public const LIMITS = ['max_games', 'max_game_memory_mb', 'max_game_disk_mb', 'max_game_cpu_percent'];

    public static function limit(array $user, ?array $plan): array
    {
        $values = [];
        foreach (self::DEFAULTS as $field => $default) {
            $values[$field] = (int) ($user[$field] ?? $plan[$field] ?? $default);
        }

        return $values;
    }

    public static function state(array $user, ?array $plan = null): array
    {
        $used = self::usage((int) $user['id'], 0, true);

        return QuotaTable::build(self::LIMITS, $used, self::limit($user, $plan ?? (new PlanManager())->planOf($user)));
    }

    /**
     * Vorgaben und Obergrenzen für das Formular zum Anlegen.
     *
     * @param array<string, array<string, mixed>> $quota aus state(), leer für Administratoren
     * @return array{memory: int, disk: int, cpu: int, memory_max: ?int, disk_max: ?int, cpu_max: int, fits: bool}
     */
    public static function form(array $quota, bool $admin): array
    {
        $frei = static fn (string $feld): ?int => empty($quota[$feld]['limit']) ? null : max(0, $quota[$feld]['limit'] - $quota[$feld]['used']);
        $memory = $admin ? 2048 : min(1024, $frei('max_game_memory_mb') ?? PHP_INT_MAX);
        $disk = $admin ? 10240 : min(3072, $frei('max_game_disk_mb') ?? PHP_INT_MAX);
        $cpu = min(10000, $frei('max_game_cpu_percent') ?? 10000);

        return ['memory' => $memory, 'disk' => $disk, 'cpu' => min(100, $cpu), 'memory_max' => $frei('max_game_memory_mb'), 'disk_max' => $frei('max_game_disk_mb'),
            'cpu_max' => $cpu, 'fits' => $admin || (($frei('max_games') ?? 1) > 0 && $memory >= 256 && $disk >= 512 && $cpu > 0)];
    }

    public static function assertFits(array $user, array $record, int $exclude = 0): void
    {
        $plan = (new PlanManager())->planOf($user);
        $usage = self::usage((int) $user['id'], $exclude, $exclude > 0);
        $requested = self::resources($record);
        foreach (self::limit($user, $plan) as $field => $limit) {
            if ($limit > 0 && $usage[$field] + $requested[$field] > $limit) {
                throw new RuntimeException(t('games.quota_exceeded', [
                    'resource' => t('games.quota_' . $field), 'used' => $usage[$field], 'limit' => $limit,
                ]));
            }
        }
    }

    private static function usage(int $owner, int $exclude, bool $includePending): array
    {
        $repo = new GameServerRepository();
        $used = $repo->usage($owner, $exclude);
        $pending = $includePending ? $repo->pending($owner) : null;
        if ($pending !== null) {
            $record = json_decode($pending['record'], true, 16, JSON_THROW_ON_ERROR);
            foreach (self::resources($record) as $field => $amount) {
                $used[$field] += $amount;
            }
        }

        return $used;
    }

    private static function resources(array $record): array
    {
        return array_combine(self::LIMITS, [1, (int) $record['memory_mb'], (int) $record['disk_mb'], (int) $record['cpu_percent']]);
    }
}
