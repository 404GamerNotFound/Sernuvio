<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\GameQuota;
use Sernuvio\Core\VmQuota;
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\Repository;

/**
 * Pakete: benannte Kontingente für ein Benutzerkonto.
 *
 * @see database/migrations/019_plans.sql
 */
final class PlanRepository extends Repository
{
    /** Alle Felder, die ein Paket ausmachen — ohne id, name, description. */
    /** Preisfelder. Beträge in ganzen Cent, Steuersatz in Hundertstel Prozent. */
    public const PRICES = ['price_monthly_cents', 'price_yearly_cents', 'setup_cents', 'vat_percent'];

    public const LIMITS = [
        'max_websites', 'max_databases', 'max_credentials', 'max_tasks',
        'max_disk_mb', 'max_traffic_mb',
        'site_disk_mb', 'site_db_mb', 'site_traffic_mb',
        'site_databases', 'site_credentials', 'site_tasks',
        'site_cpu_percent', 'site_memory_mb',
        ...GameQuota::LIMITS,
        ...VmQuota::LIMITS,
        ...MailQuota::LIMITS,
    ];

    /**
     * Alle Pakete, mit der Zahl der Konten, die daran hängen.
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->fetchAll(
            'SELECT p.*, (SELECT COUNT(*) FROM users u WHERE u.plan_id = p.id) AS user_count
             FROM plans p
             ORDER BY p.sort_order, p.name'
        );
    }

    public function find(int $id): ?array
    {
        return $this->fetchOne(
            'SELECT p.*, (SELECT COUNT(*) FROM users u WHERE u.plan_id = p.id) AS user_count
             FROM plans p WHERE p.id = ?',
            [$id]
        );
    }

    public function findByName(string $name): ?array
    {
        return $this->fetchOne('SELECT * FROM plans WHERE name = ?', [$name]);
    }

    /** @param array<string, int> $limits */
    public function create(string $name, string $description, int $sortOrder, array $limits): int
    {
        $spalten = array_merge(['name', 'description', 'sort_order'], self::LIMITS);
        $werte = array_merge([$name, $description, $sortOrder], $this->werteInReihenfolge($limits));

        return $this->insert(
            'INSERT INTO plans (' . implode(', ', $spalten) . ')
             VALUES (' . implode(', ', array_fill(0, count($spalten), '?')) . ')',
            $werte
        );
    }

    /** @param array<string, int> $limits */
    public function update(int $id, string $name, string $description, int $sortOrder, array $limits): bool
    {
        $zuweisungen = array_map(static fn (string $feld): string => $feld . ' = ?', self::LIMITS);
        $werte = array_merge(
            [$name, $description, $sortOrder],
            $this->werteInReihenfolge($limits),
            [$id]
        );

        return $this->execute(
            'UPDATE plans SET name = ?, description = ?, sort_order = ?, '
            . implode(', ', $zuweisungen) . ' WHERE id = ?',
            $werte
        ) > 0;
    }

    /**
     * Löscht ein Paket. Die Konten daran verlieren nur das Paket, nicht sich
     * selbst — deshalb hier erst das Feld leeren und dann löschen, statt sich
     * auf ON DELETE SET NULL zu verlassen: unter SQLite greift das nur bei
     * eingeschalteten Fremdschlüsseln.
     */
    /**
     * Preise eines Pakets setzen.
     *
     * Getrennt von den Grenzen, weil die Regeln andere sind: 0 heißt bei
     * einer Grenze „keine Grenze", bei einem Preis aber „kostenlos". Und
     * eine Preisänderung wirkt nie rückwirkend — was ein Kunde gebucht hat,
     * steht als Kopie in seinem Vertrag.
     *
     * @param array<string, int> $preise
     */
    public function setPrices(int $id, string $waehrung, array $preise, bool $buchbar): bool
    {
        return $this->execute(
            'UPDATE plans SET currency = ?, price_monthly_cents = ?, price_yearly_cents = ?,
                setup_cents = ?, vat_percent = ?, purchasable = ? WHERE id = ?',
            [
                \Sernuvio\Core\Money::currency($waehrung),
                \Sernuvio\Core\Money::clampCents(max(0, (int) ($preise['price_monthly_cents'] ?? 0))),
                \Sernuvio\Core\Money::clampCents(max(0, (int) ($preise['price_yearly_cents'] ?? 0))),
                \Sernuvio\Core\Money::clampCents(max(0, (int) ($preise['setup_cents'] ?? 0))),
                \Sernuvio\Core\Money::clampVat((int) ($preise['vat_percent'] ?? 0)),
                $buchbar ? 1 : 0,
                $id,
            ]
        ) > 0;
    }

    /**
     * Pakete, die ein Kunde buchen kann.
     * @return list<array<string, mixed>>
     */
    public function purchasable(): array
    {
        return $this->fetchAll(
            'SELECT * FROM plans WHERE purchasable = 1 ORDER BY sort_order, name'
        );
    }

    public function delete(int $id): bool
    {
        $this->execute('UPDATE users SET plan_id = NULL WHERE plan_id = ?', [$id]);

        return $this->execute('DELETE FROM plans WHERE id = ?', [$id]) > 0;
    }

    /**
     * Was ein Konto über seine Webseiten hinweg belegt — in einer Abfrage.
     *
     * @return array<string, int>
     */
    /** Bei einem Wiederverkäufer zählen seine Kunden mit. */
    public function usageForUser(int $userId, string $monatVon, string $monatBis): array
    {
        $zeile = $this->fetchOne(
            'SELECT
                COUNT(*) AS websites,
                COALESCE(SUM(
                    (SELECT COUNT(*) FROM hosted_database_requests h WHERE h.website_id = w.id)
                    + (SELECT COUNT(*) FROM site_postgres p WHERE p.website_id = w.id)
                    + (SELECT COUNT(*) FROM site_databases d WHERE d.website_id = w.id AND NOT EXISTS
                        (SELECT 1 FROM hosted_database_requests h WHERE h.website_id = w.id
                            AND h.kind = \'mysql\' AND h.resource = d.name))
                    + CASE WHEN w.hosted_cms IS NOT NULL AND (w.hosting_server_id IS NOT NULL OR NOT EXISTS
                        (SELECT 1 FROM site_databases d WHERE d.website_id = w.id AND NOT EXISTS
                            (SELECT 1 FROM hosted_database_requests h WHERE h.website_id = w.id
                                AND h.kind = \'mysql\' AND h.resource = d.name)))
                        THEN 1 ELSE 0 END
                ), 0) AS databases,
                COALESCE(SUM((SELECT COUNT(*) FROM access_credentials c WHERE c.website_id = w.id)), 0) AS credentials,
                COALESCE(SUM((SELECT COUNT(*) FROM cron_tasks t WHERE t.website_id = w.id)), 0) AS tasks,
                COALESCE(SUM(COALESCE((SELECT g.disk_bytes FROM website_usage g WHERE g.website_id = w.id), 0)), 0) AS disk,
                COALESCE(SUM((SELECT COALESCE(SUM(f.bytes), 0) FROM website_traffic f
                              WHERE f.website_id = w.id AND f.day >= ? AND f.day <= ?)), 0) AS traffic
             FROM websites w
             WHERE w.owner_id = ? OR w.owner_id IN (SELECT id FROM users WHERE reseller_id = ?)',
            [$monatVon, $monatBis, $userId, $userId]
        );

        return [
            'websites' => (int) ($zeile['websites'] ?? 0),
            'databases' => (int) ($zeile['databases'] ?? 0),
            'credentials' => (int) ($zeile['credentials'] ?? 0),
            'tasks' => (int) ($zeile['tasks'] ?? 0),
            'disk' => (int) ($zeile['disk'] ?? 0),
            'traffic' => (int) ($zeile['traffic'] ?? 0),
        ];
    }

    public function assign(int $userId, ?int $planId): bool
    {
        return $this->execute('UPDATE users SET plan_id = ? WHERE id = ?', [$planId, $userId]) > 0;
    }

    /** @param array<string, int> $limits @return list<int> */
    private function werteInReihenfolge(array $limits): array
    {
        return array_map(
            static fn (string $feld): int => max(0, (int) ($limits[$feld] ?? GameQuota::DEFAULTS[$feld] ?? VmQuota::DEFAULTS[$feld] ?? 0)),
            self::LIMITS
        );
    }
}
