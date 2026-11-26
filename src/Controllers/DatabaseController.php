<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\MysqlManager;
use Sernuvio\Core\PhpMyAdmin;
use Sernuvio\Core\PlanManager;

use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteSqlite;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\HostedDatabaseRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteServerRepository;
use Throwable;

final class DatabaseController
{
    /** Obergrenze für eine hochgeladene SQL-Datei: 64 MB. */
    private const IMPORT_LIMIT = 67108864;

    /** Lädt eine Datenbank als SQL-Datei herunter. */
    public function export(array $params = []): void
    {
        $database = (new DatabaseRepository())->find((int) ($params['id'] ?? 0));
        if ($database === null) {
            $this->notFound();

            return;
        }

        $back = PhpMyAdmin::websiteUrl((int) $database['website_id']);
        try {
            $datei = (new BackupManager())->exportDatabase((string) $database['name']);
        } catch (\RuntimeException $failure) {
            Flash::set('error', $failure->getMessage());
            Response::redirect($back);
        }

        $dateiname = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $database['name']) . '-' . gmdate('Ymd-His') . '.sql';
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $dateiname . '"');
        header('Content-Length: ' . (string) filesize($datei));
        header('Cache-Control: no-store');
        readfile($datei);
        (new BackupManager())->removeTree(dirname($datei));
    }

    /** Spielt eine hochgeladene SQL-Datei in die Datenbank ein. Vorhandene Tabellen werden ersetzt. */
    public function import(array $params = []): void
    {
        $database = (new DatabaseRepository())->find((int) ($params['id'] ?? 0));
        if ($database === null) {
            $this->notFound();

            return;
        }

        $back = PhpMyAdmin::websiteUrl((int) $database['website_id']);
        $upload = $_FILES['dump'] ?? [];
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
            || !is_uploaded_file($upload['tmp_name'])) {
            Flash::set('error', t('db.import_upload_failed'));
            Response::redirect($back);
        }
        if ((int) $upload['size'] > self::IMPORT_LIMIT) {
            Flash::set('error', t('db.import_too_large', ['mb' => 64]));
            Response::redirect($back);
        }
        if ((int) $upload['size'] === 0) {
            Flash::set('error', t('db.import_empty'));
            Response::redirect($back);
        }

        try {
            (new BackupManager())->importDatabase((string) $database['name'], $upload['tmp_name']);
            Flash::set('success', t('db.import_done'));
        } catch (\RuntimeException $failure) {
            Flash::set('error', t('db.import_failed', ['error' => $failure->getMessage()]));
        }
        Response::redirect($back);
    }

    public function phpMyAdmin(array $params = []): void
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $database = $id === false ? null : (new DatabaseRepository())->find($id);
        if ($database === null) {
            $this->notFound();
            return;
        }

        header('Cache-Control: no-store');
        if (PhpMyAdmin::available()) {
            $url = PhpMyAdmin::launch($database);
            if ($url !== null) {
                Response::redirect($url);
            }
            Flash::set('error', t('db.phpmyadmin_account'));
        } else {
            Flash::set('error', t('db.phpmyadmin_unavailable'));
        }
        Response::redirect(PhpMyAdmin::websiteUrl((int) $database['website_id']));
    }

    /**
     * Legt Datenbank und ersten Benutzer an. Geht dabei etwas schief, werden
     * die bereits im MySQL-Server erzeugten Dinge wieder entfernt, damit kein
     * halber Zustand zurückbleibt.
     */
    public function store(array $params = []): void
    {
        $websiteId = (int) ($params['id'] ?? 0);
        $lock = CmsInstaller::lockWebsite($websiteId);
        $website = (new WebsiteRepository())->find($websiteId);

        if ($website === null) {
            $this->notFound();

            return;
        }

        $back = PhpMyAdmin::websiteUrl($websiteId);
        if (HostedSite::validKey($website['hosting_key'] ?? null)) {
            Response::redirect($back);
        }

        $quote = PlanManager::withQuota($website, 'db_count');
        if ($quote !== '') {
            Flash::set('error', $quote);
            Response::redirect($back);
        }
        $name = strtolower(Input::text('name'));
        $userName = strtolower(Input::text('username')) ?: $name;

        if (!MysqlManager::isValidName($name) || !MysqlManager::isValidName($userName)) {
            Flash::set('error', t('flash.db_name_invalid'));
            Response::redirect($back);
        }

        $repository = new DatabaseRepository();
        $mysql = new MysqlManager();

        try {
            $fullDatabase = $mysql->fullName($name);
            $fullUser = $mysql->fullName($userName);
            $host = MysqlManager::userHost();

            if ($repository->findByName($fullDatabase) !== null || $mysql->databaseExists($fullDatabase)) {
                Flash::set('error', t('flash.db_exists', ['name' => $fullDatabase]));
                Response::redirect($back);
            }

            if ($repository->userExists($fullUser, $host) || $mysql->userExists($fullUser, $host)) {
                Flash::set('error', t('flash.db_user_exists', ['name' => $fullUser]));
                Response::redirect($back);
            }

            $password = $mysql->generatePassword();

            $mysql->createDatabase($fullDatabase);
            try {
                $mysql->createUser($fullUser, $host, $password, $fullDatabase);
                $databaseId = $repository->create($websiteId, $fullDatabase);
                $repository->createUser($databaseId, $fullUser, $host, Crypto::encrypt($password));
            } catch (Throwable $inner) {
                // Aufräumen, sonst bleibt eine verwaiste Datenbank stehen
                $mysql->dropUser($fullUser, $host);
                $mysql->dropDatabase($fullDatabase);

                throw $inner;
            }

            AuditLog::record('database_created', $fullDatabase);
            Flash::set('success', t('flash.db_created', ['name' => $fullDatabase]));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Flash::set('error', t('flash.db_failed', ['message' => $exception->getMessage()]));
        }

        Response::redirect($back);
    }

    public function storeSqlite(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $lock = CmsInstaller::lockWebsite($id);
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            $this->notFound();
            return;
        }

        $back = PhpMyAdmin::websiteUrl($id);
        if (HostedSite::validKey($website['hosting_key'] ?? null)) {
            Response::redirect($back);
        }
        if ((new WebsiteMirrorRepository())->byWebsite($id) !== null
            || (new WebsiteServerRepository())->forWebsite($id) !== []) {
            Flash::set('error', t('sqlite.local_only'));
            Response::redirect($back);
        }
        $quota = PlanManager::withQuota($website, 'db_count');
        if ($quota !== '') {
            Flash::set('error', $quota);
            Response::redirect($back);
        }

        $name = strtolower(Input::text('name'));
        try {
            WebsiteSqlite::create($website, $name);
            Flash::set('success', t('sqlite.created', ['name' => $name]));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }

        Response::redirect($back);
    }

    public function destroy(array $params = []): void
    {
        $repository = new DatabaseRepository();
        $database = $repository->find((int) ($params['id'] ?? 0));

        if ($database === null) {
            $this->notFound();

            return;
        }

        $websiteId = (int) $database['website_id'];
        $website = (new WebsiteRepository())->find($websiteId);
        $hosted = HostedSite::validKey($website['hosting_key'] ?? null);
        $back = PhpMyAdmin::websiteUrl($websiteId);
        if ($hosted) {
            $hostingLock = ClusterHosting::lock();
            $cmsLock = CmsInstaller::lockWebsite($websiteId);
            if (CmsInstaller::busy($websiteId)) {
                Flash::set('error', t('cms.working'));
                Response::redirect($back);
            }
            $database = $repository->find((int) $database['id']);
            if ($database === null) {
                Response::redirect($back);
            }
        }

        // Eine Datenbank zu löschen nimmt Daten mit, die niemand
        // zurückholen kann. Ein Dialog, den man wegklickt, ist dafür zu
        // wenig Widerstand: der Name muss getippt werden.
        if (Input::text('confirm') !== (string) $database['name']) {
            Flash::set('error', t('flash.db_confirm_mismatch', ['name' => (string) $database['name']]));
            Response::redirect($back);
        }

        try {
            $mysql = new MysqlManager();

            // Erst die Benutzer, dann die Datenbank
            foreach ($repository->users((int) $database['id']) as $user) {
                $mysql->dropUser((string) $user['username'], (string) $user['host']);
            }
            $mysql->dropDatabase((string) $database['name']);
            $repository->delete((int) $database['id']);
            if ($hosted) {
                (new HostedDatabaseRepository())->forgetMysqlResource($websiteId, (string) $database['name']);
            }

            AuditLog::record('database_deleted', (string) $database['name']);
            Flash::set('success', t('flash.db_deleted', ['name' => (string) $database['name']]));
        } catch (Throwable $exception) {
            Flash::set('error', t('flash.db_failed', ['message' => $exception->getMessage()]));
        }

        Response::redirect($back);
    }

    /** Weiterer Benutzer für eine bestehende Datenbank. */
    public function storeUser(array $params = []): void
    {
        $repository = new DatabaseRepository();
        $database = $repository->find((int) ($params['id'] ?? 0));

        if ($database === null) {
            $this->notFound();

            return;
        }

        $back = '/websites/' . (int) $database['website_id'];
        $name = strtolower(Input::text('username'));

        if (!MysqlManager::isValidName($name)) {
            Flash::set('error', t('flash.db_name_invalid'));
            Response::redirect($back);
        }

        try {
            $mysql = new MysqlManager();
            $fullUser = $mysql->fullName($name);
            $host = MysqlManager::userHost();

            if ($repository->userExists($fullUser, $host) || $mysql->userExists($fullUser, $host)) {
                Flash::set('error', t('flash.db_user_exists', ['name' => $fullUser]));
                Response::redirect($back);
            }

            $password = $mysql->generatePassword();
            $mysql->createUser($fullUser, $host, $password, (string) $database['name']);

            try {
                $repository->createUser((int) $database['id'], $fullUser, $host, Crypto::encrypt($password));
            } catch (Throwable $inner) {
                $mysql->dropUser($fullUser, $host);

                throw $inner;
            }

            Flash::set('success', t('flash.db_user_created', ['name' => $fullUser]));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        } catch (Throwable $exception) {
            Flash::set('error', t('flash.db_failed', ['message' => $exception->getMessage()]));
        }

        Response::redirect($back);
    }

    public function destroyUser(array $params = []): void
    {
        $repository = new DatabaseRepository();
        $user = $repository->findUser((int) ($params['userId'] ?? 0));

        if ($user === null) {
            $this->notFound();

            return;
        }

        $back = '/websites/' . (int) $user['website_id'];

        try {
            (new MysqlManager())->dropUser((string) $user['username'], (string) $user['host']);
            $repository->deleteUser((int) $user['id']);
            Flash::set('success', t('flash.db_user_deleted', ['name' => (string) $user['username']]));
        } catch (Throwable $exception) {
            Flash::set('error', t('flash.db_failed', ['message' => $exception->getMessage()]));
        }

        Response::redirect($back);
    }

    /** Setzt ein neues Passwort und zeigt es einmalig an. */
    public function resetPassword(array $params = []): void
    {
        $repository = new DatabaseRepository();
        $user = $repository->findUser((int) ($params['userId'] ?? 0));

        if ($user === null) {
            $this->notFound();

            return;
        }

        try {
            $mysql = new MysqlManager();
            $password = $mysql->generatePassword();
            $mysql->setPassword((string) $user['username'], (string) $user['host'], $password);
            $repository->updateUserSecret((int) $user['id'], Crypto::encrypt($password));

            $this->showConnection($user, $password, true);
        } catch (Throwable $exception) {
            Flash::set('error', t('flash.db_failed', ['message' => $exception->getMessage()]));
            Response::redirect('/websites/' . (int) $user['website_id']);
        }
    }

    /** Zeigt die Verbindungsdaten einschließlich Passwort. Bewusst per POST. */
    public function reveal(array $params = []): void
    {
        $repository = new DatabaseRepository();
        $user = $repository->findUser((int) ($params['userId'] ?? 0));

        if ($user === null) {
            $this->notFound();

            return;
        }

        $encrypted = $repository->findUserSecret((int) $user['id']) ?? '';
        $this->showConnection($user, Crypto::decrypt($encrypted), false);
    }

    /**
     * Verbindungsdaten als JSON, für die Anzeige in der Zeile.
     *
     * Dieselben Angaben wie auf der Seite, nur ohne sie zu verlassen.
     * Abgerufen wird erst auf Klick — in der ausgelieferten Seite steht
     * deshalb kein einziges Passwort.
     */
    public function connection(array $params = []): void
    {
        header('Cache-Control: no-store, max-age=0');
        header('Content-Type: application/json; charset=utf-8');

        $repository = new DatabaseRepository();
        $user = $repository->findUser((int) ($params['userId'] ?? 0));

        if ($user === null) {
            http_response_code(404);
            echo json_encode(['error' => 'not_found']);

            return;
        }

        $password = Crypto::decrypt($repository->findUserSecret((int) $user['id']) ?? '');
        $mysql = new MysqlManager();

        echo json_encode([
            'fields' => [
                ['label' => t('db.server'), 'value' => $mysql->host()],
                ['label' => t('db.port'), 'value' => (string) $mysql->port()],
                ['label' => t('db.name'), 'value' => (string) $user['database_name']],
                ['label' => t('db.user'), 'value' => (string) $user['username']],
                ['label' => t('db.password'), 'value' => $password],
            ],
            'grants' => $mysql->grantsFor((string) $user['username'], (string) $user['host'], $password),
            'grants_label' => t('db.grants') . ':',
            'copy_label' => t('common.copy'),
            'copied_label' => t('common.copied'),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $user */
    private function showConnection(array $user, string $password, bool $isNew): void
    {
        $mysql = new MysqlManager();

        header('Cache-Control: no-store, max-age=0');
        View::render('databases/reveal', [
            'title' => t('db.connection_info'),
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => t('db.connection_info')],
            ],
            'user' => $user,
            'password' => $password,
            'isNew' => $isNew,
            'host' => $mysql->host(),
            'port' => $mysql->port(),
            'grants' => $mysql->grantsFor((string) $user['username'], (string) $user['host'], $password),
        ]);
    }

    private function notFound(): void
    {
        http_response_code(404);
        View::render('error', [
            'title' => t('error.title', ['code' => 404]),
            'code' => 404,
            'message' => t('flash.db_not_found'),
        ]);
    }
}
