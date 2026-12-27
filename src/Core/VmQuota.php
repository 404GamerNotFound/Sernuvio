<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\VmRepository;

/** Was ein Konto an virtuellen Maschinen belegen darf, in der Summe. 0 heißt unbegrenzt. */
final class VmQuota
{
    public const DEFAULTS = ['max_vms' => 1, 'max_vm_cpu' => 1, 'max_vm_memory_mb' => 1024, 'max_vm_disk_gb' => 20];
    public const LIMITS = ['max_vms', 'max_vm_cpu', 'max_vm_memory_mb', 'max_vm_disk_gb'];

    /** @return array<string, int> */
    public static function limit(array $user, ?array $plan): array
    {
        $aus = [];
        foreach (self::DEFAULTS as $feld => $vorgabe) {
            $aus[$feld] = (int) ($user[$feld] ?? $plan[$feld] ?? $vorgabe);
        }

        return $aus;
    }

    /** @return array<string, array<string, mixed>> */
    public static function state(array $user, ?array $plan = null): array
    {
        return QuotaTable::build(self::LIMITS, (new VmRepository())->usage((int) $user['id']), self::limit($user, $plan ?? (new PlanManager())->planOf($user)));
    }

    /** @param array{cpu: int, memory_mb: int, disk_gb: int} $vm @param int $exclude diese Maschine zählt nicht mit */
    public static function assertFits(array $user, array $vm, int $exclude = 0): void
    {
        $belegt = (new VmRepository())->usage((int) $user['id'], $exclude);
        $dazu = array_combine(self::LIMITS, [1, $vm['cpu'], $vm['memory_mb'], $vm['disk_gb']]);
        foreach (self::limit($user, (new PlanManager())->planOf($user)) as $feld => $grenze) {
            if ($grenze > 0 && $belegt[$feld] + $dazu[$feld] > $grenze) {
                throw new RuntimeException(t('games.quota_exceeded', ['resource' => t('vms.quota_' . $feld), 'used' => $belegt[$feld], 'limit' => $grenze]));
            }
        }
    }
}
