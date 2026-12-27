<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Pakete: was einem Konto insgesamt zusteht.
 *
 * Der Unterschied zu QuotaManager ist die Bezugsgröße. Dort geht es um eine
 * einzelne Webseite, hier um alles, was einem Benutzer gehört. Beide Grenzen
 * gelten nebeneinander: das Paket sagt „fünf Datenbanken über alles", die
 * Quote der Webseite sagt „zwei in dieser hier". Die schärfere gewinnt, und
 * weil beide dieselbe Antwort liefern — leere Zeichenkette oder Grund —
 * lassen sie sich hintereinander abfragen.
 *
 * Ohne Paket gibt es keine Grenze. Administratoren bekommen keins.
 */
final class PlanManager
{
    public const DIMENSIONS = ['websites', 'databases', 'credentials', 'tasks', 'disk', 'traffic'];

    /**
     * Welche Paketgrenze zu welcher Quote der Webseite gehört. Die Namen
     * unterscheiden sich, weil die Bezugsgröße eine andere ist: 'db_count'
     * zählt in einer Webseite, 'databases' über alle Webseiten eines Kontos.
     */
    private const PLAN_FOR_QUOTA = [
        'db_count' => 'databases',
        'credentials' => 'credentials',
        'tasks' => 'tasks',
        'disk' => 'disk',
    ];

    /** Ab diesem Anteil färbt sich der Balken — wie bei den Quoten. */
    /** Die gemeinsame Schwelle; die Rechnung steht in QuotaTable. */
    public const WARN_AT = QuotaTable::WARN_AT;

    private readonly PlanRepository $pakete;

    public function __construct(?PlanRepository $pakete = null)
    {
        $this->pakete = $pakete ?? new PlanRepository();
    }

    /**
     * Das Paket eines Kontos, oder null.
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>|null
     */
    public function planOf(array $user): ?array
    {
        if (Role::isAdmin((string) ($user['role'] ?? ''))) {
            return null;
        }

        $id = (int) ($user['plan_id'] ?? 0);

        return $id > 0 ? $this->pakete->find($id) : null;
    }

    /**
     * Die Grenzen eines Kontos, in Bytes beziehungsweise Stück.
     * 0 heißt überall: keine Grenze.
     *
     * @param array<string, mixed>|null $plan
     * @return array<string, int>
     */
    public function limits(?array $plan): array
    {
        if ($plan === null) {
            return array_fill_keys(self::DIMENSIONS, 0);
        }

        return [
            'websites' => max(0, (int) ($plan['max_websites'] ?? 0)),
            'databases' => max(0, (int) ($plan['max_databases'] ?? 0)),
            'credentials' => max(0, (int) ($plan['max_credentials'] ?? 0)),
            'tasks' => max(0, (int) ($plan['max_tasks'] ?? 0)),
            'disk' => QuotaManager::toBytes((int) ($plan['max_disk_mb'] ?? 0)),
            'traffic' => QuotaManager::toBytes((int) ($plan['max_traffic_mb'] ?? 0)),
        ];
    }

    /**
     * Was ein Konto belegt: alles über seine Webseiten summiert.
     *
     * Eine Abfrage, nicht eine je Webseite. Die Zählwerte sind billig, Platz
     * und Traffic kommen aus den Messwerten, die der Planer ohnehin pflegt —
     * hier wird nichts nachgemessen.
     *
     * @return array<string, int>
     */
    public function usage(int $userId): array
    {
        $monat = (new DateTimeImmutable('now'))->format('Y-m');
        $werte = $this->pakete->usageForUser($userId, $monat . '-01', $monat . '-31');

        return $werte + ['month' => $monat];
    }

    /**
     * Grenzen und Belegung nebeneinander, fertig für die Anzeige.
     *
     * @param array<string, mixed> $user
     * @return array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}>
     */
    public function state(array $user, ?array $plan = null): array
    {
        $grenzen = $this->limits($plan ?? $this->planOf($user));
        $belegt = $this->usage((int) $user['id']);
        return QuotaTable::build(self::DIMENSIONS, $belegt, $grenzen);
    }

    /**
     * Darf das noch? Leere Zeichenkette heißt ja, sonst steht da der Grund.
     *
     * @param array<string, mixed> $user
     */
    public function check(array $user, string $dimension, int $zusatz = 1): string
    {
        if (!in_array($dimension, self::DIMENSIONS, true)) {
            return '';
        }

        // Bei Kunden eines Wiederverkäufers muss es auch in dessen Paket passen
        if ((int) ($user['reseller_id'] ?? 0) > 0) {
            $reseller = (new UserRepository())->find((int) $user['reseller_id']);
            if ($reseller !== null && $this->check($reseller, $dimension, $zusatz) !== '') {
                return t('plan.exceeded_reseller');
            }
        }

        $plan = $this->planOf($user);
        $grenze = $this->limits($plan)[$dimension];

        if ($plan === null || $grenze <= 0) {
            return '';
        }

        $belegt = (int) ($this->usage((int) $user['id'])[$dimension] ?? 0);

        if ($belegt + $zusatz <= $grenze) {
            return '';
        }

        $inBytes = $dimension === 'disk' || $dimension === 'traffic';

        return t('plan.exceeded_' . $dimension, [
            'plan' => (string) $plan['name'],
            'used' => $inBytes ? bytes_text($belegt) : (string) $belegt,
            'limit' => $inBytes ? bytes_text($grenze) : (string) $grenze,
        ]);
    }

    /**
     * Dieselbe Frage, aber ausgehend von einer Webseite: geprüft wird das
     * Paket ihres Besitzers. Gehört sie niemandem, gibt es nichts zu prüfen —
     * so verhalten sich Bestandswebseiten wie vor der Einführung der Pakete.
     *
     * @param array<string, mixed> $website
     */
    public function checkWebsite(array $website, string $dimension, int $zusatz = 1): string
    {
        $owner = (int) ($website['owner_id'] ?? 0);
        if ($owner <= 0) {
            return '';
        }

        $user = (new UserRepository())->find($owner);

        return $user === null ? '' : $this->check($user, $dimension, $zusatz);
    }

    /**
     * Die Quoten, mit denen eine neue Webseite dieses Pakets startet.
     *
     * Eine Kopie, keine Verknüpfung: wer später am Paket schraubt, ändert
     * damit nicht rückwirkend die Grenzen laufender Webseiten.
     *
     * @param array<string, mixed>|null $plan
     * @return array<string, int>
     */
    public static function websiteQuotas(?array $plan): array
    {
        if ($plan === null) {
            return [];
        }

        return [
            'quota_disk_mb' => QuotaManager::clampLimit((int) ($plan['site_disk_mb'] ?? 0)),
            'quota_db_mb' => QuotaManager::clampLimit((int) ($plan['site_db_mb'] ?? 0)),
            'quota_traffic_mb' => QuotaManager::clampLimit((int) ($plan['site_traffic_mb'] ?? 0)),
            'quota_databases' => QuotaManager::clampLimit((int) ($plan['site_databases'] ?? 0)),
            'quota_credentials' => QuotaManager::clampLimit((int) ($plan['site_credentials'] ?? 0)),
            'quota_tasks' => QuotaManager::clampLimit((int) ($plan['site_tasks'] ?? 0)),
        ];
    }

    /**
     * Beide Grenzen hintereinander: erst die der Webseite, dann die des
     * Pakets ihres Besitzers. Die erste, die nein sagt, gewinnt.
     *
     * Dafür gibt es diesen einen Einstieg, damit nicht jede Stelle, die eine
     * Quote prüft, daran denken muss — vergessen würde hier stillschweigend
     * eine Grenze aushebeln.
     *
     * @param array<string, mixed> $website
     */
    public static function withQuota(array $website, string $dimension, int $zusatz = 1): string
    {
        $grund = (new QuotaManager())->check($website, $dimension, $zusatz);
        if ($grund !== '') {
            return $grund;
        }

        $paketgrenze = self::PLAN_FOR_QUOTA[$dimension] ?? null;

        return $paketgrenze === null ? '' : (new self())->checkWebsite($website, $paketgrenze, $zusatz);
    }

}
