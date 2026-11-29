<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\App;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\PhpMyAdmin;
use Sernuvio\Core\Response;
use Sernuvio\Core\SqliteBrowser;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteSqlite;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * SQLite-Dateien einer Webseite ansehen, bearbeiten, herunterladen und löschen
 * (Webseiten → Datenbanken → Öffnen). Nur für Administratoren, wie phpMyAdmin.
 */
final class SqliteController
{
    /** GET /websites/{id}/sqlite/{db}?table=…&view=data|structure|edit&row=…&page=…&sort=…&desc=1 */
    public function show(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $this->render($website, $datei, [
            'table' => Input::query('table'),
            'view' => Input::query('view'),
            'row' => Input::query('row'),
            'page' => max(1, (int) Input::query('page')),
            'sort' => Input::query('sort'),
            'desc' => Input::query('desc') === '1',
        ]);
    }

    /** POST /websites/{id}/sqlite/{db}/query — Ergebnis direkt auf der Seite, ohne Umleitung */
    public function query(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $sql = Input::raw('sql');
        $ergebnis = null;
        $fehler = null;
        try {
            $ergebnis = (new SqliteBrowser($datei['path'], $datei['writable'] && Input::bool('write')))->query($sql);
            if ($ergebnis['changes'] > 0) {
                AuditLog::record('sqlite_query', $website['domain'] . '/' . $datei['name'], $ergebnis['changes'] . ' Zeilen');
            }
        } catch (Throwable $e) {
            $fehler = $e->getMessage() === t('sqlbrowser.readonly_error') && !$datei['writable']
                ? t('sqlbrowser.sql_hint_readonly') : $e->getMessage();
        }
        $this->render($website, $datei, [
            'table' => Input::text('table'), 'view' => 'data', 'row' => '', 'page' => 1, 'sort' => '', 'desc' => false,
            'sql' => $sql, 'write' => Input::bool('write'), 'result' => $ergebnis, 'queryError' => $fehler,
        ]);
    }

    /** POST /websites/{id}/sqlite/{db}/row — Zeile speichern oder anlegen (row leer) */
    public function saveRow(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $tabelle = Input::text('table');
        $id = Input::text('row') === '' ? null : Input::int('row');
        $zurueck = $this->url($website, $datei, ['table' => $tabelle]);
        try {
            $browser = new SqliteBrowser($datei['path'], $datei['writable']);
            $info = $browser->table($tabelle) ?? throw new RuntimeException(t('sqlbrowser.table_missing'));
            $werte = [];
            $eingaben = is_array($_POST['values'] ?? null) ? $_POST['values'] : [];
            $nullen = is_array($_POST['null'] ?? null) ? $_POST['null'] : [];
            foreach ($browser->columns($tabelle) as $spalte) {
                $name = $spalte['name'];
                if ($spalte['hidden'] !== 0) {
                    continue;
                }
                if (isset($nullen[$name])) {
                    $werte[$name] = null;
                } elseif (isset($eingaben[$name]) && is_string($eingaben[$name])) {
                    // Leer bei neuer Zeile: Vorgabewert der Spalte statt leerer Zeichenkette
                    if ($id === null && $eingaben[$name] === '') {
                        continue;
                    }
                    $werte[$name] = $eingaben[$name];
                }
            }
            $neu = $browser->saveRow($info, $id, $werte);
            AuditLog::record('sqlite_row_saved', $website['domain'] . '/' . $datei['name'], $tabelle . ' #' . $neu);
            Flash::set('success', t($id === null ? 'sqlbrowser.row_added' : 'sqlbrowser.row_saved'));
        } catch (Throwable $e) {
            Flash::set('error', SqliteBrowser::message($e));
            if ($id !== null) {
                $zurueck = $this->url($website, $datei, ['table' => $tabelle, 'view' => 'edit', 'row' => (string) $id]);
            }
        }
        Response::redirect($zurueck);
    }

    /** POST /websites/{id}/sqlite/{db}/row/delete */
    public function deleteRow(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $tabelle = Input::text('table');
        try {
            $browser = new SqliteBrowser($datei['path'], $datei['writable']);
            $info = $browser->table($tabelle) ?? throw new RuntimeException(t('sqlbrowser.table_missing'));
            $browser->deleteRow($info, Input::int('row'));
            AuditLog::record('sqlite_row_deleted', $website['domain'] . '/' . $datei['name'], $tabelle . ' #' . Input::int('row'));
            Flash::set('success', t('sqlbrowser.row_deleted'));
        } catch (Throwable $e) {
            Flash::set('error', SqliteBrowser::message($e));
        }
        Response::redirect($this->url($website, $datei, ['table' => $tabelle, 'page' => Input::text('page')]));
    }

    /** GET /websites/{id}/sqlite/{db}/download — stimmige Kopie samt WAL-Inhalt */
    public function download(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $ordner = App::root() . '/storage/tmp/sqlite-' . bin2hex(random_bytes(8));
        $kopie = $ordner . '/' . ($datei['managed'] ? $datei['key'] : 'website') . '.sqlite';
        try {
            if (!@mkdir($ordner, 0700, true)) {
                throw new RuntimeException(t('sqlbrowser.download_failed'));
            }
            WebsiteSqlite::snapshot($datei['path'], $kopie);
        } catch (Throwable $e) {
            @unlink($kopie);
            @rmdir($ordner);
            Flash::set('error', t('sqlbrowser.download_failed') . ' ' . $e->getMessage());
            Response::redirect($this->url($website, $datei));
        }
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', $website['domain'] . '-' . basename($kopie, '.sqlite')) . '-' . gmdate('Ymd-His') . '.sqlite';
        header('Content-Type: application/vnd.sqlite3');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($kopie));
        header('Cache-Control: no-store');
        readfile($kopie);
        @unlink($kopie);
        @rmdir($ordner);
    }

    /** POST /websites/{id}/sqlite/{db}/delete — ins Archiv (30 Tage), nur verwaltete Dateien */
    public function destroy(array $params = []): void
    {
        [$website, $datei] = $this->load($params);
        $zurueck = PhpMyAdmin::websiteUrl((int) $website['id']);
        if (!$datei['managed']) {
            Flash::set('error', t('sqlbrowser.delete_registered'));
            Response::redirect($zurueck);
        }
        if (Input::text('confirm') !== $datei['key']) {
            Flash::set('error', t('flash.db_confirm_mismatch'));
            Response::redirect($zurueck);
        }
        $lock = CmsInstaller::lockWebsite((int) $website['id']);
        try {
            WebsiteSqlite::archive($website, $datei['key']);
            clearstatcache();
            if (is_file($datei['path'])) {
                throw new RuntimeException(t('sqlbrowser.delete_failed'));
            }
            AuditLog::record('sqlite_deleted', $website['domain'] . '/' . $datei['key']);
            Flash::set('success', t('sqlbrowser.deleted', ['name' => $datei['key']]));
        } catch (Throwable $e) {
            Flash::set('error', t('sqlbrowser.delete_failed') . ' ' . $e->getMessage());
        }
        unset($lock);
        Response::redirect($zurueck);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} */
    private function load(array $params): array
    {
        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        $datei = $website === null ? null : SqliteBrowser::locate($website, (string) ($params['db'] ?? ''));
        if ($website === null || $datei === null) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404, 'message' => t('flash.db_not_found')]);
            exit;
        }

        return [$website, $datei];
    }

    /** @param array<string, string> $abfrage */
    private function url(array $website, array $datei, array $abfrage = []): string
    {
        $abfrage = array_filter($abfrage, static fn (string $w): bool => $w !== '');

        return '/websites/' . (int) $website['id'] . '/sqlite/' . rawurlencode($datei['key']) . ($abfrage === [] ? '' : '?' . http_build_query($abfrage));
    }

    /** @param array<string, mixed> $zustand */
    private function render(array $website, array $datei, array $zustand): void
    {
        $daten = [
            'website' => $website, 'datei' => $datei, 'state' => $zustand, 'error' => null, 'meta' => null,
            'tables' => [], 'current' => null, 'columns' => [], 'indexes' => [], 'rows' => null, 'rowid' => null, 'editRow' => null,
            'baseUrl' => $this->url($website, $datei),
        ];
        try {
            $browser = new SqliteBrowser($datei['path'], $datei['writable']);
            $daten['meta'] = $browser->meta();
            $daten['tables'] = $browser->tables();
            $tabelle = (string) $zustand['table'];
            if ($tabelle !== '' && ($info = $browser->table($tabelle)) !== null) {
                $daten['current'] = $info;
                $daten['columns'] = $browser->columns($tabelle);
                $daten['rowid'] = $browser->rowidName($info);
                if ($zustand['view'] === 'structure') {
                    $daten['indexes'] = $info['type'] === 'table' ? $browser->indexes($tabelle) : [];
                } elseif ($zustand['view'] === 'edit') {
                    $daten['editRow'] = $zustand['row'] === '' ? [] : $browser->row($info, (int) $zustand['row']);
                } else {
                    $daten['rows'] = $browser->rows($info, (int) $zustand['page'], (string) $zustand['sort'], (bool) $zustand['desc']);
                }
            }
        } catch (Throwable $e) {
            $daten['error'] = $e->getMessage();
        }

        View::render('databases/sqlite', $daten + [
            'title' => $datei['name'] . ' — ' . $website['name'],
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . (int) $website['id']],
                ['label' => t('website.tab_databases'), 'url' => PhpMyAdmin::websiteUrl((int) $website['id'])],
                ['label' => (string) $datei['name']],
            ],
        ]);
    }
}
