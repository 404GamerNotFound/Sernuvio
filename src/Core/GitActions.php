<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\GitRepository;
use Throwable;

/**
 * Was die Knöpfe im Git-Reiter tun, ohne Oberfläche.
 *
 * Gebraucht an zwei Stellen: im GitController (lokale Webseite, Werte aus dem
 * Formular) und auf dem Hosting-Knoten (HostedGit, Werte aus dem signierten
 * Auftrag). Darum hier und nicht zweimal — eine Kopie bekäme die nächste
 * Korrektur nicht mit (siehe „Gemeinsame Bausteine" in AGENTS.md).
 *
 * Jede Methode gibt die Meldungen zurück, die die Oberfläche zeigen soll, als
 * Liste von [Art, Text]; Art ist success, error, info oder output. Ausnahmen
 * verlassen die Klasse nicht.
 *
 * @phpstan-type Messages list<array{0: string, 1: string}>
 */
final class GitActions
{
    /**
     * Verbindung anlegen oder ändern.
     *
     * @param array{url?: string, branch?: string, auth_mode?: string, username?: string, target_path?: string,
     *     key_source?: string, secret?: string} $input
     * @return list<array{0: string, 1: string}>
     */
    public static function save(array $website, array $input): array
    {
        $websiteId = (int) $website['id'];
        $url = trim((string) ($input['url'] ?? ''));
        $branch = trim((string) ($input['branch'] ?? '')) ?: 'main';
        $mode = (string) ($input['auth_mode'] ?? '');
        $username = trim((string) ($input['username'] ?? ''));
        $target = trim((string) ($input['target_path'] ?? ''));
        $keySource = (string) ($input['key_source'] ?? '');
        $secretInput = (string) ($input['secret'] ?? '');

        if (!GitManager::isValidUrl($url)) {
            return [['error', t('flash.git_url_invalid')]];
        }
        if (!GitManager::isValidBranch($branch)) {
            return [['error', t('flash.git_branch_invalid')]];
        }
        if (!in_array($mode, GitManager::AUTH_MODES, true)) {
            return [['error', t('flash.git_auth_invalid')]];
        }
        if (!GitManager::authFitsUrl($mode, $url)) {
            return [['error', $mode === 'token' ? t('flash.git_token_needs_https') : t('flash.git_key_needs_ssh')]];
        }

        $git = new GitManager();

        // Leeres Ziel heißt: Dokumentenverzeichnis. Ein eigenes Ziel muss im
        // Ordner der Webseite liegen, sonst wäre es ein Schreibrecht nach außen.
        if ($target !== '') {
            $target = '/' . trim($target, '/');
            if (!$git->isAllowedTarget($target, $website)) {
                return [['error', t('flash.git_target_invalid', ['dir' => $git->targetBase($website)])]];
            }
        }

        $repositories = new GitRepository();
        $existing = $repositories->findWithSecretForWebsite($websiteId);

        try {
            $secret = null;
            $publicKey = null;

            if ($mode === 'none') {
                $secret = '';
                $publicKey = '';
            }

            if ($mode === 'token') {
                if ($secretInput !== '') {
                    $secret = Crypto::encrypt($secretInput);
                } elseif ($existing === null || (string) $existing['auth_mode'] !== 'token'
                    || (string) $existing['secret_encrypted'] === '') {
                    return [['error', t('flash.git_token_missing')]];
                }
                $publicKey = '';
            }

            if ($mode === 'key') {
                if ($keySource === 'own') {
                    // Eigener Schlüssel: der öffentliche Teil lässt sich daraus ableiten
                    if ($secretInput === '') {
                        if ($existing === null || (string) $existing['auth_mode'] !== 'key'
                            || (string) $existing['secret_encrypted'] === '') {
                            return [['error', t('flash.git_key_missing')]];
                        }
                    } else {
                        if (!str_contains($secretInput, 'PRIVATE KEY')) {
                            return [['error', t('flash.git_key_invalid')]];
                        }
                        $secret = Crypto::encrypt($secretInput);
                        $publicKey = '';
                    }
                } elseif ($existing === null || (string) $existing['auth_mode'] !== 'key'
                    || (string) $existing['public_key'] === '') {
                    // Neuer Schlüssel von Sernuvio
                    $pair = $git->generateKeyPair((string) $website['domain']);
                    $secret = Crypto::encrypt($pair['private']);
                    $publicKey = $pair['public'];
                }
            }

            if ($existing === null) {
                $repositories->create($websiteId, $url, $branch, $mode, $username, $secret ?? '', $publicKey ?? '', $target);
                AuditLog::record('git_connected', (string) $website['domain']);

                return [['success', t('flash.git_connected')]];
            }

            $id = (int) $existing['id'];
            $urlChanged = (string) $existing['url'] !== $url;
            $repositories->update($id, $url, $branch, $mode, $username, $target, $secret, $publicKey);

            // Eine andere Adresse passt nicht zum vorhandenen Klon. Lieber weg
            // damit, als später mit einem fremden Verlauf zu arbeiten.
            if ($urlChanged && ($git->isCloned($website) || $git->needsReclone($existing, $website))) {
                $git->removeClone($website);
                $repositories->resetState($id);

                return [['success', t('flash.git_url_changed')]];
            }

            return [['success', t('flash.git_saved')]];
        } catch (RuntimeException $exception) {
            return [['error', $exception->getMessage()]];
        } catch (Throwable) {
            return [['error', t('flash.git_failed')]];
        }
    }

    /** Neuer Deploy-Key; der alte wird damit unbrauchbar. @return list<array{0: string, 1: string}> */
    public static function newKey(array $website, array $repository): array
    {
        try {
            $pair = (new GitManager())->generateKeyPair((string) $website['domain']);
            (new GitRepository())->update((int) $repository['id'], (string) $repository['url'], (string) $repository['branch'],
                'key', (string) $repository['username'], (string) $repository['target_path'],
                Crypto::encrypt($pair['private']), $pair['public']);

            return [['success', t('flash.git_key_created')]];
        } catch (RuntimeException $exception) {
            return [['error', $exception->getMessage()]];
        }
    }

    /** Erreichbarkeit und Zugang prüfen, ohne etwas zu verändern. @return list<array{0: string, 1: string}> */
    public static function probe(array $repository): array
    {
        try {
            $result = (new GitManager())->probe($repository);
            if (!$result['ok']) {
                return [['error', t('flash.git_probe_failed')], ['output', (string) $result['output']]];
            }
            $messages = [['success', t('flash.git_probe_ok', ['count' => count($result['branches'])])]];
            if ($result['branches'] !== []) {
                $messages[] = ['output', implode(', ', array_slice($result['branches'], 0, 40))];
            }

            return $messages;
        } catch (RuntimeException $exception) {
            return [['error', $exception->getMessage()]];
        }
    }

    /**
     * Einen Auftrag einreihen. null: der Alltagsknopf — beim ersten Mal klonen,
     * danach holen und veröffentlichen.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function queue(array $website, array $repository, ?string $action): array
    {
        $git = new GitManager();
        $id = (int) $repository['id'];
        if ($git->hasUnfinishedJob($id)) {
            return [['error', t('flash.git_busy')]];
        }
        $cloned = $git->isCloned($website) || $git->needsReclone($repository, $website);
        $action ??= $cloned ? 'update' : 'clone';
        if (!in_array($action, ['update', 'clone', 'fetch', 'deploy'], true)) {
            return [['error', t('hosting.invalid_request')]];
        }
        if (!$cloned && $action !== 'clone') {
            return [['error', t('flash.git_not_cloned')]];
        }
        try {
            $git->createJob($action, $id);
            $git->startWorker();

            return [['success', t('flash.git_job_' . $action)]];
        } catch (RuntimeException $exception) {
            return [['error', $exception->getMessage()]];
        }
    }

    /**
     * Webhook-Geheimnis einrichten oder erneuern. Die Adresse gibt der Aufrufer
     * vor: lokal GitWebhook::url(), für Webseiten auf einem Knoten die Adresse
     * des Hauptservers, der den Aufruf weiterreicht.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function webhook(array $repository, string $url): array
    {
        $secret = GitWebhook::newSecret();
        (new GitRepository())->setWebhookSecret((int) $repository['id'], Crypto::encrypt($secret));

        return [['info', t('flash.git_webhook_created', ['url' => $url, 'secret' => $secret])]];
    }

    /** @return list<array{0: string, 1: string}> */
    public static function composer(array $repository, bool $enabled): array
    {
        (new GitRepository())->setComposerAfterDeploy((int) $repository['id'], $enabled);

        return [['success', t($enabled ? 'git.composer_on' : 'git.composer_off')]];
    }

    /** Verbindung trennen; das Veröffentlichte bleibt liegen. @return list<array{0: string, 1: string}> */
    public static function destroy(array $website, array $repository, bool $removeClone): array
    {
        $git = new GitManager();
        if ($git->hasUnfinishedJob((int) $repository['id'])) {
            return [['error', t('flash.git_busy')]];
        }
        $removed = !$removeClone || !$git->isCloned($website) || $git->removeClone($website);
        if ($removeClone) {
            $git->removeOldClone($website);
        }
        (new GitRepository())->delete((int) $repository['id']);
        if ($removed) {
            AuditLog::record('git_removed', (string) $website['domain']);
        }

        return [[$removed ? 'success' : 'error', $removed ? t('flash.git_disconnected') : t('flash.git_clone_not_removed')]];
    }

    /** Die Meldungen als Flash setzen. @param list<array{0: string, 1: string}> $messages */
    public static function flash(array $messages): void
    {
        foreach ($messages as [$type, $text]) {
            if (in_array($type, ['success', 'error', 'info', 'output'], true) && is_string($text) && $text !== '') {
                Flash::set($type, $type === 'output' ? mb_substr($text, 0, 4000) : $text);
            }
        }
    }
}
