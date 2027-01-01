<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FileAccess;
use Sernuvio\Core\FileManager;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\SiteFiles;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Dateimanager je Webseite. Erreichbar für alle, die die Webseite sehen dürfen:
 * Wer einen FTP-Zugang dazu hat, käme ohnehin an dieselben Dateien.
 */
final class FileController
{
    public function index(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = $this->path();

        try {
            $entries = $manager->listDirectory($path);
            $error = null;
        } catch (RuntimeException $exception) {
            $entries = [];
            $error = $exception->getMessage();
            $path = '';
        }

        View::render('files/index', [
            'title' => t('files.title'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('files.title')],
            ],
            'website' => $website,
            'path' => $path,
            'parent' => $path === '' ? null : $manager->parentOf($path),
            'crumbs' => $manager->breadcrumb($path),
            'entries' => $entries,
            'error' => $error,
            'root' => $manager->root(),
            'rootWritable' => $error === null && is_writable($manager->resolve($path)),
            'canRepair' => FileAccess::available(),
            'maxUpload' => (int) \Sernuvio\Core\App::config('files.max_upload_bytes', 0),
        ]);
    }

    public function download(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        try {
            $file = $manager->open($this->path());
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
            Response::redirect($this->back($website, $manager->parentOf($this->path())));
        }

        header('Content-Type: application/octet-stream');
        // Dateinamen stammen vom Kunden: Anführungszeichen und Steuerzeichen nicht in den Kopf
        $name = $file['name'];
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $name)
            . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . (string) $file['size']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        fpassthru($file['handle']);
        exit;
    }

    /** Datei oder Ordner als ZIP herunterladen. */
    public function zip(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }
        // Ein großer Ordner dauert; andere Seiten derselben Sitzung sollen nicht warten
        session_write_close();
        try {
            $file = $manager->archive()->pack($this->path());
        } catch (RuntimeException $exception) {
            session_start();
            Flash::set('error', $exception->getMessage());
            Response::redirect($this->back($website, $this->path()));
        }
        $name = $file['name'] === 'webseite.zip' ? $website['domain'] . '.zip' : $file['name'];
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $name)
            . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . $file['size']);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        fpassthru($file['handle']);
        exit;
    }

    /** Ein ZIP-Archiv in seinen Ordner entpacken. */
    public function unzip(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }
        $path = Input::text('path');
        try {
            Flash::set('success', SiteFiles::unzipped(SiteFiles::change($website, 'unzip', ['path' => $path, 'replace' => Input::bool('replace') ? '1' : ''])));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }
        Response::redirect($this->back($website, dirname($path) === '.' ? '' : dirname($path)));
    }

    public function edit(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = $this->path();

        try {
            $content = $manager->read($path);
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
            Response::redirect($this->back($website, $manager->parentOf($path)));
        }

        View::render('files/edit', [
            'title' => basename($path),
            'breadcrumb' => [
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('files.title'), 'url' => $this->back($website, $manager->parentOf($path))],
                ['label' => basename($path)],
            ],
            'website' => $website,
            'path' => $path,
            'parent' => $manager->parentOf($path),
            'content' => $content,
            'writable' => $manager->canWrite($path),
            'canRepair' => FileAccess::available(),
        ]);
    }

    public function save(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = Input::text('path');

        try {
            SiteFiles::change($website, 'save', ['path' => $path, 'content' => Input::raw('content')]);
            Flash::set('success', t('flash.file_saved'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect('/websites/' . (int) $website['id'] . '/files/edit?path=' . rawurlencode($path));
    }

    /** Hochgeladene Dateien und Ordner für das Panel beschreibbar machen. */
    public function repair(array $params = []): void
    {
        [$website] = $this->open($params);
        if ($website === null) {
            return;
        }
        try {
            $stand = FileAccess::repair($website);
            if ($stand['left'] > 0) {
                Flash::set('error', t('files.repair_left', ['count' => $stand['left'], 'example' => $stand['example']])
                    . (Auth::isAdmin() ? ' ' . t('files.repair_left_admin', ['path' => (string) $website['document_root']]) : ''));
            }
            if ($stand['changed'] > 0 || $stand['left'] === 0) {
                Flash::set('success', t('files.repaired', ['count' => $stand['changed']]));
            }
            AuditLog::record('files_repaired', (string) $website['domain'], (string) $stand['changed']);
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        $pfad = Input::text('path');
        Response::redirect(Input::text('file') === '1' ? '/websites/' . (int) $website['id'] . '/files/edit?path=' . rawurlencode($pfad) : $this->back($website, $pfad));
    }

    public function upload(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = Input::text('path');
        $files = $_FILES['files'] ?? null;
        $done = 0;

        try {
            if (!is_array($files) || !is_array($files['name'] ?? null)) {
                throw new RuntimeException(t('msg.es_wurde_nichts_ausgewaehlt'));
            }

            // Quote vor dem ersten Schreiben prüfen: lieber gar nichts
            // hochladen als die Hälfte und dann eine Fehlermeldung.
            $zusammen = 0;
            foreach (array_keys($files['name']) as $index) {
                if ((int) $files['error'][$index] !== UPLOAD_ERR_NO_FILE) {
                    $zusammen += (int) $files['size'][$index];
                }
            }

            $quote = PlanManager::withQuota($website, 'disk', $zusammen);
            if ($quote !== '') {
                throw new RuntimeException($quote);
            }

            foreach (array_keys($files['name']) as $index) {
                if ((int) $files['error'][$index] === UPLOAD_ERR_NO_FILE) {
                    continue;
                }

                $manager->storeUpload($path, [
                    'name' => $files['name'][$index],
                    'tmp_name' => $files['tmp_name'][$index],
                    'size' => $files['size'][$index],
                    'error' => $files['error'][$index],
                ]);
                $done++;
            }

            Flash::set($done > 0 ? 'success' : 'error', $done > 0
                ? t('flash.files_uploaded', ['count' => $done])
                : t('flash.file_nothing'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($this->back($website, $path));
    }

    public function create(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = Input::text('path');
        $name = Input::text('name');
        $isDirectory = Input::text('kind') !== 'file';

        try {
            if ($isDirectory) {
                $manager->createDirectory($path, $name);
            } else {
                $manager->createFile($path, $name);
            }
            Flash::set('success', t($isDirectory ? 'flash.folder_created' : 'flash.file_created'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($this->back($website, $path));
    }

    public function rename(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = Input::text('path');

        try {
            $manager->rename($path, Input::text('name'));
            Flash::set('success', t('flash.file_renamed'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($this->back($website, $manager->parentOf($path)));
    }

    public function delete(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $path = Input::text('path');
        $parent = $manager->parentOf($path);

        try {
            $manager->delete($path);
            Flash::set('success', t('flash.file_deleted'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect($this->back($website, $parent));
    }

    // -----------------------------------------------------------------------

    /**
     * Webseite laden, Sichtbarkeit prüfen und den Dateimanager öffnen.
     * @return array{0: array<string, mixed>|null, 1: FileManager|null}
     */
    private function open(array $params): array
    {
        if (!FileManager::isEnabled()) {
            $this->fail(404, t('files.disabled'));

            return [null, null];
        }

        $repository = new WebsiteRepository();
        $id = (int) ($params['id'] ?? 0);
        $website = Auth::isAdmin()
            ? $repository->find($id)
            : $repository->findForUser($id, (int) Auth::id());

        if ($website === null) {
            $this->fail(404, t('flash.website_not_found'));

            return [null, null];
        }

        try {
            return [$website, new FileManager((string) $website['document_root'])];
        } catch (RuntimeException $exception) {
            $this->fail(404, $exception->getMessage());

            return [null, null];
        }
    }

    private function path(): string
    {
        $value = $_GET['path'] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $website */
    private function back(array $website, string $path): string
    {
        $url = '/websites/' . (int) $website['id'] . '/files';

        return $path === '' ? $url : $url . '?path=' . rawurlencode($path);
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
