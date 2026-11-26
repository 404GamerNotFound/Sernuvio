<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Veröffentlichen per Webhook: Geheimnis, Signatur und Branch.
 *
 * Die Signatur folgt dem Schema von GitHub und Gitea (X-Hub-Signature-256): HMAC-SHA256
 * über den Anfragetext, mit dem Geheimnis als Schlüssel, im Format sha256=<hex>.
 */
final class GitWebhook
{
    public static function newSecret(): string
    {
        return bin2hex(random_bytes(20));
    }

    public static function url(int $repositoryId): string
    {
        return App::baseUrl() . '/hooks/git/' . $repositoryId;
    }

    /** Stimmt die Signatur zum Anfragetext? Vergleich in konstanter Zeit. */
    public static function signatureValid(string $body, string $signature, string $secret): bool
    {
        if ($secret === '' || !str_starts_with($signature, 'sha256=')) {
            return false;
        }

        return hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $signature);
    }

    /** Der Branch eines Pushes (refs/heads/<name>), sonst null. Tags und Ähnliches zählen nicht. */
    public static function pushedBranch(string $body): ?string
    {
        $daten = json_decode($body, true);
        if (!is_array($daten) || !is_string($daten['ref'] ?? null)) {
            return null;
        }

        $ref = $daten['ref'];

        return str_starts_with($ref, 'refs/heads/') ? substr($ref, strlen('refs/heads/')) : null;
    }
}
