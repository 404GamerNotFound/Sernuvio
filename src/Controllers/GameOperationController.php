<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Flash;
use Sernuvio\Core\GameOperations;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\Security;
use Sernuvio\Core\View;
use Sernuvio\Repositories\GameServerRepository;

final class GameOperationController
{
    /** Erst der Betrieb, dann die Konfiguration (CONFIG) */
    private const TABS = ['console', 'files', 'backups', 'schedules', 'settings', 'startup', 'network'];
    /** Kunden verwalten ihre Server ohne Netzwerkänderungen. */
    private const CUSTOMER_TABS = ['console', 'files', 'backups', 'schedules', 'settings', 'startup'];
    private const CONFIG = ['settings', 'startup', 'network'];

    public function show(array $params): void
    {
        $id = $params['id'];
        $operations = new GameOperations();
        $tabs = Auth::isAdmin() ? self::TABS : self::CUSTOMER_TABS;
        $tab = Input::query('tab');
        $tab = in_array($tab, $tabs, true) ? $tab : 'console';
        $server = null;
        $error = null;
        $data = [];

        header('Cache-Control: no-store');
        try {
            $this->authorize($id);
            $server = $operations->server($id);
            switch ($tab) {
                case 'console':
                    $socket = $operations->socket($id);
                    Security::sendHeaders($socket['origin']);
                    $data['socket_ready'] = true;
                    break;
                case 'files':
                    $directory = GameOperations::filePath(is_string($_GET['dir'] ?? null) ? $_GET['dir'] : '');
                    $data['directory'] = $directory;
                    $data['files'] = $operations->files($id, $directory);
                    $file = is_string($_GET['file'] ?? null) ? $_GET['file'] : '';
                    if ($file !== '') {
                        $file = GameOperations::fileName($file);
                        $data['text'] = $operations->readFile($id, rtrim($directory, '/') . '/' . $file);
                        $data['file'] = $file;
                    }
                    break;
                case 'backups':
                    $data['backups'] = $operations->backups($id);
                    break;
                case 'startup':
                    $data['startup'] = $operations->startup($id);
                    break;
                case 'network':
                    $data['allocations'] = $operations->allocations($id);
                    break;
                case 'schedules':
                    $data['schedules'] = $operations->schedules($id);
                    break;
            }
        } catch (RuntimeException $failure) {
            if ($server === null) {
                http_response_code(in_array($failure->getCode(), [403, 404, 503], true) ? $failure->getCode() : 502);
            }
            $error = $failure->getMessage();
        }

        View::render('games/show', [
            'title' => $server['name'] ?? t('games.title'),
            'breadcrumb' => [['label' => t('games.title'), 'url' => '/games'], ['label' => $server['name'] ?? t('games.manage')]],
            'id' => $id,
            'server' => $server,
            'tab' => $tab,
            'tabs' => $tabs,
            'config' => array_values(array_intersect($tabs, self::CONFIG)),
            'error' => $error,
            'data' => $data,
        ]);
    }

    public function status(array $params): void
    {
        $this->json($params['id'], static fn (GameOperations $operations): array => $operations->resources($params['id']));
    }

    public function websocket(array $params): void
    {
        $this->json($params['id'], static fn (GameOperations $operations): array => $operations->socket($params['id']));
    }

    public function command(array $params): void
    {
        if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
            $this->json($params['id'], static function (GameOperations $operations) use ($params): array {
                $operations->command($params['id'], Input::text('command'));
                return ['message' => t('games.command_sent')];
            });
            return;
        }
        $this->change($params, 'console', static fn (GameOperations $ops, string $id) => $ops->command($id, Input::text('command')));
    }

    public function power(array $params): void
    {
        $this->change($params, 'console', static fn (GameOperations $ops, string $id) => $ops->power($id, Input::text('signal')));
    }

    public function files(array $params): void
    {
        $directory = '/';
        try {
            $ops = new GameOperations();
            $id = $params['id'];
            $this->authorize($id);
            $directory = GameOperations::filePath(Input::raw('dir'));
            $action = Input::text('action');
            if ($action === 'upload') {
                $upload = $_FILES['upload'] ?? [];
                if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
                    || (int) ($upload['size'] ?? 0) > GameOperations::UPLOAD_LIMIT || !is_uploaded_file($upload['tmp_name'])) {
                    throw new RuntimeException(t('games.error_upload'));
                }
                $name = GameOperations::fileName((string) $upload['name']);
                foreach ($ops->files($id, $directory) as $entry) {
                    if ($entry['name'] === $name) {
                        throw new RuntimeException(t('games.error_upload_exists'));
                    }
                }
                $contents = file_get_contents($upload['tmp_name']);
                if ($contents === false) {
                    throw new RuntimeException(t('games.error_upload'));
                }
                $ops->writeFile($id, rtrim($directory, '/') . '/' . $name, $contents, GameOperations::UPLOAD_LIMIT);
            } elseif ($action === 'write') {
                $name = GameOperations::fileName(Input::raw('file'));
                $ops->writeFile($id, rtrim($directory, '/') . '/' . $name, Input::raw('contents'));
            } else {
                $ops->changeFile($id, $action, $directory, Input::raw('file'), Input::raw('new_name'));
            }
            Flash::set('success', t('games.operation_ok'));
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
        }

        Response::redirect($this->url($params['id'], 'files', ['dir' => $directory]));
    }

    public function backup(array $params): void
    {
        $this->change($params, 'backups', static fn (GameOperations $ops, string $id) => $ops->backupAction(
            $id, Input::text('action'), Input::text('backup'), Input::text('name'),
        ));
    }

    public function variable(array $params): void
    {
        $this->change($params, 'startup', static fn (GameOperations $ops, string $id) => $ops->setVariable($id, Input::text('key'), Input::raw('value')));
    }

    public function settings(array $params): void
    {
        $this->change($params, 'settings', function (GameOperations $ops, string $id): void {
            if (Input::text('action') === 'reinstall') {
                $this->authorize($id, true);
            }
            match (Input::text('action')) {
                'rename' => $ops->rename($id, Input::text('name')),
                'limits' => $ops->updateLimits($id, Input::int('memory'), Input::int('disk'), Input::int('cpu'), Input::int('backups'), Input::int('allocations')),
                'reinstall' => $ops->reinstall($id),
                default => throw new RuntimeException(t('games.error_action')),
            };
        });
    }

    public function network(array $params): void
    {
        $this->change($params, 'network', static fn (GameOperations $ops, string $id) => $ops->networkAction(
            $id, Input::text('action'), Input::int('allocation'), Input::text('notes'),
        ));
    }

    public function schedule(array $params): void
    {
        $this->change($params, 'schedules', static function (GameOperations $ops, string $id): void {
            $action = Input::text('action');
            if ($action === 'create') {
                $ops->createSchedule($id, Input::text('name'), Input::text('cron'), Input::text('task'), Input::text('command'), Input::bool('only_online'));
            } else {
                $ops->scheduleAction($id, Input::int('schedule'), $action);
            }
        });
    }

    public function destroy(array $params): void
    {
        try {
            $this->authorize($params['id']);
            (new GameOperations())->delete($params['id'], Input::raw('name'));
            Flash::set('success', t('games.deleted'));
            Response::redirect('/games');
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
            Response::redirect($this->url($params['id'], 'settings'));
        }
    }

    public function download(array $params): void
    {
        $ops = new GameOperations();
        $id = $params['id'];
        $backup = Input::text('backup');
        try {
            $this->authorize($id);
            $url = $backup !== '' ? $ops->backupDownload($id, $backup) : $ops->fileDownload($id, Input::raw('file'));
            header('Cache-Control: no-store');
            header('Referrer-Policy: no-referrer');
            header('Location: ' . $url, true, 303);
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
            Response::redirect($this->url($id, $backup === '' ? 'files' : 'backups'));
        }
    }

    private function change(array $params, string $tab, callable $operation): never
    {
        $id = $params['id'];
        try {
            $this->authorize($id);
            $operation(new GameOperations(), $id);
            Flash::set('success', t('games.operation_ok'));
        } catch (RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
        }

        Response::redirect($this->url($id, $tab));
    }

    private function json(string $id, callable $operation): void
    {
        session_write_close();
        header('Cache-Control: no-store');
        header('Content-Type: application/json; charset=utf-8');
        try {
            $this->authorize($id);
            $payload = $operation(new GameOperations());
        } catch (RuntimeException $failure) {
            $code = $failure->getCode();
            http_response_code($code >= 400 && $code <= 599 ? $code : 422);
            $payload = ['error' => $failure->getMessage()];
        }
        echo json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** Admins verwalten jeden Spieleserver. Kunden nur ihre eigenen, und nie die Neuinstallation. */
    private function authorize(string $id, bool $adminOnly = false): void
    {
        if (Auth::isAdmin()) {
            return;
        }
        if ($adminOnly) {
            throw new RuntimeException(t('error.403'), 403);
        }
        $user = Auth::user();
        if ($user === null || !(new GameServerRepository())->ownsIdentifier((int) $user['id'], $id)) {
            throw new RuntimeException(t('games.error_not_found'), 404);
        }
    }

    private function url(string $id, string $tab, array $query = []): string
    {
        return GameOperations::validIdentifier($id) ? '/games/' . $id . '?' . http_build_query(['tab' => $tab] + $query) : '/games';
    }
}
