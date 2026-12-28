<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use Sernuvio\Repositories\ApiTokenRepository;
use Sernuvio\Repositories\UserRepository;

/**
 * Zugangsschlüssel der REST-API.
 *
 * Form: `svt_<Kennung>_<Geheimnis>` — Kennung 12, Geheimnis 48 Hexzeichen.
 * Die Kennung ist der Suchschlüssel in der Datenbank, verglichen wird der
 * SHA-256-Wert des ganzen Schlüssels in konstanter Zeit. Ein langsamer Hash
 * wie bei Passwörtern ist unnötig: 192 Bit Zufall lassen sich nicht erraten.
 * Das Präfix `svt_` macht den Schlüssel für Geheimnis-Scanner (GitHub & Co.)
 * erkennbar, falls er doch einmal in einem Repository landet.
 */
final class ApiTokens
{
    public const SCOPES = ['read', 'write'];

    /** Höchstzahl je Konto (auf der Kontoseite angelegt). */
    public const MAX_PER_USER = 20;

    /** Höchstzahl angemeldeter Apps je Konto; darüber fällt die älteste weg. */
    public const MAX_APPS_PER_USER = 10;

    private const PATTERN = '/^svt_([a-f0-9]{12})_([a-f0-9]{48})$/D';

    /** @return array{token: string, lookup: string, hash: string} */
    public static function generate(): array
    {
        $lookup = bin2hex(random_bytes(6));
        $token = 'svt_' . $lookup . '_' . bin2hex(random_bytes(24));

        return ['token' => $token, 'lookup' => $lookup, 'hash' => hash('sha256', $token)];
    }

    /** Die Kennung eines Schlüssels in richtiger Form, sonst null. */
    public static function lookupOf(string $token): ?string
    {
        return preg_match(self::PATTERN, $token, $match) === 1 ? $match[1] : null;
    }

    /** Der Schlüssel aus `Authorization: Bearer …`, sonst ''. */
    public static function fromHeader(string $header): string
    {
        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $match) === 1 ? $match[1] : '';
    }

    /** Ablaufdatum aus Tagen; 0 heißt: läuft nicht ab. */
    public static function expiry(int $days, int $now): ?string
    {
        return $days > 0 ? date('Y-m-d H:i:s', $now + min($days, 3650) * 86400) : null;
    }

    /**
     * Schlüssel prüfen und das Konto dazu liefern.
     *
     * @return ?array{user: array<string, mixed>, token: array<string, mixed>}
     */
    public static function authenticate(string $token, int $now): ?array
    {
        $lookup = self::lookupOf($token);
        if ($lookup === null) {
            return null;
        }
        $tokens = new ApiTokenRepository();
        $row = $tokens->findByLookup($lookup);
        if ($row === null || !hash_equals((string) $row['token_hash'], hash('sha256', $token))) {
            return null;
        }
        if ($row['expires_at'] !== null && strtotime((string) $row['expires_at']) < $now) {
            return null;
        }
        $user = (new UserRepository())->find((int) $row['user_id']);
        // Administratoren nur aus den erlaubten Netzen, wie bei der Anmeldung im Browser
        if ($user === null || $user['suspended_at'] !== null || !Auth::networkAllows($user)) {
            return null;
        }
        // App-Schlüssel enden mit dem Passwortwechsel, wie Sitzungen im Browser
        if (($row['kind'] ?? 'manual') === 'app'
            && (int) ($row['session_version'] ?? 0) !== (int) ($user['session_version'] ?? 1)) {
            return null;
        }
        $tokens->touch((int) $row['id'], date('Y-m-d H:i:s', $now), LoginGuard::clientIp());

        return ['user' => $user, 'token' => $row];
    }
}
