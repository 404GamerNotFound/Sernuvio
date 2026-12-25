<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\TwoFactorRepository;

/**
 * Prüfung des zweiten Faktors, für die Anmeldung im Browser (AuthController)
 * und die Anmeldung einer App (ApiController). Eine Stelle, damit eine
 * Korrektur beide Wege trifft.
 *
 * Akzeptiert einen sechsstelligen TOTP-Code (jeder Zeitschritt nur einmal,
 * TwoFactorRepository::advanceStep) oder einen Wiederherstellungscode, der
 * dabei verbraucht wird. Fehlversuche zählt der Aufrufer über LoginGuard.
 */
final class SecondFactor
{
    public static function required(int $userId): bool
    {
        return (new TwoFactorRepository())->enabled($userId);
    }

    public static function verify(int $userId, string $input): bool
    {
        $code = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $input));
        $repository = new TwoFactorRepository();

        if (preg_match('/^\d{6}$/', $code) === 1) {
            $geheimnis = $repository->encryptedSecret($userId);
            $schritt = $geheimnis === null
                ? null
                : Totp::match(Crypto::decrypt($geheimnis), $code, $repository->lastStep($userId));

            return $schritt !== null && $repository->advanceStep($userId, $schritt);
        }

        return $code !== '' && $repository->consumeRecoveryCode($userId, hash('sha256', $code));
    }
}
