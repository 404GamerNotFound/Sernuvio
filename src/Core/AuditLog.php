<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\AuditRepository;
use Throwable;

/**
 * Ereignisprotokoll: wer hat wann welchen Vorgang ausgelöst.
 *
 * Gespeichert werden Art des Vorgangs, Gegenstand, Konto und Adresse, nie Passwörter oder
 * andere Eingaben. Scheitert das Schreiben, bricht der Vorgang nicht ab; der Fehler landet
 * im Fehlerprotokoll.
 */
final class AuditLog
{
    private const MAX_TARGET = 255;
    private const MAX_DETAIL = 500;

    /**
     * @param array<string, mixed>|null $actor Konto, das den Vorgang auslöst. Ohne Angabe das angemeldete.
     */
    public static function record(string $action, string $target = '', string $detail = '', ?array $actor = null): void
    {
        // Handelt jemand für einen Kunden, steht hier, wer es wirklich war
        if ($actor === null && ($acting = Auth::acting()) !== null && $action !== 'acting_started') {
            $detail = trim(mb_substr($detail, 0, 300) . ' · ' . t('acting.audit', ['email' => (string) $acting['user']['email']]), ' ·');
        }
        $actor ??= Auth::real();
        Plugins::emit($action, ['target' => $target, 'detail' => $detail, 'user' => $actor === null ? null : array_intersect_key($actor, ['id' => 1, 'email' => 1, 'name' => 1, 'role' => 1])]);

        try {
            (new AuditRepository())->add(
                self::clean($action, 64),
                self::clean($target, self::MAX_TARGET),
                self::clean($detail, self::MAX_DETAIL),
                isset($actor['id']) ? (int) $actor['id'] : null,
                self::clean((string) ($actor['email'] ?? ''), self::MAX_TARGET),
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45)
            );
        } catch (Throwable $exception) {
            error_log('Sernuvio: Ereignis nicht gespeichert: ' . $exception->getMessage());
        }
    }

    /** Steuerzeichen werden zu Leerzeichen, die Länge wird begrenzt. */
    public static function clean(string $text, int $max): string
    {
        $ohne = preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text) ?? '';

        return mb_substr(trim($ohne), 0, $max);
    }

    /** Entfernt Einträge, die älter als $days Tage sind. Liefert die Anzahl. */
    public static function prune(int $days): int
    {
        $stichtag = gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400);

        return (new AuditRepository())->prune($stichtag);
    }
}
