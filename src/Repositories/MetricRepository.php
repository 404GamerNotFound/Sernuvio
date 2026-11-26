<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Database;
use Sernuvio\Core\Repository;
use Throwable;

/** Messwerte des Servers und Traffic je Webseite. */
final class MetricRepository extends Repository
{
    // --- Server ------------------------------------------------------------

    /** @param array<string, mixed> $werte */
    public function addSample(array $werte): int
    {
        return $this->insert(
            'INSERT INTO metric_samples
                (taken_at, load1, load5, load15, cores, cpu_percent,
                 mem_total, mem_used, mem_cached, swap_total, swap_used,
                 disk_total, disk_used, net_rx, net_tx, processes, uptime)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                (string) $werte['taken_at'],
                $werte['load1'] ?? null,
                $werte['load5'] ?? null,
                $werte['load15'] ?? null,
                $werte['cores'] ?? null,
                $werte['cpu_percent'] ?? null,
                $werte['mem_total'] ?? null,
                $werte['mem_used'] ?? null,
                $werte['mem_cached'] ?? null,
                $werte['swap_total'] ?? null,
                $werte['swap_used'] ?? null,
                $werte['disk_total'] ?? null,
                $werte['disk_used'] ?? null,
                $werte['net_rx'] ?? null,
                $werte['net_tx'] ?? null,
                $werte['processes'] ?? null,
                $werte['uptime'] ?? null,
            ]
        );
    }

    public function latest(): ?array
    {
        return $this->fetchOne('SELECT * FROM metric_samples ORDER BY id DESC LIMIT 1');
    }

    /**
     * Messwerte seit einem Zeitpunkt, älteste zuerst — so, wie eine Kurve
     * gezeichnet wird.
     *
     * @return list<array<string, mixed>>
     */
    public function since(string $zeitpunkt, int $limit = 2000): array
    {
        return $this->fetchAll(
            'SELECT * FROM metric_samples WHERE taken_at >= ? ORDER BY taken_at LIMIT '
                . max(1, min(20000, $limit)),
            [$zeitpunkt]
        );
    }

    public function countSamples(): int
    {
        $zeile = $this->fetchOne('SELECT COUNT(*) AS anzahl FROM metric_samples');

        return (int) ($zeile['anzahl'] ?? 0);
    }

    public function pruneSamples(string $aelterAls): int
    {
        return $this->execute('DELETE FROM metric_samples WHERE taken_at < ?', [$aelterAls]);
    }

    // --- Traffic je Webseite ------------------------------------------------

    public function trafficPosition(int $websiteId, string $path): ?array
    {
        return $this->fetchOne(
            'SELECT device, inode, byte_offset, revision FROM website_traffic_positions
             WHERE website_id = ? AND log_path = ?',
            [$websiteId, $path]
        );
    }

    /**
     * Commits the counters only if no other collector has advanced this log.
     *
     * @param array<string, array{bytes: int, requests: int, errors: int}> $days
     */
    public function recordTraffic(
        int $websiteId,
        string $path,
        int $device,
        int $inode,
        int $offset,
        ?int $revision,
        array $days,
        string $now
    ): bool {
        $db = Database::connection();
        $db->beginTransaction();

        try {
            $updated = $revision === null
                ? $this->execute(
                    'INSERT INTO website_traffic_positions (website_id, log_path, device, inode, byte_offset, revision)
                     VALUES (?, ?, ?, ?, ?, 1) ON CONFLICT (website_id, log_path) DO NOTHING',
                    [$websiteId, $path, $device, $inode, $offset]
                )
                : $this->execute(
                    'UPDATE website_traffic_positions SET device = ?, inode = ?, byte_offset = ?, revision = revision + 1
                     WHERE website_id = ? AND log_path = ? AND revision = ?',
                    [$device, $inode, $offset, $websiteId, $path, $revision]
                );

            if ($updated === 0) {
                $db->rollBack();

                return false;
            }

            foreach ($days as $day => $traffic) {
                $this->addTraffic($websiteId, $day, $traffic['bytes'], $traffic['requests'], $traffic['errors'], $now);
            }

            $db->commit();

            return true;
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** Zählt zu einem Tag hinzu. Gibt es die Zeile noch nicht, entsteht sie. */
    private function addTraffic(
        int $websiteId,
        string $tag,
        int $bytes,
        int $requests,
        int $errors,
        string $jetzt
    ): void {
        $this->execute(
            'INSERT INTO website_traffic (website_id, day, bytes, requests, errors, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (website_id, day) DO UPDATE SET
                 bytes = bytes + excluded.bytes,
                 requests = requests + excluded.requests,
                 errors = errors + excluded.errors,
                 updated_at = excluded.updated_at',
            [$websiteId, $tag, $bytes, $requests, $errors, $jetzt]
        );
    }

    /** @return list<array<string, mixed>> */
    public function trafficBetween(int $websiteId, string $von, string $bis): array
    {
        return $this->fetchAll(
            'SELECT * FROM website_traffic WHERE website_id = ? AND day >= ? AND day <= ? ORDER BY day',
            [$websiteId, $von, $bis]
        );
    }

    /** @return array{bytes: int, requests: int, errors: int} */
    public function trafficSum(int $websiteId, string $von, string $bis): array
    {
        $zeile = $this->fetchOne(
            'SELECT COALESCE(SUM(bytes), 0) AS bytes,
                    COALESCE(SUM(requests), 0) AS requests,
                    COALESCE(SUM(errors), 0) AS errors
             FROM website_traffic WHERE website_id = ? AND day >= ? AND day <= ?',
            [$websiteId, $von, $bis]
        );

        return [
            'bytes' => (int) ($zeile['bytes'] ?? 0),
            'requests' => (int) ($zeile['requests'] ?? 0),
            'errors' => (int) ($zeile['errors'] ?? 0),
        ];
    }

    /**
     * Traffic aller Webseiten in einem Zeitraum, die stärkste zuerst.
     *
     * @return list<array<string, mixed>>
     */
    public function trafficByWebsite(string $von, string $bis, int $limit = 10): array
    {
        return $this->fetchAll(
            'SELECT t.website_id, w.name, w.domain,
                    SUM(t.bytes) AS bytes, SUM(t.requests) AS requests, SUM(t.errors) AS errors
             FROM website_traffic t JOIN websites w ON w.id = t.website_id
             WHERE t.day >= ? AND t.day <= ?
             GROUP BY t.website_id
             ORDER BY bytes DESC
             LIMIT ' . max(1, min(100, $limit)),
            [$von, $bis]
        );
    }

    /** Summe über alle Webseiten je Tag, für die Kurve auf der Leistungsseite. */
    public function trafficPerDay(string $von, string $bis): array
    {
        return $this->fetchAll(
            'SELECT day, SUM(bytes) AS bytes, SUM(requests) AS requests, SUM(errors) AS errors
             FROM website_traffic WHERE day >= ? AND day <= ?
             GROUP BY day ORDER BY day',
            [$von, $bis]
        );
    }

    public function pruneTraffic(string $aelterAls): int
    {
        return $this->execute('DELETE FROM website_traffic WHERE day < ?', [$aelterAls]);
    }
}
