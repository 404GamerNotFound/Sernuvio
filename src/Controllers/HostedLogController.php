<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedLogs;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Protokolle einer Webseite auf einem Hosting-Knoten: dieselben Seiten wie
 * lokal (logs/index.php, logs/stats.php), die Daten kommen vom Knoten.
 *
 * Kein ClusterHosting::lock(): das Nachladen kommt im Takt, und Lesen ändert
 * nichts. Der Takt ist mindestens fünf Sekunden — jeder Abruf ist ein
 * signierter Auftrag an den Knoten.
 */
final class HostedLogController
{
    private const MIN_POLL = 5;

    public static function available(array $site): bool
    {
        return LogManager::isEnabled() && $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])
            && (Auth::isAdmin() || (int) $site['owner_id'] === Auth::id());
    }

    public function index(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        $base = self::base($site);
        try {
            $data = HostedLogs::normalizeIndex(ClusterHosting::request($site, 'log-index',
                ['key' => Input::query('file')], 3, 12));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites/' . (int) $site['id']);
        }
        View::render('logs/index', [
            'title' => t('logs.title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $site['name'], 'url' => '/websites/' . (int) $site['id']],
                ['label' => t('logs.title')],
            ],
            'website' => $site,
            'files' => $data['files'],
            'current' => $data['current'],
            'dir' => $data['dir'],
            'any' => $data['any'],
            'poll' => max(self::MIN_POLL, (int) App::config('logs.poll_seconds', 3)),
            'maxLines' => max(10, (int) App::config('logs.max_lines', 2000)),
            'rotated' => $data['rotated'],
            'base' => $base,
        ]);
    }

    public function tail(array $params = []): void
    {
        $site = $this->site($params, json: true);
        if ($site === null) {
            return;
        }
        $offset = Input::query('offset');
        $offset = preg_match('/^\d{1,18}$/', $offset) === 1 ? (int) $offset : -1;
        // Die Sitzung wird nicht mehr gebraucht; sie bliebe sonst für die Dauer des Abrufs gesperrt
        session_write_close();
        try {
            $result = HostedLogs::normalizeRead(ClusterHosting::request($site, 'log-read',
                ['key' => Input::query('file'), 'offset' => $offset], 3, 15));
        } catch (RuntimeException) {
            $result = HostedLogs::normalizeRead([]);
        }
        Response::json($result);
    }

    public function clear(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        $key = Input::text('file');
        try {
            ClusterHosting::request($site, 'log-clear', ['key' => $key]);
            Flash::set('success', t('flash.log_cleared'));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        Response::redirect(self::base($site) . (LogManager::isValidKey($key) ? '?file=' . rawurlencode($key) : ''));
    }

    public function stats(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        try {
            $data = ClusterHosting::request($site, 'log-stats', [], 3, 30);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect(self::base($site));
        }
        $readable = ($data['readable'] ?? false) === true && is_array($data['stats'] ?? null);
        View::render('logs/stats', [
            'title' => t('logs.stats_title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $site['name'], 'url' => '/websites/' . (int) $site['id']],
                ['label' => t('logs.stats_title')],
            ],
            'website' => $site,
            'stats' => $readable ? $data['stats'] : null,
            'readable' => $readable,
            'mb' => (int) (\Sernuvio\Core\AccessStats::MAX_BYTES / 1048576),
            'base' => self::base($site),
        ]);
    }

    /** Eine gedrehte Kopie, in Stücken vom Knoten geholt. */
    public function download(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        $arguments = ['key' => (string) Input::query('key'), 'name' => (string) Input::query('name')];
        try {
            $chunk = ClusterHosting::request($site, 'log-chunk', $arguments + ['offset' => 0], 4, 60);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect(self::base($site));
        }
        $name = $chunk['name'] ?? '';
        if (!is_string($name) || preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $name) !== 1 || !is_int($chunk['size'] ?? null)) {
            Flash::set('error', t('logs.rotated_missing'));
            Response::redirect(self::base($site));
        }
        session_write_close();
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . (string) $chunk['size']);
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        $sent = 0;
        while (true) {
            $data = base64_decode((string) ($chunk['data'] ?? ''), true);
            if ($data === false || ($chunk['offset'] ?? null) !== $sent + strlen($data)) {
                break;
            }
            echo $data;
            flush();
            $sent += strlen($data);
            if (($chunk['done'] ?? true) === true || $data === '' || connection_aborted()) {
                break;
            }
            try {
                $chunk = ClusterHosting::request($site, 'log-chunk', $arguments + ['offset' => $sent], 4, 60);
            } catch (RuntimeException) {
                break;
            }
        }
        exit;
    }

    private function site(array $params, bool $json = false): ?array
    {
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !self::available($site)) {
            http_response_code(404);
            if ($json) {
                header('Content-Type: application/json; charset=utf-8');
                echo '{}';
            } else {
                View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                    'message' => t('flash.website_not_found')]);
            }
            return null;
        }

        return $site;
    }

    private static function base(array $site): string
    {
        return '/websites/' . (int) $site['id'] . '/hosting/logs';
    }
}
