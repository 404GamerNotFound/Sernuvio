<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\Auth;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Postgres;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\PostgresRepository;
use Sernuvio\Repositories\WebsiteRepository;

/** PostgreSQL einer Webseite, für Administratoren und ihren Besitzer. Nur auf diesem Server. */
final class PostgresController
{
    private const IMPORT_LIMIT = 67108864;

    public static function available(array $website): bool
    {
        return Postgres::enabled() && $website['hosting_server_id'] === null && (Auth::isAdmin() || (int) ($website['owner_id'] ?? 0) === (int) (Auth::user()['id'] ?? -1));
    }

    /** Daten für die Karte unter „Datenbanken“; null blendet sie aus. @return array{rows: list<array<string, mixed>>, website: int}|null */
    public static function panel(array $website): ?array
    {
        if (!self::available($website)) {
            return null;
        }
        $groessen = Postgres::sizes();

        return ['website' => (int) $website['id'], 'rows' => array_map(static fn (array $z): array => $z + ['size' => $groessen[$z['name']] ?? null],
            (new PostgresRepository())->forWebsite((int) $website['id']))];
    }

    public function store(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $website = $this->website($id);
        $this->attempt($id, static function () use ($website, $id): string {
            $sperre = CmsInstaller::lockWebsite($id);
            $grund = PlanManager::withQuota($website, 'db_count');
            if ($grund !== '') {
                throw new RuntimeException($grund);
            }

            return t('flash.db_created', ['name' => Postgres::create($id, Input::text('name'))]);
        });
    }

    public function connection(array $params = []): void
    {
        $db = $this->database($params);
        $this->reveal($db, false);
    }

    public function password(array $params = []): void
    {
        $db = $this->database($params);
        try {
            Postgres::newPassword($db);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($this->back((int) $db['website_id']));
        }
        $this->reveal($db, true);
    }

    public function export(array $params = []): void
    {
        $db = $this->database($params);
        $datei = tempnam(sys_get_temp_dir(), 'svpg');
        register_shutdown_function(static fn () => @unlink($datei));
        try {
            Postgres::dump($db, $datei);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($this->back((int) $db['website_id']));
        }
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $db['name'] . '-' . gmdate('Ymd-His') . '.sql"');
        header('Content-Length: ' . (string) filesize($datei));
        header('Cache-Control: no-store');
        readfile($datei);
    }

    public function import(array $params = []): void
    {
        $db = $this->database($params);
        $datei = $_FILES['dump'] ?? [];
        $this->attempt((int) $db['website_id'], static function () use ($db, $datei): string {
            if (($datei['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($datei['tmp_name'] ?? null) || !is_uploaded_file($datei['tmp_name'])) {
                throw new RuntimeException(t('db.import_upload_failed'));
            }
            if ((int) $datei['size'] > self::IMPORT_LIMIT) {
                throw new RuntimeException(t('db.import_too_large', ['mb' => 64]));
            }
            try {
                Postgres::import($db, $datei['tmp_name']);
            } catch (RuntimeException $e) {
                throw new RuntimeException(t('db.import_failed', ['error' => $e->getMessage()]));
            }

            return t('db.import_done');
        });
    }

    public function destroy(array $params = []): void
    {
        $db = $this->database($params);
        $this->attempt((int) $db['website_id'], static function () use ($db): string {
            if (Input::text('confirm') !== $db['name']) {
                throw new RuntimeException(t('flash.db_confirm_mismatch'));
            }
            Postgres::drop($db);

            return t('flash.db_deleted', ['name' => (string) $db['name']]);
        });
    }

    private function reveal(array $db, bool $neu): void
    {
        header('Cache-Control: no-store');
        $server = Postgres::server();
        View::render('databases/reveal', [
            'title' => t('db.connection_info'),
            'breadcrumb' => [['label' => t('nav.websites'), 'url' => '/websites'], ['label' => (string) $db['name'], 'url' => $this->back((int) $db['website_id'])]],
            'user' => ['database_name' => $db['name'], 'username' => $db['name'], 'website_id' => $db['website_id']],
            'password' => Postgres::secret($db), 'isNew' => $neu, 'host' => $server['host'], 'port' => $server['port'], 'grants' => [],
            'back' => $this->back((int) $db['website_id']),
            'dsn' => sprintf('pgsql:host=%s;port=%d;dbname=%s', $server['host'], $server['port'], $db['name']),
        ]);
    }

    /** @return array<string, mixed> Fremdes und nicht Vorhandenes sieht gleich aus */
    private function website(int $id): array
    {
        $website = (new WebsiteRepository())->find($id);
        if ($website === null || !self::available($website)) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return $website;
    }

    /** @return array<string, mixed> */
    private function database(array $params): array
    {
        $db = (new PostgresRepository())->find((int) ($params['id'] ?? 0));
        $this->website((int) ($db['website_id'] ?? 0));

        return $db;
    }

    private function back(int $id): string
    {
        return \Sernuvio\Core\PhpMyAdmin::websiteUrl($id);
    }

    /** @param callable(): string $vorgang */
    private function attempt(int $websiteId, callable $vorgang): never
    {
        try {
            Flash::set('success', $vorgang());
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
        }
        Response::redirect($this->back($websiteId));
    }
}
