<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\BackupRemote;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\Input;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Sicherungen einer Webseite.
 *
 * Nur für Administratoren: in einer Sicherung stecken die Dateien und die
 * Datenbankabzüge der Webseite, und beim Wiederherstellen wird beides
 * überschrieben. Das ist nichts für einen Benutzer, dem nur eine Webseite
 * zugeordnet ist.
 */
final class BackupController
{
    /** Eine Sicherung anstoßen. */
    public function create(array $params = []): void
    {
        [$website, $manager, $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $scope = BackupManager::cleanScope([
            Input::bool('files') ? 'files' : '',
            Input::bool('databases') ? 'databases' : '',
            Input::bool('mail') ? 'mail' : '',
        ]);

        if ($scope === []) {
            Flash::set('error', t('flash.backup_scope_empty'));
            Response::redirect($this->back($websiteId));
        }

        $this->ensureIdle($manager, $repository, $websiteId);

        $jobId = $repository->startJob(
            $websiteId,
            BackupManager::ACTION_CREATE,
            $scope,
            'manual',
            CronManager::stamp()
        );

        $manager->start($jobId);

        AuditLog::record('backup_created', (string) $website['domain']);
        Flash::set('success', t('flash.backup_started'));
        Response::redirect($this->back($websiteId));
    }

    /** Eine Sicherung zurückspielen. */
    public function restore(array $params = []): void
    {
        [$website, $manager, $repository, $backup] = $this->openBackup($params);
        if ($website === null || $backup === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $scope = BackupManager::cleanScope([
            Input::bool('files') ? 'files' : '',
            Input::bool('databases') ? 'databases' : '',
            Input::bool('mail') ? 'mail' : '',
        ]);

        if ($scope === []) {
            Flash::set('error', t('flash.backup_scope_empty'));
            Response::redirect($this->back($websiteId));
        }

        if (!$manager->exists($websiteId, (string) $backup['filename'])) {
            Flash::set('error', t('flash.backup_missing'));
            Response::redirect($this->back($websiteId));
        }

        $this->ensureIdle($manager, $repository, $websiteId);

        $jobId = $repository->startJob(
            $websiteId,
            BackupManager::ACTION_RESTORE,
            $scope,
            'manual',
            CronManager::stamp(),
            (int) $backup['id'],
            Input::bool('clean')
        );

        $manager->start($jobId);

        Flash::set('success', t('flash.backup_restore_started'));
        Response::redirect($this->back($websiteId));
    }

    /**
     * Eine Sicherung durchblättern: Ordner und Dateien zum Auswählen, dazu die
     * gesicherten Datenbanken. `?dir=` ist ein Ordner im Archiv.
     */
    public function browse(array $params = []): void
    {
        [$website, $manager, $repository, $backup] = $this->openBackup($params);
        if ($website === null || $backup === null) {
            return;
        }
        $websiteId = (int) $website['id'];
        $ordner = trim(Input::query('dir'), '/');
        if ($ordner !== '' && !BackupManager::validRestorePath($ordner)) {
            $ordner = '';
        }

        try {
            $index = $manager->archiveIndex($websiteId, (string) $backup['filename']);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($this->back($websiteId));
        }

        View::render('backups/browse', [
            'title' => t('backup.browse_title'),
            'breadcrumb' => [
                ['label' => t('nav.websites'), 'url' => '/websites'],
                ['label' => (string) $website['name'], 'url' => '/websites/' . $websiteId],
                ['label' => t('backup.browse_title')],
            ],
            'website' => $website,
            'backup' => $backup,
            'dir' => $ordner,
            'listing' => BackupManager::browseIndex($index['entries'], $ordner),
            'databases' => $index['databases'],
            'busy' => $manager->isRunning($websiteId) || $repository->hasRunningJob($websiteId),
        ]);
    }

    /** Die Auswahl aus browse() zurückholen: Dateien/Ordner und/oder einzelne Datenbanken. */
    public function restoreSelected(array $params = []): void
    {
        [$website, $manager, $repository, $backup] = $this->openBackup($params);
        if ($website === null || $backup === null) {
            return;
        }
        $websiteId = (int) $website['id'];
        $zurueck = '/websites/' . $websiteId . '/backups/' . (int) $backup['id'] . '/browse';

        $pfade = array_values(array_unique(array_filter(array_map('strval', (array) ($_POST['paths'] ?? [])),
            static fn (string $p): bool => $p !== '')));
        $dbs = array_values(array_unique(array_map('strval', (array) ($_POST['dbs'] ?? []))));
        if ($pfade === [] && $dbs === []) {
            Flash::set('error', t('backup.select_nothing'));
            Response::redirect($zurueck);
        }
        if (count($pfade) > BackupManager::MAX_PATHS) {
            Flash::set('error', t('backup.select_too_many', ['max' => (string) BackupManager::MAX_PATHS]));
            Response::redirect($zurueck);
        }

        try {
            $index = $manager->archiveIndex($websiteId, (string) $backup['filename']);
        } catch (RuntimeException $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect($this->back($websiteId));
        }
        foreach ($pfade as $pfad) {
            if (!BackupManager::validRestorePath($pfad) || !BackupManager::indexHas($index['entries'], $pfad)) {
                Flash::set('error', t('backup.select_invalid'));
                Response::redirect($zurueck);
            }
        }
        $dbs = array_values(array_intersect($dbs, $index['databases']));

        $this->ensureIdle($manager, $repository, $websiteId);
        $scope = array_values(array_filter([$pfade !== [] ? 'files' : '', $dbs !== [] ? 'databases' : '']));
        $jobId = $repository->startJob($websiteId, BackupManager::ACTION_RESTORE, $scope, 'manual', CronManager::stamp(),
            (int) $backup['id'], false, $pfade, $dbs === [] ? null : $dbs);
        $manager->start($jobId);
        AuditLog::record('backup_restore_selected', (string) $website['domain'],
            count($pfade) . ' Pfad(e), ' . count($dbs) . ' Datenbank(en)');

        Flash::set('success', t('flash.backup_restore_started'));
        Response::redirect($this->back($websiteId));
    }

    /** Eine Sicherung herunterladen. */
    public function download(array $params = []): void
    {
        [$website, $manager, , $backup] = $this->openBackup($params);
        if ($website === null || $backup === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $filename = (string) $backup['filename'];

        try {
            $pfad = $manager->path($websiteId, $filename);
        } catch (RuntimeException) {
            Flash::set('error', t('flash.backup_missing'));
            Response::redirect($this->back($websiteId));
        }

        if (!is_file($pfad)) {
            Flash::set('error', t('flash.backup_missing'));
            Response::redirect($this->back($websiteId));
        }

        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($pfad));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($pfad);
        exit;
    }

    /** Eine Sicherung löschen. */
    public function destroy(array $params = []): void
    {
        [$website, $manager, $repository, $backup] = $this->openBackup($params);
        if ($website === null || $backup === null) {
            return;
        }

        $websiteId = (int) $website['id'];

        $this->ensureIdle($manager, $repository, $websiteId);

        $manager->delete($websiteId, (string) $backup['filename']);
        $manager->deleteCopy((string) ($website['backup_copy_dir'] ?? ''), (string) $backup['filename']);
        BackupRemote::delete((string) ($website['backup_remote_url'] ?? ''), (string) ($website['backup_remote_user'] ?? ''), (string) ($website['backup_remote_secret'] ?? ''), (string) $backup['filename']);
        $repository->delete((int) $backup['id']);

        AuditLog::record('backup_deleted', (string) $website['domain'], (string) $backup['filename']);
        Flash::set('success', t('flash.backup_deleted'));
        Response::redirect($this->back($websiteId));
    }

    /** Zeitplan und Aufbewahrung speichern. */
    public function schedule(array $params = []): void
    {
        [$website, , $repository] = $this->open($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $plan = Input::text('schedule');

        if (!BackupManager::isValidSchedule($plan)) {
            Flash::set('error', t('flash.backup_schedule_invalid'));
            Response::redirect($this->back($websiteId));
        }

        $keep = BackupManager::clampKeep(Input::int('keep'));
        (new WebsiteRepository())->updateBackupSettings($websiteId, $plan, $keep);

        // Was über die neue Aufbewahrung hinausgeht, fällt gleich weg.
        $manager = new BackupManager();
        foreach ($repository->beyondKeep($websiteId, $keep) as $alt) {
            $manager->delete($websiteId, (string) $alt['filename']);
            $manager->deleteCopy((string) ($website['backup_copy_dir'] ?? ''), (string) $alt['filename']);
            BackupRemote::delete((string) ($website['backup_remote_url'] ?? ''), (string) ($website['backup_remote_user'] ?? ''), (string) ($website['backup_remote_secret'] ?? ''), (string) $alt['filename']);
            $repository->delete((int) $alt['id']);
        }

        Flash::set('success', t('flash.backup_schedule_saved'));
        Response::redirect($this->back($websiteId));
    }

    /** Adresse und Zugang der entfernten FTPS-Kopie. Leeres Passwort behält das gespeicherte, solange der Benutzer gleich bleibt. */
    public function remote(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $url = trim(Input::raw('url'));
        $user = trim(Input::raw('user'));
        $passwort = Input::raw('password');

        $problem = BackupRemote::problem($url, $user);
        if ($problem !== null) {
            Flash::set('error', t($problem));
            Response::redirect($this->back($websiteId));
        }

        $gespeichert = (string) ($website['backup_remote_secret'] ?? '');
        if ($url === '') {
            $secret = '';
        } elseif ($passwort !== '') {
            $secret = Crypto::encrypt($passwort);
        } elseif ($user === (string) ($website['backup_remote_user'] ?? '') && $gespeichert !== '') {
            $secret = $gespeichert;
        } else {
            Flash::set('error', t('backup.remote_password_required'));
            Response::redirect($this->back($websiteId));
        }

        (new WebsiteRepository())->updateBackupRemote($websiteId, $url, $user, $secret);
        Flash::set('success', t('backup.remote_saved'));
        Response::redirect($this->back($websiteId));
    }

    /** Zielordner der zweiten Kopie speichern. Leer schaltet sie ab. Nur Administratoren. */
    public function copy(array $params = []): void
    {
        [$website, $manager] = $this->open($params);
        if ($website === null) {
            return;
        }

        $websiteId = (int) $website['id'];
        $dir = trim(Input::raw('dir'));
        $problem = $manager->copyDirProblem($dir);

        if ($problem !== null) {
            Flash::set('error', t($problem));
            Response::redirect($this->back($websiteId));
        }

        (new WebsiteRepository())->updateBackupCopyDir($websiteId, $dir);
        Flash::set('success', t('backup.copy_saved'));
        Response::redirect($this->back($websiteId));
    }

    // --- Innereien ---------------------------------------------------------

    private function back(int $websiteId): string
    {
        return '/websites/' . $websiteId . '#sv-backups';
    }

    /**
     * Webseite, Verwalter und Ablage holen. Bricht ab, wenn Sicherungen
     * abgeschaltet sind oder es die Webseite nicht gibt.
     *
     * @return array{0: ?array<string, mixed>, 1: BackupManager, 2: BackupRepository}
     */
    private function open(array $params): array
    {
        $leer = [null, new BackupManager(), new BackupRepository()];

        if (!BackupManager::isEnabled()) {
            Flash::set('error', t('flash.backup_off'));
            Response::redirect('/websites');
        }

        $website = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        // Besitz und Freischaltung — die Prüfung, die früher die Route
        // getragen hat (`admin: true`). Sie steht jetzt hier, weil nur an
        // dieser Stelle beides bekannt ist: wer fragt und worüber.
        if (!FeatureAccess::canOperate($website, 'backups')) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        return [$website, $leer[1], $leer[2]];
    }

    /**
     * Dazu noch die Sicherung aus der Adresse. Sie muss zu dieser Webseite
     * gehören — eine fremde ID in der Adresse führt ins Leere.
     *
     * @return array{0: ?array<string, mixed>, 1: BackupManager, 2: BackupRepository, 3: ?array<string, mixed>}
     */
    private function openBackup(array $params): array
    {
        [$website, $manager, $repository] = $this->open($params);

        if ($website === null) {
            return [null, $manager, $repository, null];
        }

        $backup = $repository->find((int) ($params['backup'] ?? 0));

        if ($backup === null || (int) $backup['website_id'] !== (int) $website['id']) {
            Flash::set('error', t('flash.backup_missing'));
            Response::redirect($this->back((int) $website['id']));
        }

        return [$website, $manager, $repository, $backup];
    }

    /** Zwei Vorgänge gleichzeitig gibt es nicht. */
    private function ensureIdle(BackupManager $manager, BackupRepository $repository, int $websiteId): void
    {
        if ($manager->isRunning($websiteId) || $repository->hasRunningJob($websiteId)) {
            Flash::set('error', t('flash.backup_busy'));
            Response::redirect($this->back($websiteId));
        }

        $problem = $manager->problem();

        if ($problem !== '') {
            Flash::set('error', $problem);
            Response::redirect($this->back($websiteId));
        }
    }
}
