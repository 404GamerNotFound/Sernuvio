<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/** Stand und Stundenwerte des Erreichbarkeits-Wächters. */
final class UptimeRepository extends Repository
{
    /** @return array<string, mixed>|null */
    public function forWebsite(int $websiteId): ?array
    {
        return $this->fetchOne('SELECT * FROM website_uptime WHERE website_id = ?', [$websiteId]);
    }

    /** @return array<int, array<string, mixed>> nach Webseite */
    public function allStates(): array
    {
        $liste = [];
        foreach ($this->fetchAll('SELECT * FROM website_uptime') as $zeile) {
            $liste[(int) $zeile['website_id']] = $zeile;
        }

        return $liste;
    }

    public function setEnabled(int $websiteId, bool $an): void
    {
        $this->execute('INSERT INTO website_uptime (website_id, enabled) VALUES (?, ?)
            ON CONFLICT(website_id) DO UPDATE SET enabled = excluded.enabled', [$websiteId, $an ? 1 : 0]);
        if (!$an) {
            $this->execute("UPDATE website_uptime SET state = 'unknown', fails = 0, down_since = NULL WHERE website_id = ?", [$websiteId]);
        }
    }

    public function saveState(int $websiteId, string $state, int $fails, int $status, int $ms, string $error, ?string $downSince, string $now): void
    {
        $this->execute('INSERT INTO website_uptime (website_id, state, fails, last_check, last_status, last_ms, last_error, down_since)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON CONFLICT(website_id) DO UPDATE SET state = excluded.state, fails = excluded.fails, last_check = excluded.last_check,
                last_status = excluded.last_status, last_ms = excluded.last_ms, last_error = excluded.last_error,
                down_since = excluded.down_since',
            [$websiteId, $state, $fails, $now, $status, $ms, mb_substr($error, 0, 300), $downSince, ]);
    }

    public function addSample(int $websiteId, string $hour, bool $ok, int $ms): void
    {
        $this->execute('INSERT INTO website_uptime_hours (website_id, hour, checks, ok, ms_sum) VALUES (?, ?, 1, ?, ?)
            ON CONFLICT(website_id, hour) DO UPDATE SET checks = checks + 1, ok = ok + excluded.ok, ms_sum = ms_sum + excluded.ms_sum',
            [$websiteId, $hour, $ok ? 1 : 0, $ok ? $ms : 0]);
    }

    /** @return array{checks: int, ok: int, ms_sum: int} */
    public function totals(int $websiteId, string $sinceHour): array
    {
        $zeile = $this->fetchOne('SELECT COALESCE(SUM(checks), 0) AS checks, COALESCE(SUM(ok), 0) AS ok, COALESCE(SUM(ms_sum), 0) AS ms_sum
            FROM website_uptime_hours WHERE website_id = ? AND hour >= ?', [$websiteId, $sinceHour]) ?? [];

        return ['checks' => (int) ($zeile['checks'] ?? 0), 'ok' => (int) ($zeile['ok'] ?? 0), 'ms_sum' => (int) ($zeile['ms_sum'] ?? 0)];
    }

    /** @return list<array<string, mixed>> */
    public function hours(int $websiteId, string $sinceHour): array
    {
        return $this->fetchAll('SELECT hour, checks, ok, ms_sum FROM website_uptime_hours WHERE website_id = ? AND hour >= ? ORDER BY hour',
            [$websiteId, $sinceHour]);
    }

    public function prune(string $beforeHour): void
    {
        $this->execute('DELETE FROM website_uptime_hours WHERE hour < ?', [$beforeHour]);
    }
}
