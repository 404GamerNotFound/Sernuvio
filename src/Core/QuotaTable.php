<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Belegung und Grenze nebeneinander, fertig für die Anzeige.
 *
 * Zweimal dieselbe Rechnung: einmal je Konto (`PlanManager`), einmal je
 * Webseite (`QuotaManager`). Die Felder unterscheiden sich, die Rechnung
 * nicht — und eine Schwelle, die an zwei Stellen steht, steht früher oder
 * später an zwei Stellen verschieden.
 *
 * `limit === 0` heißt **unbegrenzt**, nicht „nichts erlaubt". Deshalb gibt es
 * dort keinen Prozentsatz und keine Überschreitung; eine Division wäre
 * ohnehin nicht möglich.
 */
final class QuotaTable
{
    /** Ab hier wird es eng genug, um es anzuzeigen. */
    public const WARN_AT = 80.0;

    /**
     * @param list<string> $felder
     * @param array<string, mixed> $belegt
     * @param array<string, int> $grenzen
     * @return array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}>
     */
    public static function build(array $felder, array $belegt, array $grenzen): array
    {
        $aus = [];

        foreach ($felder as $feld) {
            $grenze = (int) ($grenzen[$feld] ?? 0);
            $wert = (int) ($belegt[$feld] ?? 0);
            $anteil = $grenze > 0 ? round($wert / $grenze * 100, 1) : null;

            $aus[$feld] = [
                'used' => $wert,
                'limit' => $grenze,
                'percent' => $anteil,
                'over' => $grenze > 0 && $wert >= $grenze,
                'warn' => $anteil !== null && $anteil >= self::WARN_AT,
            ];
        }

        return $aus;
    }
}
