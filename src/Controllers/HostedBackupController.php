<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedBackups;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Der Reiter Sicherungen für Webseiten auf einem Hosting-Knoten.
 *
 * Dieselbe Vorlage wie lokal (backups/panel.php) ohne E-Mail, zweite Kopie und
 * entfernte Kopie. Jeder Knopf wird zu einem Auftrag an den Knoten; das
 * Hauptpanel hält keinen eigenen Stand.
 */
final class HostedBackupController
{
    public static function available(array $site): bool
    {
        return $site['hosting_server_id'] !== null && $site['status'] === 'active'
            && HostedSite::validKey($site['hosting_key'] ?? null)
            && isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])
            && FeatureAccess::onWebsite($site, 'backups');
    }

    /** @return array{backups: ?array<string, mixed>, backupsError: ?string, backupsReadonly: bool} */
    public static function panel(array $site): array
    {
        try {
            $data = ClusterHosting::request($site, 'backup-status', [], 3, 12);

            return ['backups' => HostedBackups::normalize($data, bytes_text(...)), 'backupsError' => null,
                'backupsReadonly' => !FeatureAccess::canOperate($site, 'backups')];
        } catch (RuntimeException $error) {
            return ['backups' => null, 'backupsError' => $error->getMessage(), 'backupsReadonly' => true];
        }
    }

    public function create(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            ClusterHosting::request($site, 'backup-create', ['scope' => self::scope()]);
            AuditLog::record('backup_created', (string) $site['domain']);
            Flash::set('success', t('flash.backup_started'));
        });
    }

    public function restore(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'backup-restore', ['backup' => (int) ($params['backup'] ?? 0),
                'scope' => self::scope(), 'clean' => Input::bool('clean')]);
            Flash::set('success', t('flash.backup_restore_started'));
        });
    }

    public function destroy(array $params = []): void
    {
        $this->run($params, function (array $site) use ($params): void {
            ClusterHosting::request($site, 'backup-delete', ['backup' => (int) ($params['backup'] ?? 0)]);
            AuditLog::record('backup_deleted', (string) $site['domain']);
            Flash::set('success', t('flash.backup_deleted'));
        });
    }

    public function schedule(array $params = []): void
    {
        $this->run($params, function (array $site): void {
            ClusterHosting::request($site, 'backup-schedule', ['schedule' => Input::text('schedule'),
                'keep' => Input::int('keep')]);
            Flash::set('success', t('flash.backup_schedule_saved'));
        });
    }

    /**
     * Herunterladen in Stücken. Ohne die globale Sperre des Hauptpanels: ein
     * großes Archiv braucht viele Abrufe, und solange dürfen andere Aufträge
     * nicht warten. Der Knoten sperrt jeden einzelnen Abruf selbst.
     */
    public function download(array $params = []): void
    {
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        $backup = (int) ($params['backup'] ?? 0);
        try {
            $first = ClusterHosting::request($site, 'backup-chunk', ['backup' => $backup, 'offset' => 0], 4, 60);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect(self::back($site));
        }
        $name = $first['filename'] ?? '';
        $size = $first['size'] ?? null;
        if (!is_string($name) || !\Sernuvio\Core\BackupManager::isValidFilename($name) || !is_int($size)) {
            Flash::set('error', t('flash.backup_missing'));
            Response::redirect(self::back($site));
        }
        session_write_close();
        @set_time_limit(0);
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) $size);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');

        $chunk = $first;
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
                $chunk = ClusterHosting::request($site, 'backup-chunk', ['backup' => $backup, 'offset' => $sent], 4, 60);
            } catch (RuntimeException $error) {
                // Kopfzeilen sind raus; ein abgebrochener Download ist am Ende an der Länge erkennbar
                error_log('Sernuvio hosted backup download ' . $site['id'] . ': ' . $error->getMessage());
                break;
            }
        }
        exit;
    }

    /** @param callable(array<string, mixed>): void $action */
    private function run(array $params, callable $action): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->site($params);
        if ($site === null) {
            return;
        }
        try {
            $action($site);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        unset($lock);
        Response::redirect(self::back($site));
    }

    private function site(array $params): ?array
    {
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !self::available($site) || !FeatureAccess::canOperate($site, 'backups')) {
            http_response_code(404);
            View::render('error', ['title' => t('error.title', ['code' => 404]), 'code' => 404,
                'message' => t('flash.website_not_found')]);
            return null;
        }

        return $site;
    }

    /** @return list<string> */
    private static function scope(): array
    {
        return array_values(array_filter([Input::bool('files') ? 'files' : '', Input::bool('databases') ? 'databases' : '']));
    }

    private static function back(array $site): string
    {
        return '/websites/' . (int) $site['id'] . '?tab=backups';
    }
}
