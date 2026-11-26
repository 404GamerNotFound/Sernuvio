<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Vorschaubilder der Webseiten: ausliefern und auffrischen.
 *
 * Die Bilder liegen außerhalb des Webroots und gehen nur an die, die die
 * Webseite ohnehin sehen dürfen — ein Vorschaubild zeigt, wie eine Seite
 * aussieht, und sei es eine, die noch niemand kennen soll.
 */
final class ScreenshotController
{
    /** Liefert das Bild aus. */
    public function show(array $params = []): void
    {
        [$website, $shots] = $this->open($params);
        if ($website === null) {
            return;
        }

        $id = (int) $website['id'];
        $klein = (string) Input::query('size') === 'klein';
        $file = $shots->file($id, $klein);
        if ($klein && !is_file($file)) {
            $file = $shots->file($id);
        }

        if (!is_file($file)) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Für diese Webseite gibt es noch kein Vorschaubild.';

            return;
        }

        $stand = (int) filemtime($file);
        $marke = '"' . md5($id . ':' . $stand) . '"';

        // Der Browser soll das Bild behalten, aber nur für diesen Benutzer
        header('Content-Type: image/png');
        header('Cache-Control: private, max-age=300');
        header('ETag: ' . $marke);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $stand) . ' GMT');
        header('X-Content-Type-Options: nosniff');

        $bekannt = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
        if ($bekannt !== '' && $bekannt === $marke) {
            http_response_code(304);

            return;
        }

        header('Content-Length: ' . (string) filesize($file));
        readfile($file);
    }

    /** Nimmt neu auf. Läuft abgekoppelt, die Seite wartet nicht darauf. */
    public function refresh(array $params = []): void
    {
        [$website, $shots] = $this->open($params);
        if ($website === null) {
            return;
        }

        $id = (int) $website['id'];
        $back = '/websites/' . $id;

        if (!$shots->available()) {
            Flash::set('error', t('flash.shot_no_browser', ['command' => ScreenshotManager::installHint()]));
            Response::redirect($back);
        }

        if ($shots->isRunning($id)) {
            Flash::set('error', t('flash.shot_busy'));
            Response::redirect($back);
        }

        try {
            $shots->start($id);
            Flash::set('success', t('flash.shot_started'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($back);
    }

    /**
     * Unterseite für das Vorschaubild. Ändert sich der Pfad, wird das alte Bild entfernt,
     * damit nicht ein Bild der bisherigen Seite stehen bleibt.
     */
    public function path(array $params = []): void
    {
        [$website, $shots] = $this->open($params);
        if ($website === null) {
            return;
        }

        $id = (int) $website['id'];
        $back = '/websites/' . $id;
        $pfad = Input::text('path');

        $problem = ScreenshotManager::pathProblem($pfad);
        if ($problem !== null) {
            Flash::set('error', t($problem));
            Response::redirect($back);
        }

        (new WebsiteRepository())->updateScreenshotPath($id, $pfad);

        if ($pfad !== (string) ($website['screenshot_path'] ?? '/')) {
            $shots->forget($id);
        }

        Flash::set('success', t('shot.path_saved'));
        Response::redirect($back);
    }

    /** @return array{0: ?array<string, mixed>, 1: ScreenshotManager} */
    private function open(array $params): array
    {
        $shots = new ScreenshotManager();

        if (!ScreenshotManager::isEnabled()) {
            http_response_code(404);

            return [null, $shots];
        }

        $repository = new WebsiteRepository();
        $id = (int) ($params['id'] ?? 0);

        $website = Auth::isAdmin()
            ? $repository->find($id)
            : $repository->findForUser($id, (int) Auth::id());

        if ($website === null) {
            http_response_code(404);

            return [null, $shots];
        }

        return [$website, $shots];
    }
}
