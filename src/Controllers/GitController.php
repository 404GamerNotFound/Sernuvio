<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GitActions;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\GitWebhook;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Git-Anbindung einer Webseite: verbinden, holen, veröffentlichen.
 *
 * Was die Knöpfe tun, steht in Core\GitActions; dieselben Schritte laufen für
 * Webseiten auf einem Hosting-Knoten dort über HostedGit.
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

        GitActions::flash(GitActions::save($website, [
            'url' => Input::text('url'),
            'branch' => Input::text('branch'),
            'auth_mode' => Input::text('auth_mode'),
            'username' => Input::text('username'),
            'target_path' => Input::text('target_path'),
            'key_source' => Input::text('key_source'),
            'secret' => Input::raw('secret'),
        ]));
        Response::redirect(self::back($website));
    }

    /** Erzeugt einen neuen Deploy-Key. Der alte wird damit unbrauchbar. */
    public function newKey(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        GitActions::flash(GitActions::newKey($website, $repository));
        Response::redirect(self::back($website));
    }

    /** Prüft Erreichbarkeit und Zugang, ohne etwas zu verändern. */
    public function probe(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        GitActions::flash(GitActions::probe($repository));
        Response::redirect(self::back($website));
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

        GitActions::flash(GitActions::webhook($repository, GitWebhook::url((int) $repository['id'])));
        Response::redirect(self::back($website));
    }

    /** Schalter: nach jedem Veröffentlichen composer install einreihen. */
    public function composer(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        GitActions::flash(GitActions::composer($repository, Input::bool('enabled')));
        Response::redirect(self::back($website));
    }

    private function queue(array $params, ?string $action): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        GitActions::flash(GitActions::queue($website, $repository, $action));
        Response::redirect(self::back($website));
    }

    /** Trennt die Verbindung. Das Veröffentlichte bleibt im Verzeichnis liegen. */
    public function destroy(array $params = []): void
    {
        [$website, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        GitActions::flash(GitActions::destroy($website, $repository, Input::bool('remove_clone')));
        Response::redirect(self::back($website));
    }

    private static function back(array $website): string
    {
        return '/websites/' . (int) $website['id'] . '#sv-git';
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
