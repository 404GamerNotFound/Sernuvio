<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\GitWebhook;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * Git-Anbindung einer Webseite: verbinden, holen, veröffentlichen.
 *
 * Alles läuft im Hintergrund über Aufträge, weil Klonen je nach Repository
 * und Leitung dauert. Nur die Zugangsprüfung antwortet sofort.
 */
final class GitController
{
    /** Verbindung anlegen oder ändern. */
    public function save(array $params = []): void
    {
        $website = $this->website($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $back = '/websites/' . $websiteId . '#sv-git';

        $url = Input::text('url');
        $branch = Input::text('branch') ?: 'main';
        $mode = Input::text('auth_mode');
        $username = Input::text('username');
        $target = Input::text('target_path');
        $keySource = Input::text('key_source');
        $secretInput = Input::raw('secret');

        if (!GitManager::isValidUrl($url)) {
            Flash::set('error', t('flash.git_url_invalid'));
            Response::redirect($back);
        }

        if (!GitManager::isValidBranch($branch)) {
            Flash::set('error', t('flash.git_branch_invalid'));
            Response::redirect($back);
        }

        if (!in_array($mode, GitManager::AUTH_MODES, true)) {
            Flash::set('error', t('flash.git_auth_invalid'));
            Response::redirect($back);
        }

        if (!GitManager::authFitsUrl($mode, $url)) {
            Flash::set('error', $mode === 'token' ? t('flash.git_token_needs_https') : t('flash.git_key_needs_ssh'));
            Response::redirect($back);
        }

        $git = new GitManager();

        // Leeres Ziel heißt: Dokumentenverzeichnis. Ein eigenes Ziel muss im
        // Ordner der Webseite liegen, sonst wäre es ein Schreibrecht nach außen.
        if ($target !== '') {
            $target = '/' . trim($target, '/');
            if (!$git->isAllowedTarget($target, $website)) {
                Flash::set('error', t('flash.git_target_invalid', [
                    'dir' => GitManager::websiteDir((string) $website['domain']),
                ]));
                Response::redirect($back);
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
                    Flash::set('error', t('flash.git_token_missing'));
                    Response::redirect($back);
                }

                $publicKey = '';
            }

            if ($mode === 'key') {
                if ($keySource === 'own') {
                    // Eigener Schlüssel: der öffentliche Teil lässt sich daraus ableiten
                    if ($secretInput === '') {
                        if ($existing === null || (string) $existing['auth_mode'] !== 'key'
                            || (string) $existing['secret_encrypted'] === '') {
                            Flash::set('error', t('flash.git_key_missing'));
                            Response::redirect($back);
                        }
                    } else {
                        if (!str_contains($secretInput, 'PRIVATE KEY')) {
                            Flash::set('error', t('flash.git_key_invalid'));
                            Response::redirect($back);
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
                $repositories->create(
                    $websiteId,
                    $url,
                    $branch,
                    $mode,
                    $username,
                    $secret ?? '',
                    $publicKey ?? '',
                    $target
                );

                AuditLog::record('git_connected', (string) $website['domain']);
                Flash::set('success', t('flash.git_connected'));
                Response::redirect($back);
            }

            $id = (int) $existing['id'];
            $urlChanged = (string) $existing['url'] !== $url;

            $repositories->update($id, $url, $branch, $mode, $username, $target, $secret, $publicKey);

            // Eine andere Adresse passt nicht zum vorhandenen Klon. Lieber weg
            // damit, als später mit einem fremden Verlauf zu arbeiten.
            if ($urlChanged && $git->isCloned($website)) {
                $git->removeClone($website);
                $repositories->resetState($id);
                Flash::set('success', t('flash.git_url_changed'));
                Response::redirect($back);
            }

            Flash::set('success', t('flash.git_saved'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        } catch (Throwable) {
            Flash::set('error', t('flash.git_failed'));
        }

        Response::redirect($back);
    }

    /** Erzeugt einen neuen Deploy-Key. Der alte wird damit unbrauchbar. */
    public function newKey(array $params = []): void
    {
        [$website, $repository, $repositories] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-git';

        try {
            $git = new GitManager();
            $pair = $git->generateKeyPair((string) $website['domain']);

            $repositories->update(
                (int) $repository['id'],
                (string) $repository['url'],
                (string) $repository['branch'],
                'key',
                (string) $repository['username'],
                (string) $repository['target_path'],
                Crypto::encrypt($pair['private']),
                $pair['public']
            );

            Flash::set('success', t('flash.git_key_created'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /** Prüft Erreichbarkeit und Zugang, ohne etwas zu verändern. */
    public function probe(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-git';

        try {
            $result = (new GitManager())->probe($repository);

            if ($result['ok']) {
                Flash::set('success', t('flash.git_probe_ok', ['count' => count($result['branches'])]));
                if ($result['branches'] !== []) {
                    Flash::set('output', implode(', ', array_slice($result['branches'], 0, 40)));
                }
            } else {
                Flash::set('error', t('flash.git_probe_failed'));
                Flash::set('output', $result['output']);
            }
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /**
     * Holt das Repository: beim ersten Mal klonen, danach holen und
     * veröffentlichen. Der eine Knopf, den man im Alltag braucht.
     */
    public function pull(array $params = []): void
    {
        $this->queue($params, null);
    }

    /** Nur holen, ohne zu veröffentlichen. */
    public function fetch(array $params = []): void
    {
        $this->queue($params, 'fetch');
    }

    /** Nur veröffentlichen, mit dem, was schon im Klon liegt. */
    public function deploy(array $params = []): void
    {
        $this->queue($params, 'deploy');
    }

    /**
     * Richtet das Webhook-Geheimnis ein oder erneuert es. Das neue Geheimnis steht einmal in der
     * Meldung; danach gibt es nur noch den Neuanfang über diesen Knopf.
     */
    public function webhook(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $id = (int) $repository['id'];
        $geheimnis = GitWebhook::newSecret();
        (new GitRepository())->setWebhookSecret($id, Crypto::encrypt($geheimnis));

        Flash::set('info', t('flash.git_webhook_created', [
            'url' => GitWebhook::url($id),
            'secret' => $geheimnis,
        ]));
        Response::redirect('/websites/' . (int) $website['id'] . '#sv-git');
    }

    /** Schalter: nach jedem Veröffentlichen composer install einreihen. */
    public function composer(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $an = Input::bool('enabled');
        (new GitRepository())->setComposerAfterDeploy((int) $repository['id'], $an);
        Flash::set('success', t($an ? 'git.composer_on' : 'git.composer_off'));
        Response::redirect('/websites/' . (int) $website['id'] . '#sv-git');
    }

    private function queue(array $params, ?string $action): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-git';
        $git = new GitManager();
        $id = (int) $repository['id'];

        if ($git->hasUnfinishedJob($id)) {
            Flash::set('error', t('flash.git_busy'));
            Response::redirect($back);
        }

        $cloned = $git->isCloned($website);

        if ($action === null) {
            $action = $cloned ? 'update' : 'clone';
        }

        if (!$cloned && $action !== 'clone') {
            Flash::set('error', t('flash.git_not_cloned'));
            Response::redirect($back);
        }

        try {
            $git->createJob($action, $id);
            $git->startWorker();
            Flash::set('success', t('flash.git_job_' . $action));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /** Trennt die Verbindung. Das Veröffentlichte bleibt im Verzeichnis liegen. */
    public function destroy(array $params = []): void
    {
        [$website, $repository, $repositories] = $this->open($params);
        if ($website === null) {
            return;
        }

        $back = '/websites/' . (int) $website['id'] . '#sv-git';
        $git = new GitManager();

        if ($git->hasUnfinishedJob((int) $repository['id'])) {
            Flash::set('error', t('flash.git_busy'));
            Response::redirect($back);
        }

        $removed = true;
        if (Input::bool('remove_clone') && $git->isCloned($website)) {
            $removed = $git->removeClone($website);
        }

        $repositories->delete((int) $repository['id']);

        if ($removed) {
            AuditLog::record('git_removed', (string) $website['domain']);
        }
        Flash::set($removed ? 'success' : 'error', $removed
            ? t('flash.git_disconnected')
            : t('flash.git_clone_not_removed'));

        Response::redirect($back);
    }

    /**
     * Webseite holen und prüfen, dass es eine Verbindung gibt.
     *
     * @return array{0: ?array<string, mixed>, 1: array<string, mixed>, 2: GitRepository}
     */
    private function open(array $params): array
    {
        $repositories = new GitRepository();
        $website = $this->website($params);

        if ($website === null) {
            return [null, [], $repositories];
        }

        $repository = $repositories->findWithSecretForWebsite((int) $website['id']);
        if ($repository === null) {
            Flash::set('error', t('flash.git_not_connected'));
            Response::redirect('/websites/' . (int) $website['id'] . '#sv-git');
        }

        return [$website, (array) $repository, $repositories];
    }

    /** @return ?array<string, mixed> */
    private function website(array $params): ?array
    {
        if (!GitManager::isEnabled()) {
            $this->notFound(t('flash.git_disabled'));

            return null;
        }

        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        // Nicht vorhanden und nicht erlaubt sehen gleich aus.
        if ($website === null || !FeatureAccess::canOperate($website, 'git')) {
            $this->notFound(t('flash.website_not_found'));

            return null;
        }

        return $website;
    }

    private function notFound(string $message): void
    {
        http_response_code(404);
        View::render('error', [
            'title' => t('error.title', ['code' => 404]),
            'code' => 404,
            'message' => $message,
        ]);
    }
}
