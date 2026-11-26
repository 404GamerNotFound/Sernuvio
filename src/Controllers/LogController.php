<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\App;
use Sernuvio\Core\AccessStats;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Protokolle einer Webseite: ansehen, laufend nachladen, leeren.
 *
 * Wie beim Dateimanager auch für zugeordnete Benutzer: im Protokoll steht,
 * was auf ihrer eigenen Webseite passiert.
 */
final class LogController
{
    /** Die Ansicht. Der Inhalt kommt danach über tail() nach. */
    public function index(array $params = []): void
    {
        [$website, $logs] = $this->open($params);
        if ($website === null) {
            return;
        }

        $dateien = $logs->available($website);
        $key = Input::query('file');

        if (!LogManager::isValidKey($key)) {
            $key = (string) (LogManager::keys()[0] ?? 'access');
        }

        View::render('logs/index', [
            'title' => t('logs.title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('logs.title')],
            ],
            'website' => $website,
            'files' => $dateien,
            'current' => $key,
            'path' => $logs->path($website, $key) ?? '',
            'canClear' => $logs->canClear($website, $key),
            'any' => $logs->anyReadable($website),
            'poll' => max(1, (int) App::config('logs.poll_seconds', 3)),
            'maxLines' => max(10, (int) App::config('logs.max_lines', 2000)),
            'rotated' => $logs->path($website, $key) === null ? [] : LogManager::rotated((string) $logs->path($website, $key)),
        ]);
    }

    /**
     * Neue Zeilen als JSON. Das ist der Teil, den die Ansicht im Takt abruft;
     * übertragen wird nur, was seit dem letzten Mal dazugekommen ist.
     */
    public function tail(array $params = []): void
    {
        [$website, $logs] = $this->open($params);
        if ($website === null) {
            return;
        }

        $key = Input::query('file');
        $offset = Input::query('offset');
        $offset = preg_match('/^\d{1,18}$/', $offset) === 1 ? (int) $offset : -1;

        $ergebnis = $logs->read($website, $key, $offset);

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        echo json_encode($ergebnis, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** Leert eine Protokolldatei. */
    public function clear(array $params = []): void
    {
        [$website, $logs] = $this->open($params);
        if ($website === null) {
            return;
        }

        $key = Input::text('file');
        $back = '/websites/' . (int) $website['id'] . '/logs'
            . (LogManager::isValidKey($key) ? '?file=' . rawurlencode($key) : '');

        if (!LogManager::isValidKey($key)) {
            Flash::set('error', t('flash.log_unknown'));
            Response::redirect($back);
        }

        $geleert = $logs->clear($website, $key);

        Flash::set(
            $geleert ? 'success' : 'error',
            $geleert ? t('flash.log_cleared') : t('flash.log_not_writable')
        );

        Response::redirect($back);
    }

    /** @return array{0: ?array<string, mixed>, 1: LogManager} */
    /** Eine gedrehte Kopie zum Herunterladen. Der Name muss in der Liste der Webseite stehen. */
    public function download(array $params = []): void
    {
        [$website, $logs] = $this->open($params);
        if ($website === null) {
            return;
        }

        $key = (string) Input::query('key');
        $aktiv = LogManager::isValidKey($key) ? $logs->path($website, $key) : null;
        $name = (string) Input::query('name');

        $gefunden = null;
        foreach ($aktiv === null ? [] : LogManager::rotated($aktiv) as $datei) {
            if ($datei['name'] === $name) {
                $gefunden = $datei;
            }
        }

        if ($gefunden === null) {
            $this->fail(404, t('logs.rotated_missing'));

            return;
        }

        $pfad = dirname((string) $aktiv) . '/' . $gefunden['name'];
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $gefunden['size']);
        header('Content-Disposition: attachment; filename="' . $gefunden['name'] . '"');
        header('X-Content-Type-Options: nosniff');
        readfile($pfad);
        exit;
    }

    /** Auswertung des Zugriffsprotokolls: Anfragen je Tag, Statuscodes, Pfade und Adressen. */
    public function stats(array $params = []): void
    {
        [$website, $logs] = $this->open($params);
        if ($website === null) {
            return;
        }

        $key = LogManager::isValidKey('access') ? 'access' : (string) (LogManager::keys()[0] ?? '');
        $pfad = $key === '' ? null : $logs->path($website, $key);
        $lesbar = $pfad !== null && is_file($pfad) && is_readable($pfad);

        View::render('logs/stats', [
            'title' => t('logs.stats_title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('logs.stats_title')],
            ],
            'website' => $website,
            'stats' => $lesbar ? AccessStats::fromFile($pfad) : null,
            'readable' => $lesbar,
            'mb' => (int) (AccessStats::MAX_BYTES / 1048576),
        ]);
    }

    private function open(array $params): array
    {
        $logs = new LogManager();

        if (!LogManager::isEnabled()) {
            $this->fail(404, t('flash.log_disabled'));

            return [null, $logs];
        }

        $repository = new WebsiteRepository();
        $id = (int) ($params['id'] ?? 0);

        $website = Auth::isAdmin()
            ? $repository->find($id)
            : $repository->findForUser($id, (int) Auth::id());

        if ($website === null) {
            $this->fail(404, t('flash.website_not_found'));

            return [null, $logs];
        }

        return [$website, $logs];
    }

    private function fail(int $code, string $message): void
    {
        http_response_code($code);
        View::render('error', [
            'title' => t('error.title', ['code' => $code]),
            'code' => $code,
            'message' => $message,
        ]);
    }
}
