<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GitActions;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\HostedGit;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Der Git-Reiter für Webseiten auf einem Hosting-Knoten: dieselbe Vorlage
 * (git/panel.php), dieselben Knöpfe, jeder wird zu einem Auftrag `git-*`.
 * Recht wie lokal: `FeatureAccess` mit `git`.
 */
final class HostedGitController
{
    public static function available(array $site): bool
    {
        return GitManager::isEnabled() && $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])
            && FeatureAccess::onWebsite($site, 'git');
    }

    /** Die Adresse für den Git-Dienst. Der Hauptserver reicht weiter (GitWebhookController::receiveHosted). */
    public static function webhookUrl(array $site): string
    {
        return App::baseUrl() . '/hooks/git/site/' . (int) $site['id'];
    }

    /** @return array{git: ?array<string, mixed>, gitError: ?string, gitReadonly: bool} */
    public static function panel(array $site): array
    {
        try {
            return ['git' => HostedGit::normalize(ClusterHosting::request($site, 'git-status', [], 3, 15)),
                'gitError' => null, 'gitReadonly' => !FeatureAccess::canOperate($site, 'git')];
        } catch (RuntimeException $error) {
            return ['git' => null, 'gitError' => $error->getMessage(), 'gitReadonly' => true];
        }
    }

    public function save(array $params = []): void
    {
        $this->send($params, 'git-save', static fn (): array => [
            'url' => Input::text('url'), 'branch' => Input::text('branch'), 'auth_mode' => Input::text('auth_mode'),
            'username' => Input::text('username'), 'target_path' => Input::text('target_path'),
            'key_source' => Input::text('key_source'), 'secret' => Input::raw('secret'),
        ]);
    }

    public function newKey(array $params = []): void
    {
        $this->send($params, 'git-key');
    }

    public function probe(array $params = []): void
    {
        $this->send($params, 'git-probe', timeout: 45);
    }

    public function pull(array $params = []): void
    {
        $this->send($params, 'git-queue');
    }

    public function fetch(array $params = []): void
    {
        $this->send($params, 'git-queue', static fn (): array => ['action' => 'fetch']);
    }

    public function deploy(array $params = []): void
    {
        $this->send($params, 'git-queue', static fn (): array => ['action' => 'deploy']);
    }

    public function webhook(array $params = []): void
    {
        $this->send($params, 'git-webhook-secret', static fn (array $site): array => ['url' => self::webhookUrl($site)]);
    }

    public function composer(array $params = []): void
    {
        $this->send($params, 'git-composer', static fn (): array => ['enabled' => Input::bool('enabled')]);
    }

    public function destroy(array $params = []): void
    {
        $this->send($params, 'git-delete', static fn (): array => ['remove_clone' => Input::bool('remove_clone')]);
    }

    /** @param ?callable(array<string, mixed>): array<string, mixed> $arguments */
    private function send(array $params, string $operation, ?callable $arguments = null, int $timeout = 35): void
    {
        $lock = ClusterHosting::lock();
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !self::available($site) || !FeatureAccess::canOperate($site, 'git')) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);
            return;
        }
        try {
            $data = ClusterHosting::request($site, $operation, $arguments === null ? [] : $arguments($site), 4, $timeout);
            GitActions::flash(HostedGit::messages($data));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        unset($lock);
        Response::redirect('/websites/' . (int) $site['id'] . '?tab=git');
    }
}
