<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/**
 * Die angemeldeten Sitzungen eines Kontos: sehen und einzeln beenden.
 *
 * Je Anmeldung steht hier ein Eintrag mit dem Hash des Tokens, das die
 * Sitzung trägt. Fehlt der Eintrag, gilt die Sitzung als beendet.
 *
 * @see database/migrations/032_user_sessions.sql
 */
final class SessionRepository extends Repository
{
    /** Die letzte Aktivität wird höchstens so oft geschrieben, sonst schreibt jede Seite. */
    private const TOUCH_SECONDS = 300;

    /** Einträge, die so viele Tage nicht aktiv waren, entfernt das nächste Anmelden. */
    private const KEEP_DAYS = 30;

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function open(int $userId, string $hash, string $ip, string $agent): void
    {
        $this->execute(
            "DELETE FROM user_sessions WHERE last_seen_at < datetime('now', ?)",
            ['-' . self::KEEP_DAYS . ' days']
        );
        $this->execute(
            'INSERT INTO user_sessions (id, user_id, ip, user_agent) VALUES (?, ?, ?, ?)',
            [$hash, $userId, substr($ip, 0, 45), substr($agent, 0, 255)]
        );
    }

    /**
     * Liefert true, solange der Eintrag existiert und nicht abgelaufen ist. Aktualisiert
     * die letzte Aktivität. Abgelaufen ist eine Sitzung nach $idleSeconds ohne Aktivität
     * oder $maxSeconds nach der Anmeldung (0 = keine Grenze); sie wird dann gelöscht.
     */
    public function touch(int $userId, string $hash, int $idleSeconds = 0, int $maxSeconds = 0): bool
    {
        $zeile = $this->fetchOne(
            'SELECT id, created_at, last_seen_at FROM user_sessions WHERE id = ? AND user_id = ?',
            [$hash, $userId]
        );
        if ($zeile === null) {
            return false;
        }

        // Zeiten stehen als UTC (datetime('now'))
        $jetzt = time();
        $zuletzt = strtotime((string) $zeile['last_seen_at'] . ' UTC') ?: $jetzt;
        $begonnen = strtotime((string) $zeile['created_at'] . ' UTC') ?: $jetzt;
        // Die letzte Aktivität wird nur alle TOUCH_SECONDS geschrieben: so viel Spielraum gehört dazu
        if (($idleSeconds > 0 && $jetzt - $zuletzt > $idleSeconds + self::TOUCH_SECONDS)
            || ($maxSeconds > 0 && $jetzt - $begonnen > $maxSeconds)) {
            $this->execute('DELETE FROM user_sessions WHERE id = ?', [$hash]);

            return false;
        }

        $this->execute(
            "UPDATE user_sessions SET last_seen_at = datetime('now')
             WHERE id = ? AND last_seen_at < datetime('now', ?)",
            [$hash, '-' . self::TOUCH_SECONDS . ' seconds']
        );

        return true;
    }

    /** @return list<array<string, mixed>> */
    public function forUser(int $userId): array
    {
        return $this->fetchAll(
            'SELECT id, ip, user_agent, created_at, last_seen_at
             FROM user_sessions WHERE user_id = ? ORDER BY last_seen_at DESC',
            [$userId]
        );
    }

    public function delete(int $userId, string $hash): bool
    {
        return $this->execute('DELETE FROM user_sessions WHERE id = ? AND user_id = ?', [$hash, $userId]) > 0;
    }

    /** Alle Sitzungen des Kontos außer der angegebenen. Liefert die Anzahl. */
    public function deleteOthers(int $userId, string $keepHash): int
    {
        // Ohne Kennung der eigenen Sitzung würde das alle Sitzungen beenden.
        if ($keepHash === '') {
            return 0;
        }

        return $this->execute('DELETE FROM user_sessions WHERE user_id = ? AND id <> ?', [$userId, $keepHash]);
    }

    /** Alle Sitzungen des Kontos. Für das Zurücksetzen durch einen Administrator. */
    public function deleteAll(int $userId): int
    {
        return $this->execute('DELETE FROM user_sessions WHERE user_id = ?', [$userId]);
    }
}
