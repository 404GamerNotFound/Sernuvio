<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteRepository;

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

    /** Größter Anfragetext, den ein Webhook haben darf. */
    public const MAX_BODY = 1048576;

    /**
     * Einen Webhook-Aufruf auswerten und gegebenenfalls das Veröffentlichen
     * einreihen. Gebraucht vom GitWebhookController (lokal) und auf dem
     * Hosting-Knoten (HostedGit, Auftrag `git-webhook`): die Signatur prüft
     * immer der Server, auf dem Geheimnis und Klon liegen.
     *
     * @return array{0: int, 1: string} HTTP-Status und eine kurze Antwort
     */
    public static function handle(int $repositoryId, string $body, string $signature, string $event): array
    {
        $repositories = new GitRepository();
        $encrypted = $repositories->webhookSecret($repositoryId);
        if ($encrypted === null || $encrypted === '') {
            return [404, 'not found'];
        }
        if (strlen($body) > self::MAX_BODY) {
            return [413, 'too large'];
        }
        if (!self::signatureValid($body, $signature, Crypto::decrypt($encrypted))) {
            return [403, 'invalid signature'];
        }
        if ($event === 'ping') {
            return [200, 'pong'];
        }
        if ($event !== 'push') {
            return [202, 'ignored event'];
        }

        $repository = $repositories->find($repositoryId);
        if ($repository === null || self::pushedBranch($body) !== (string) $repository['branch']) {
            return [202, 'ignored branch'];
        }
        $website = (new WebsiteRepository())->find((int) $repository['website_id']);
        $git = new GitManager();
        if ($website === null || (!$git->isCloned($website) && !$git->needsReclone($repository, $website))) {
            return [409, 'not cloned'];
        }
        if ($git->hasUnfinishedJob($repositoryId)) {
            return [409, 'busy'];
        }
        try {
            $git->createJob('update', $repositoryId);
            $git->startWorker();
        } catch (RuntimeException) {
            return [503, 'worker unavailable'];
        }

        return [202, 'queued'];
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
