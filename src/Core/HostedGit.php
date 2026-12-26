<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GitRepository;

/**
 * Git für Webseiten auf einem Hosting-Knoten.
 *
 * Klon, Zugangsdaten, Webhook-Geheimnis und Arbeiter (`bin/git-worker.php`)
 * liegen auf dem Knoten. Was die Knöpfe tun, ist dasselbe wie lokal
 * (`GitActions`); der Klon isolierter Webseiten liegt im `storage/` des
 * Panels (`GitManager::repoDir()`), veröffentlicht wird ins Jail mit Gruppe und
 * Standard-ACL der Webseite.
 *
 * Der Webhook kommt am Hauptserver an (`/hooks/git/site/{id}`) und wird als
 * `git-webhook` hierher weitergereicht. Die Signatur prüft dieser Knoten,
 * denn nur er kennt das Geheimnis (`GitWebhook::handle()`).
 *
 * Geheimnisse reisen nie zurück: der Stand enthält nur, ob es sie gibt.
 */
final class HostedGit
{
    public const OPERATIONS = ['git-status', 'git-save', 'git-key', 'git-probe', 'git-queue',
        'git-webhook-secret', 'git-composer', 'git-delete', 'git-webhook'];

    private const LOG_LIMIT = 6000;

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!GitManager::isEnabled()) {
            throw new RuntimeException(t('flash.git_disabled'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $text = static fn (string $key, int $limit = 4096): string
            => is_string($input[$key] ?? null) ? substr($input[$key], 0, $limit) : '';
        $repository = (new GitRepository())->findWithSecretForWebsite((int) $site['id']);

        if ($operation === 'git-webhook') {
            $body = base64_decode($text('body', GitWebhook::MAX_BODY * 2), true);
            [$status, $answer] = $repository === null || $body === false ? [404, 'not found']
                : GitWebhook::handle((int) $repository['id'], $body, $text('signature', 100), $text('event', 40));

            return ['status' => $status, 'text' => $answer];
        }
        if ($operation === 'git-status') {
            return self::snapshot($site);
        }
        if ($operation === 'git-save') {
            $messages = GitActions::save($site, [
                'url' => $text('url', 500), 'branch' => $text('branch', 200), 'auth_mode' => $text('auth_mode', 10),
                'username' => $text('username', 200), 'target_path' => $text('target_path', 500),
                'key_source' => $text('key_source', 10), 'secret' => $text('secret', 20000),
            ]);

            return self::snapshot($site) + ['messages' => $messages];
        }
        if ($repository === null) {
            throw new RuntimeException(t('flash.git_not_connected'));
        }
        $messages = match ($operation) {
            'git-key' => GitActions::newKey($site, $repository),
            'git-probe' => GitActions::probe($repository),
            'git-queue' => GitActions::queue($site, $repository,
                in_array($text('action', 10), ['fetch', 'deploy'], true) ? $text('action', 10) : null),
            'git-webhook-secret' => self::webhookSecret($repository, $text('url', 300)),
            'git-composer' => GitActions::composer($repository, ($input['enabled'] ?? false) === true),
            'git-delete' => GitActions::destroy($site, $repository, ($input['remove_clone'] ?? false) === true),
            default => throw new RuntimeException(t('hosting.invalid_request')),
        };

        return self::snapshot($site) + ['messages' => $messages];
    }

    /**
     * Die Adresse schickt der Hauptserver mit: nur er weiß, unter welcher
     * öffentlichen Adresse er erreichbar ist. Sie landet nur in der Meldung.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function webhookSecret(array $repository, string $url): array
    {
        if (preg_match('#^https?://[^\s/]+(/[A-Za-z0-9/_.-]*)?$#D', $url) !== 1) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }

        return GitActions::webhook($repository, $url);
    }

    /** @return array<string, mixed> */
    public static function snapshot(array $site): array
    {
        $manager = new GitManager();
        $repository = (new GitRepository())->forWebsite((int) $site['id']);
        $jobs = [];
        foreach ($repository === null ? [] : $manager->jobs((int) $repository['id']) as $job) {
            $log = (string) ($job['log'] ?? '');
            $jobs[] = ['id' => (string) ($job['id'] ?? ''), 'action' => (string) ($job['action'] ?? ''),
                'status' => (string) ($job['status'] ?? ''), 'created_at' => (string) ($job['created_at'] ?? ''),
                'log' => strlen($log) > self::LOG_LIMIT ? '…' . substr($log, -self::LOG_LIMIT) : $log];
        }

        return [
            'repository' => $repository === null ? null : [
                'id' => (int) $repository['id'], 'url' => (string) $repository['url'],
                'branch' => (string) $repository['branch'], 'auth_mode' => (string) $repository['auth_mode'],
                'username' => (string) $repository['username'], 'public_key' => (string) $repository['public_key'],
                'target_path' => (string) $repository['target_path'],
                'last_commit' => (string) ($repository['last_commit'] ?? ''),
                'last_deployed_at' => (string) ($repository['last_deployed_at'] ?? ''),
                'composer_after_deploy' => (int) ($repository['composer_after_deploy'] ?? 0),
                'has_secret' => (int) $repository['has_secret'], 'has_webhook' => (int) $repository['has_webhook'],
            ],
            'cloned' => $manager->isCloned($site) || ($repository !== null && $manager->needsReclone($repository, $site)),
            'commits' => $repository === null ? [] : $manager->log($repository, $site),
            'behind' => $repository === null ? null : $manager->behind($repository, $site),
            'branches' => $manager->localBranches($site),
            'jobs' => $jobs,
            'busy' => $repository !== null && $manager->hasUnfinishedJob((int) $repository['id']),
            'version' => $manager->version(),
            'target' => $repository === null ? (string) $site['document_root'] : $manager->targetPath($repository, $site),
            'target_base' => $manager->targetBase($site),
        ];
    }

    // --- Hauptserver ----------------------------------------------------

    /** Für git/panel.php. @return array<string, mixed> */
    public static function normalize(array $data): array
    {
        $string = static fn (mixed $value): string => is_string($value) ? $value : '';
        $repo = is_array($data['repository'] ?? null) && is_int($data['repository']['id'] ?? null) ? $data['repository'] : null;
        $repository = $repo === null ? null : [
            'id' => $repo['id'], 'url' => $string($repo['url'] ?? null), 'branch' => $string($repo['branch'] ?? null),
            'auth_mode' => in_array($repo['auth_mode'] ?? null, GitManager::AUTH_MODES, true) ? $repo['auth_mode'] : 'none',
            'username' => $string($repo['username'] ?? null), 'public_key' => $string($repo['public_key'] ?? null),
            'target_path' => $string($repo['target_path'] ?? null), 'last_commit' => $string($repo['last_commit'] ?? null),
            'last_deployed_at' => $string($repo['last_deployed_at'] ?? null),
            'composer_after_deploy' => ($repo['composer_after_deploy'] ?? 0) === 1 ? 1 : 0,
            'has_secret' => ($repo['has_secret'] ?? 0) === 1 ? 1 : 0, 'has_webhook' => ($repo['has_webhook'] ?? 0) === 1 ? 1 : 0,
        ];
        $commits = [];
        foreach (is_array($data['commits'] ?? null) ? $data['commits'] : [] as $commit) {
            if (is_array($commit) && is_string($commit['commit'] ?? null)) {
                $commits[] = ['commit' => $commit['commit'], 'short' => $string($commit['short'] ?? null),
                    'author' => $string($commit['author'] ?? null), 'date' => $string($commit['date'] ?? null),
                    'subject' => $string($commit['subject'] ?? null)];
            }
        }
        $jobs = [];
        foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $job) {
            if (is_array($job)) {
                $jobs[] = ['id' => preg_replace('/[^A-Za-z0-9-]/', '', $string($job['id'] ?? null)),
                    'action' => in_array($job['action'] ?? null, ['clone', 'update', 'fetch', 'deploy'], true) ? $job['action'] : 'update',
                    'status' => in_array($job['status'] ?? null, [GitManager::JOB_PENDING, GitManager::JOB_RUNNING,
                        GitManager::JOB_DONE, GitManager::JOB_FAILED], true) ? $job['status'] : GitManager::JOB_PENDING,
                    'created_at' => $string($job['created_at'] ?? null), 'log' => $string($job['log'] ?? null)];
            }
        }

        return [
            'repository' => $repository,
            'cloned' => ($data['cloned'] ?? false) === true,
            'commits' => $commits,
            'behind' => is_int($data['behind'] ?? null) ? $data['behind'] : null,
            'branches' => array_values(array_filter(is_array($data['branches'] ?? null) ? $data['branches'] : [], 'is_string')),
            'jobs' => $jobs,
            'busy' => ($data['busy'] ?? false) === true,
            'version' => is_string($data['version'] ?? null) ? $data['version'] : null,
            'target' => $string($data['target'] ?? null),
            'target_base' => $string($data['target_base'] ?? null),
        ];
    }

    /** Die Meldungen aus einer Antwort, nur bekannte Arten. @return list<array{0: string, 1: string}> */
    public static function messages(array $data): array
    {
        $messages = [];
        foreach (is_array($data['messages'] ?? null) ? $data['messages'] : [] as $message) {
            if (is_array($message) && in_array($message[0] ?? null, ['success', 'error', 'info', 'output'], true)
                && is_string($message[1] ?? null)) {
                $messages[] = [$message[0], $message[1]];
            }
        }

        return $messages;
    }
}
