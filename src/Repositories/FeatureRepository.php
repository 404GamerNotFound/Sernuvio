<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Repository;

/**
 * Welche Funktionen ein Paket mitbringt und wo ein Konto davon abweicht.
 *
 * @see database/migrations/023_features.sql
 */
final class FeatureRepository extends Repository
{
    /**
     * Die Grundausstattung eines Pakets.
     * @return list<string>
     */
    public function forPlan(int $planId): array
    {
        if ($planId <= 0) {
            return [];
        }

        return array_values(array_filter(
            array_map(
                static fn (array $zeile): string => (string) $zeile['feature'],
                $this->fetchAll('SELECT feature FROM plan_features WHERE plan_id = ?', [$planId])
            ),
            FeatureAccess::isFeature(...)
        ));
    }

    /**
     * Die Abweichungen eines Kontos: Kennung auf true oder false.
     * Was hier fehlt, richtet sich nach dem Paket.
     *
     * @return array<string, bool>
     */
    public function forUser(int $userId): array
    {
        $aus = [];
        foreach ($this->fetchAll('SELECT feature, enabled FROM user_features WHERE user_id = ?', [$userId]) as $zeile) {
            $feature = (string) $zeile['feature'];
            if (FeatureAccess::isFeature($feature)) {
                $aus[$feature] = (bool) $zeile['enabled'];
            }
        }

        return $aus;
    }

    /**
     * Die Grundausstattung eines Pakets setzen.
     * @param list<string> $features
     */
    public function setPlanFeatures(int $planId, array $features): void
    {
        $this->execute('DELETE FROM plan_features WHERE plan_id = ?', [$planId]);
        foreach ($features as $feature) {
            if (FeatureAccess::isFeature($feature)) {
                $this->execute('INSERT INTO plan_features (plan_id, feature) VALUES (?, ?)', [$planId, $feature]);
            }
        }
    }

    /**
     * Eine Abweichung am Konto setzen oder aufheben.
     *
     * null heißt: dem Paket folgen. Das ist nicht dasselbe wie false — false
     * nimmt die Funktion auch dann weg, wenn das Paket sie mitbringt.
     */
    public function setUserFeature(int $userId, string $feature, ?bool $enabled): void
    {
        if (!FeatureAccess::isFeature($feature)) {
            return;
        }
        if ($enabled === null) {
            $this->execute('DELETE FROM user_features WHERE user_id = ? AND feature = ?', [$userId, $feature]);

            return;
        }

        $this->execute(
            'INSERT INTO user_features (user_id, feature, enabled) VALUES (?, ?, ?)
             ON CONFLICT (user_id, feature) DO UPDATE SET enabled = excluded.enabled',
            [$userId, $feature, $enabled ? 1 : 0]
        );
    }

    public function forgetUser(int $userId): void
    {
        $this->execute('DELETE FROM user_features WHERE user_id = ?', [$userId]);
    }

    public function forgetPlan(int $planId): void
    {
        $this->execute('DELETE FROM plan_features WHERE plan_id = ?', [$planId]);
    }
}
