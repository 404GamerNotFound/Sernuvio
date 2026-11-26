<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/**
 * Verträge: wer welches Paket zu welchem Preis gebucht hat.
 *
 * Preis, Steuersatz und Paketname stehen als **Kopie** in der Zeile. Wer
 * morgen das Paket teurer macht, ändert damit nicht, was ein Kunde gestern
 * gebucht hat. Dieselbe Regel wie bei den Quoten einer Webseite.
 *
 * @see database/migrations/024_billing.sql
 */
final class SubscriptionRepository extends Repository
{
    public const PERIODS = ['monthly', 'yearly'];
    public const STATUSES = ['pending', 'active', 'past_due', 'canceled', 'ended'];

    public function find(int $id): ?array
    {
        return $this->fetchOne('SELECT * FROM subscriptions WHERE id = ?', [$id]);
    }

    /**
     * Der laufende Vertrag eines Kontos.
     *
     * „Laufend" schließt gekündigte ein, solange der bezahlte Zeitraum nicht
     * abgelaufen ist: bezahlt ist bezahlt.
     */
    public function activeForUser(int $userId): ?array
    {
        return $this->fetchOne(
            "SELECT * FROM subscriptions
             WHERE user_id = ? AND status IN ('pending', 'active', 'past_due', 'canceled')
             ORDER BY id DESC LIMIT 1",
            [$userId]
        );
    }

    /** @return list<array<string, mixed>> */
    public function forUser(int $userId): array
    {
        return $this->fetchAll('SELECT * FROM subscriptions WHERE user_id = ? ORDER BY id DESC', [$userId]);
    }

    /**
     * Verträge, deren Zeitraum abgelaufen ist und für die noch nichts
     * gestellt wurde. Der Planer arbeitet sie einzeln ab.
     *
     * @return list<array<string, mixed>>
     */
    public function dueForRenewal(string $jetzt, int $limit = 25): array
    {
        return $this->fetchAll(
            "SELECT * FROM subscriptions
             WHERE status IN ('active', 'past_due')
               AND period_end IS NOT NULL AND period_end <= ?
             ORDER BY period_end
             LIMIT ?",
            [$jetzt, max(1, $limit)]
        );
    }

    /** @param array<string, mixed> $werte */
    public function create(array $werte): int
    {
        $spalten = ['user_id', 'plan_id', 'plan_name', 'period', 'status', 'currency',
            'price_cents', 'vat_percent', 'started_at', 'period_start', 'period_end',
            'provider', 'provider_reference'];

        // Die Datumsfelder dürfen leer bleiben, die Textfelder nicht: sie
        // sind NOT NULL und hätten sonst beim Anlegen keinen Wert.
        $leerErlaubt = ['started_at', 'period_start', 'period_end'];

        return $this->insert(
            'INSERT INTO subscriptions (' . implode(', ', $spalten) . ')
             VALUES (' . implode(', ', array_fill(0, count($spalten), '?')) . ')',
            array_map(
                static fn (string $feld): mixed => $werte[$feld]
                    ?? (in_array($feld, $leerErlaubt, true) ? null : ''),
                $spalten
            )
        );
    }

    /**
     * Einzelne Felder ändern. Immer mit updated_at, damit sich später
     * nachvollziehen lässt, wann zuletzt etwas am Vertrag passiert ist.
     *
     * @param array<string, mixed> $werte
     */
    public function update(int $id, array $werte): bool
    {
        $erlaubt = ['plan_id', 'plan_name', 'period', 'status', 'currency', 'price_cents',
            'vat_percent', 'started_at', 'period_start', 'period_end',
            'cancel_at_period_end', 'canceled_at', 'ended_at', 'provider', 'provider_reference'];

        $zuweisungen = [];
        $parameter = [];
        foreach ($erlaubt as $feld) {
            if (array_key_exists($feld, $werte)) {
                $zuweisungen[] = $feld . ' = ?';
                $parameter[] = $werte[$feld];
            }
        }

        if ($zuweisungen === []) {
            return false;
        }

        $zuweisungen[] = "updated_at = datetime('now')";
        $parameter[] = $id;

        return $this->execute(
            'UPDATE subscriptions SET ' . implode(', ', $zuweisungen) . ' WHERE id = ?',
            $parameter
        ) > 0;
    }

    public function countForPlan(int $planId): int
    {
        $zeile = $this->fetchOne(
            "SELECT COUNT(*) AS anzahl FROM subscriptions
             WHERE plan_id = ? AND status IN ('pending', 'active', 'past_due', 'canceled')",
            [$planId]
        );

        return (int) ($zeile['anzahl'] ?? 0);
    }

    /**
     * Beim Löschen eines Pakets: der Vertrag bleibt, die Verknüpfung geht.
     * Was vereinbart wurde, steht ohnehin als Kopie in der Zeile.
     */
    public function detachPlan(int $planId): void
    {
        $this->execute('UPDATE subscriptions SET plan_id = NULL WHERE plan_id = ?', [$planId]);
    }
}
