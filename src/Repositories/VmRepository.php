<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Virtuelle Maschinen: wem sie gehören und wie groß sie sind. */
final class VmRepository extends Repository
{
    private const SELECT = 'SELECT v.*, u.email AS owner_email, u.name AS owner_name FROM vms v LEFT JOIN users u ON u.id = v.owner_id';

    /** @return list<array<string, mixed>> null: alle, sonst nur die des Kontos */
    public function all(?int $ownerId = null): array
    {
        return $ownerId === null ? $this->fetchAll(self::SELECT . ' ORDER BY v.name, v.id')
            : $this->fetchAll(self::SELECT . ' WHERE v.owner_id = ? ORDER BY v.name, v.id', [$ownerId]);
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne(self::SELECT . ' WHERE v.id = ?', [$id]);
    }

    public function hasOwned(int $userId): bool
    {
        return $this->fetchOne('SELECT 1 FROM vms WHERE owner_id = ? LIMIT 1', [$userId]) !== null;
    }

    /** @return array<string, int> Felder wie VmQuota::LIMITS */
    public function usage(int $ownerId, int $exclude = 0): array
    {
        return array_map('intval', (array) $this->fetchOne(
            'SELECT COUNT(*) AS max_vms, COALESCE(SUM(cpu), 0) AS max_vm_cpu, COALESCE(SUM(memory_mb), 0) AS max_vm_memory_mb,
                COALESCE(SUM(disk_gb), 0) AS max_vm_disk_gb FROM vms WHERE owner_id = ? AND id <> ?',
            [$ownerId, $exclude]
        ));
    }

    /** @param int $minId Nummern, die es auf dem Server schon gibt, werden übersprungen. @param array<string, mixed> $vm */
    public function create(array $vm, ?int $ownerId, int $minId): int
    {
        $naechste = max($minId, (int) ($this->fetchOne('SELECT COALESCE(MAX(id), 0) AS n FROM vms')['n'] ?? 0)) + 1;
        $this->insert('INSERT INTO vms (id, owner_id, name, type, image, cpu, memory_mb, disk_gb) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$naechste, $ownerId, $vm['name'], $vm['type'], $vm['image'], $vm['cpu'], $vm['memory_mb'], $vm['disk_gb']]);

        return $naechste;
    }

    public function resize(int $id, int $cpu, int $memoryMb, int $diskGb): void
    {
        $this->execute('UPDATE vms SET cpu = ?, memory_mb = ?, disk_gb = ? WHERE id = ?', [$cpu, $memoryMb, $diskGb, $id]);
    }

    public function rename(int $id, string $name, ?int $ownerId): void
    {
        $this->execute('UPDATE vms SET name = ?, owner_id = ? WHERE id = ?', [$name, $ownerId, $id]);
    }

    public function setImage(int $id, string $type, string $image): void
    {
        $this->execute('UPDATE vms SET type = ?, image = ? WHERE id = ?', [$type, $image, $id]);
    }

    public function markDeleting(int $id, bool $deleting = true): void
    {
        $this->execute('UPDATE vms SET deleting = ? WHERE id = ?', [$deleting ? 1 : 0, $id]);
    }

    public function delete(int $id): void
    {
        $this->execute('DELETE FROM vms WHERE id = ?', [$id]);
    }

    /** Wie viele es sind, für die Meldung an sernuvio.de (UsageReport). */
    public function total(): int
    {
        return (int) $this->fetchOne('SELECT COUNT(*) AS n FROM vms WHERE deleting = 0')['n'];
    }
}
