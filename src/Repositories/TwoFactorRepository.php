<?php
declare(strict_types=1);

namespace Sernuvio\Repositories;

use Sernuvio\Core\Repository;

/**
 * Zwei-Faktor-Anmeldung: das Geheimnis je Konto und die Wiederherstellungscodes.
 *
 * @see database/migrations/034_two_factor.sql
 */
final class TwoFactorRepository extends Repository
{
    public function enabled(int $userId): bool
    {
        return $this->encryptedSecret($userId) !== null;
    }

    /** Das verschlüsselte Geheimnis, oder null, wenn die Anmeldung mit Code aus ist. */
    public function encryptedSecret(int $userId): ?string
    {
        $zeile = $this->fetchOne('SELECT totp_secret FROM users WHERE id = ?', [$userId]);
        $wert = (string) ($zeile['totp_secret'] ?? '');

        return $wert === '' ? null : $wert;
    }

    public function lastStep(int $userId): int
    {
        $zeile = $this->fetchOne('SELECT totp_last_step FROM users WHERE id = ?', [$userId]);

        return (int) ($zeile['totp_last_step'] ?? 0);
    }

    /** Einschalten und den Schritt der Bestätigung als verbraucht merken. */
    public function enable(int $userId, string $encryptedSecret, int $step): void
    {
        $this->execute(
            'UPDATE users SET totp_secret = ?, totp_last_step = ? WHERE id = ?',
            [$encryptedSecret, $step, $userId]
        );
    }

    public function disable(int $userId): void
    {
        $this->execute('UPDATE users SET totp_secret = NULL, totp_last_step = 0 WHERE id = ?', [$userId]);
        $this->execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
    }

    /**
     * Den Schritt eines Codes verbrauchen. Gelingt nur, wenn er neuer ist als der
     * letzte; zwei gleichzeitige Einlösungen desselben Codes gehen nie beide durch.
     */
    public function advanceStep(int $userId, int $step): bool
    {
        return $this->execute(
            'UPDATE users SET totp_last_step = ? WHERE id = ? AND totp_last_step < ?',
            [$step, $userId, $step]
        ) === 1;
    }

    /** @param list<string> $hashes */
    public function replaceRecoveryCodes(int $userId, array $hashes): void
    {
        $this->execute('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        foreach ($hashes as $hash) {
            $this->execute('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?, ?)', [$userId, $hash]);
        }
    }

    public function consumeRecoveryCode(int $userId, string $hash): bool
    {
        return $this->execute(
            "UPDATE user_recovery_codes SET used_at = datetime('now')
             WHERE user_id = ? AND code_hash = ? AND used_at IS NULL",
            [$userId, $hash]
        ) === 1;
    }
}
