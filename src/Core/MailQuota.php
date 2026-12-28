<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Mail-Kontingente je Konto, aus dem Paket oder je Benutzer überschrieben.
 *
 * Eine Mail-Domain gehört dem Konto, dem die Webseite mit diesem Namen gehört
 * (Domain oder Alias). Ohne Besitzer zählt sie nirgends mit, wie eine Webseite
 * ohne Besitzer: reine Administratorensache.
 *
 * Gezählt wird das zugewiesene Kontingent der Postfächer, nicht ihr aktueller
 * Inhalt: sonst ließe sich der Speicher verteilen, solange die Postfächer leer
 * sind, und liefe später über. Deshalb braucht jedes Postfach eine Grenze,
 * sobald es eine Speichergrenze für das Konto gibt.
 *
 * 0 heißt wie überall: keine Grenze.
 */
final class MailQuota
{
    /** Grenzen, die gezählt und als Balken gezeigt werden. */
    public const COUNTED = ['max_mail_domains', 'max_mailboxes', 'max_mail_aliases', 'max_mail_storage_mb'];
    /** Dazu die Größe je Postfach: Vorgabe für neue und Obergrenze für jedes einzelne. */
    public const LIMITS = [...self::COUNTED, 'mailbox_quota_mb'];

    /**
     * Wirksame Grenzen: Wert am Benutzer, sonst aus dem Paket, sonst keine.
     *
     * @param array<string, mixed> $user
     * @param array<string, mixed>|null $plan
     * @return array<string, int>
     */
    public static function limit(array $user, ?array $plan): array
    {
        $werte = [];
        foreach (self::LIMITS as $feld) {
            $werte[$feld] = max(0, (int) ($user[$feld] ?? $plan[$feld] ?? 0));
        }

        return $werte;
    }

    /** Gibt es überhaupt eine Grenze? Dann darf auch der Kunde Postfachgrößen setzen, im Rahmen. */
    public static function limited(array $grenzen): bool
    {
        return array_sum(array_map('intval', $grenzen)) > 0;
    }

    /**
     * Belegung eines Kontos.
     *
     * @return array{max_mail_domains: int, max_mailboxes: int, max_mail_aliases: int, max_mail_storage_mb: int}
     */
    public static function usage(int $ownerId): array
    {
        $namen = (new OwnershipRepository())->domainsOfGroup($ownerId);
        $leer = ['max_mail_domains' => 0, 'max_mailboxes' => 0, 'max_mail_aliases' => 0, 'max_mail_storage_mb' => 0];
        if ($namen === []) {
            return $leer;
        }
        $platz = implode(', ', array_fill(0, count($namen), '?'));
        $db = Database::connection();

        $abfrage = $db->prepare(
            "SELECT
                (SELECT COUNT(*) FROM mail_domains d WHERE d.domain IN ($platz)) AS domains,
                (SELECT COUNT(*) FROM mail_accounts a JOIN mail_domains d ON d.id = a.domain_id WHERE d.domain IN ($platz)) AS boxes,
                (SELECT COALESCE(SUM(a.quota_mb), 0) FROM mail_accounts a JOIN mail_domains d ON d.id = a.domain_id WHERE d.domain IN ($platz)) AS storage,
                (SELECT COUNT(*) FROM mail_aliases l JOIN mail_domains d ON d.id = l.domain_id WHERE d.domain IN ($platz))
                    + (SELECT COUNT(*) FROM mail_lists m JOIN mail_domains d ON d.id = m.domain_id WHERE d.domain IN ($platz)) AS aliases"
        );
        $abfrage->execute([...$namen, ...$namen, ...$namen, ...$namen, ...$namen]);
        $zeile = $abfrage->fetch() ?: [];

        return [
            'max_mail_domains' => (int) ($zeile['domains'] ?? 0),
            'max_mailboxes' => (int) ($zeile['boxes'] ?? 0),
            'max_mail_aliases' => (int) ($zeile['aliases'] ?? 0),
            'max_mail_storage_mb' => (int) ($zeile['storage'] ?? 0),
        ];
    }

    /**
     * Belegung und Grenze für die Anzeige. Leer für Administratoren.
     *
     * @param array<string, mixed> $user
     * @return array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}>
     */
    public static function state(array $user, ?array $plan = null): array
    {
        if (Role::isAdmin((string) ($user['role'] ?? ''))) {
            return [];
        }
        $plan ??= (new PlanManager())->planOf($user);

        return QuotaTable::build(self::COUNTED, self::usage((int) $user['id']), self::limit($user, $plan));
    }

    /**
     * Das Konto, dem eine Mail-Domain zählt, mit seinen wirksamen Grenzen.
     * Null ohne Besitzer oder für Administratoren: dann gilt keine Grenze.
     *
     * `used` ist die Belegung dazu. Bei Kunden eines Wiederverkäufers gilt je Wert die engere der beiden Grenzen.
     *
     * @return array{user: array<string, mixed>, limits: array<string, int>, used: array<string, int>}|null
     */
    public static function accountFor(string $domain): ?array
    {
        $id = (new OwnershipRepository())->ownerOfDomain($domain);
        $user = $id === null ? null : (new UserRepository())->find($id);
        if ($user === null || Role::isAdmin((string) $user['role'])) {
            return null;
        }

        $paar = static fn (array $u): array => ['limits' => self::limit($u, (new PlanManager())->planOf($u)), 'used' => self::usage((int) $u['id'])];
        $werte = $paar($user);
        $reseller = (int) ($user['reseller_id'] ?? 0) > 0 ? (new UserRepository())->find((int) $user['reseller_id']) : null;

        return ['user' => $user] + ($reseller === null ? $werte : self::tighter($werte, $paar($reseller)));
    }

    /**
     * Je Wert die Grenze, unter der weniger frei ist. 0 = keine Grenze. Rein.
     *
     * @param array{limits: array<string, int>, used: array<string, int>} $a
     * @param array{limits: array<string, int>, used: array<string, int>} $b
     * @return array{limits: array<string, int>, used: array<string, int>}
     */
    public static function tighter(array $a, array $b): array
    {
        foreach (self::LIMITS as $feld) {
            $frei = static fn (array $x): int => $x['limits'][$feld] > 0 ? $x['limits'][$feld] - ($x['used'][$feld] ?? 0) : PHP_INT_MAX;
            if ($frei($b) < $frei($a)) {
                $a['limits'][$feld] = $b['limits'][$feld];
                isset($b['used'][$feld]) && $a['used'][$feld] = $b['used'][$feld];
            }
        }

        return $a;
    }

    // --- Reine Regeln, ohne Datenbank, damit die Tests sie prüfen können ----------

    /**
     * Passt noch eine Domain, ein Postfach oder ein Alias hinein?
     *
     * @param array<string, int> $grenzen
     * @param array<string, int> $belegt
     * @return array{0: string, 1: array<string, int|string>}|null Übersetzungsschlüssel und Werte, oder null
     */
    public static function countProblem(string $feld, array $grenzen, array $belegt): ?array
    {
        $grenze = (int) ($grenzen[$feld] ?? 0);
        $wert = (int) ($belegt[$feld] ?? 0);
        if ($grenze > 0 && $wert + 1 > $grenze) {
            return ['mail.quota_exceeded', ['resource' => t('mail.quota_' . $feld), 'used' => $wert, 'limit' => $grenze]];
        }

        return null;
    }

    /**
     * Größe für ein neues Postfach: die Vorgabe des Pakets, gedeckelt durch den freien
     * Speicher. Null, wenn kein Platz mehr frei ist.
     *
     * @param array<string, int> $grenzen
     * @param array<string, int> $belegt
     */
    public static function newMailboxSize(array $grenzen, array $belegt): ?int
    {
        $jePostfach = (int) ($grenzen['mailbox_quota_mb'] ?? 0);
        $speicher = (int) ($grenzen['max_mail_storage_mb'] ?? 0);
        if ($speicher <= 0) {
            return $jePostfach;
        }
        $frei = $speicher - (int) ($belegt['max_mail_storage_mb'] ?? 0);
        if ($frei < 1) {
            return null;
        }

        return $jePostfach > 0 ? min($jePostfach, $frei) : $frei;
    }

    /**
     * Darf ein Postfach diese Größe bekommen? $alt ist seine bisherige Größe, die in der
     * Belegung schon steckt.
     *
     * @param array<string, int> $grenzen
     * @param array<string, int> $belegt
     * @return array{0: string, 1: array<string, int|string>}|null
     */
    public static function sizeProblem(int $neu, int $alt, array $grenzen, array $belegt): ?array
    {
        $jePostfach = (int) ($grenzen['mailbox_quota_mb'] ?? 0);
        $speicher = (int) ($grenzen['max_mail_storage_mb'] ?? 0);

        // "Unbegrenzt" gibt es nicht, sobald es eine Grenze gibt
        if ($neu === 0 && ($jePostfach > 0 || $speicher > 0)) {
            return ['mail.quota_need_size', ['max' => $jePostfach > 0 ? $jePostfach : $speicher]];
        }
        if ($jePostfach > 0 && $neu > $jePostfach) {
            return ['mail.quota_mailbox_too_big', ['max' => $jePostfach]];
        }
        if ($speicher > 0) {
            $frei = $speicher - ((int) ($belegt['max_mail_storage_mb'] ?? 0) - $alt);
            // Verkleinern geht immer, auch wenn das Konto schon über der Grenze liegt
            if ($neu > $alt && $neu > $frei) {
                return ['mail.quota_storage_full', ['free' => max(0, $frei), 'limit' => $speicher]];
            }
        }

        return null;
    }
}
