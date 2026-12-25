<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\WebsiteRepository;

/**
 * Sicherungen für Webseiten auf einem Hosting-Knoten.
 *
 * Wie HostedCertificates: auf dem **Knoten** dieselben Schritte wie im
 * BackupController, nur ohne Oberfläche. Archive, Vorgänge und Zeitplan
 * bleiben dort, wo die Dateien und Datenbanken liegen; der Planer des Knotens
 * stößt die fälligen Sicherungen selbst an (`bin/backup.php --due`), auch wenn
 * der Hauptserver gerade nicht erreichbar ist.
 *
 * Auf dem **Hauptserver** bringt normalize() die Antwort in die Form von
 * backups/panel.php. Herunterladen geht in Stücken (`backup-chunk`): eine
 * Nachricht auf der Hosting-Leitung ist auf ClusterHosting::MAX_MESSAGE begrenzt,
 * und Base64 macht jedes Stück um ein Drittel größer.
 *
 * E-Mail gehört nicht dazu: die Postfächer liegen auf dem Hauptserver.
 * Die zweite Kopie und die entfernte Kopie (FTPS/SFTP/S3) sind Sache des
 * Administrators auf dem Knoten und reisen nicht über diese Leitung.
 */
final class HostedBackups
{
    /** Rohdaten je Stück. Base64 macht daraus 8 MiB, Platz für JSON bleibt. */
    public const CHUNK = 6 * 1024 * 1024;

    public const OPERATIONS = ['backup-status', 'backup-create', 'backup-restore', 'backup-delete',
        'backup-schedule', 'backup-chunk'];

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!BackupManager::isEnabled()) {
            throw new RuntimeException(t('flash.backup_off'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $id = (int) $site['id'];
        $manager = new BackupManager();
        $repository = new BackupRepository();

        switch ($operation) {
            case 'backup-status':
                break;
            case 'backup-chunk':
                return self::chunk($manager, self::backup($repository, $id, $input), $input['offset'] ?? null);
            case 'backup-create':
                $scope = self::scope($input);
                self::ensureIdle($manager, $repository, $id);
                $manager->start($repository->startJob($id, BackupManager::ACTION_CREATE, $scope, 'manual',
                    CronManager::stamp()));
                break;
            case 'backup-restore':
                $backup = self::backup($repository, $id, $input);
                $scope = self::scope($input);
                if (!$manager->exists($id, (string) $backup['filename'])) {
                    throw new RuntimeException(t('flash.backup_missing'));
                }
                self::ensureIdle($manager, $repository, $id);
                $manager->start($repository->startJob($id, BackupManager::ACTION_RESTORE, $scope, 'manual',
                    CronManager::stamp(), (int) $backup['id'], ($input['clean'] ?? false) === true));
                break;
            case 'backup-delete':
                $backup = self::backup($repository, $id, $input);
                self::ensureIdle($manager, $repository, $id);
                self::remove($manager, $site, $backup);
                $repository->delete((int) $backup['id']);
                break;
            case 'backup-schedule':
                $plan = is_string($input['schedule'] ?? null) ? $input['schedule'] : '';
                if (!BackupManager::isValidSchedule($plan) || !is_int($input['keep'] ?? null)) {
                    throw new RuntimeException(t('flash.backup_schedule_invalid'));
                }
                $keep = BackupManager::clampKeep($input['keep']);
                (new WebsiteRepository())->updateBackupSettings($id, $plan, $keep);
                foreach ($repository->beyondKeep($id, $keep) as $alt) {
                    self::remove($manager, $site, $alt);
                    $repository->delete((int) $alt['id']);
                }
                $site = (new WebsiteRepository())->find($id) ?? $site;
                break;
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        return self::snapshot($site, $manager, $repository);
    }

    /** @return array<string, mixed> */
    public static function snapshot(array $site, BackupManager $manager, BackupRepository $repository): array
    {
        $id = (int) $site['id'];
        $list = [];
        foreach ($repository->forWebsite($id) as $row) {
            $list[] = [
                'id' => (int) $row['id'],
                'filename' => (string) $row['filename'],
                'created_at' => (string) $row['created_at'],
                'size_bytes' => (int) $row['size_bytes'],
                'contents' => (string) $row['contents'],
                'databases' => (string) $row['databases'],
                'source' => (string) $row['source'],
                'exists' => $manager->exists($id, (string) $row['filename']),
            ];
        }
        $jobs = [];
        foreach ($repository->jobs($id, 8) as $job) {
            $message = (string) ($job['message'] ?? '');
            $jobs[] = [
                'action' => (string) $job['action'],
                'status' => (string) $job['status'],
                'started_at' => (string) $job['started_at'],
                'duration_ms' => $job['duration_ms'] === null ? null : (int) $job['duration_ms'],
                'message' => strlen($message) > 4000 ? '…' . substr($message, -4000) : $message,
            ];
        }

        return [
            'list' => $list,
            'jobs' => $jobs,
            'busy' => $manager->isRunning($id) || $repository->hasRunningJob($id),
            'problem' => $manager->problem(),
            'schedule' => (string) ($site['backup_schedule'] ?? ''),
            'keep' => BackupManager::clampKeep((int) ($site['backup_keep'] ?? 7)),
            'hour' => BackupManager::hour(),
            'used_bytes' => $manager->usedBytes($id),
            'free_bytes' => $manager->freeBytes(),
            'databases' => array_map(static fn (array $row): string => (string) $row['name'],
                (new DatabaseRepository())->forWebsite($id)),
        ];
    }

    /** @return array<string, mixed> */
    private static function backup(BackupRepository $repository, int $websiteId, array $input): array
    {
        $backup = is_int($input['backup'] ?? null) ? $repository->find($input['backup']) : null;
        if ($backup === null || (int) $backup['website_id'] !== $websiteId) {
            throw new RuntimeException(t('flash.backup_missing'));
        }

        return $backup;
    }

    /** @return list<string> */
    private static function scope(array $input): array
    {
        $scope = BackupManager::cleanScope(array_values(array_diff(
            array_filter(is_array($input['scope'] ?? null) ? $input['scope'] : [], 'is_string'), ['mail'])));
        if ($scope === []) {
            throw new RuntimeException(t('flash.backup_scope_empty'));
        }

        return $scope;
    }

    private static function ensureIdle(BackupManager $manager, BackupRepository $repository, int $websiteId): void
    {
        if ($manager->isRunning($websiteId) || $repository->hasRunningJob($websiteId)) {
            throw new RuntimeException(t('flash.backup_busy'));
        }
        $problem = $manager->problem();
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }
    }

    private static function remove(BackupManager $manager, array $site, array $backup): void
    {
        $name = (string) $backup['filename'];
        $manager->delete((int) $site['id'], $name);
        $manager->deleteCopy((string) ($site['backup_copy_dir'] ?? ''), $name);
        BackupRemote::delete((string) ($site['backup_remote_url'] ?? ''), (string) ($site['backup_remote_user'] ?? ''),
            (string) ($site['backup_remote_secret'] ?? ''), $name);
    }

    /** @return array{data: string, offset: int, size: int, done: bool, filename: string} */
    private static function chunk(BackupManager $manager, array $backup, mixed $offset): array
    {
        $name = (string) $backup['filename'];
        $path = $manager->path((int) $backup['website_id'], $name);
        clearstatcache(true, $path);
        $size = is_file($path) ? filesize($path) : false;
        if ($size === false || !is_int($offset) || $offset < 0 || $offset > $size) {
            throw new RuntimeException(t('flash.backup_missing'));
        }
        $handle = fopen($path, 'rb');
        if ($handle === false || fseek($handle, $offset) !== 0) {
            throw new RuntimeException(t('flash.backup_missing'));
        }
        $data = $offset === $size ? '' : (string) fread($handle, self::CHUNK);
        fclose($handle);
        $next = $offset + strlen($data);

        return ['data' => base64_encode($data), 'offset' => $next, 'size' => $size,
            'done' => $next >= $size, 'filename' => $name];
    }

    // --- Hauptserver ----------------------------------------------------

    /**
     * Die Antwort des Knotens in die Form von backups/panel.php bringen.
     *
     * @return array<string, mixed>
     */
    public static function normalize(array $data, callable $bytes): array
    {
        $strings = static fn (mixed $value): string => is_string($value) ? $value : '';
        $list = [];
        foreach (is_array($data['list'] ?? null) ? $data['list'] : [] as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || !BackupManager::isValidFilename($strings($row['filename'] ?? null))) {
                continue;
            }
            $size = is_int($row['size_bytes'] ?? null) ? max(0, $row['size_bytes']) : 0;
            $list[] = [
                'id' => $row['id'],
                'filename' => $row['filename'],
                'created_at' => $strings($row['created_at'] ?? null),
                'source' => $strings($row['source'] ?? null),
                'exists' => ($row['exists'] ?? false) === true,
                'size_text' => $bytes($size),
                'contents_list' => array_values(array_intersect(
                    explode(',', $strings($row['contents'] ?? null)), BackupManager::SCOPES)),
                'databases_list' => array_values(array_filter(explode(',', $strings($row['databases'] ?? null)))),
            ];
        }
        $jobs = [];
        foreach (is_array($data['jobs'] ?? null) ? $data['jobs'] : [] as $job) {
            if (!is_array($job)) {
                continue;
            }
            $jobs[] = [
                'action' => in_array($job['action'] ?? null, [BackupManager::ACTION_CREATE, BackupManager::ACTION_RESTORE], true)
                    ? $job['action'] : BackupManager::ACTION_CREATE,
                'status' => in_array($job['status'] ?? null, [BackupManager::STATUS_OK, BackupManager::STATUS_FAILED,
                    BackupManager::STATUS_RUNNING], true) ? $job['status'] : BackupManager::STATUS_RUNNING,
                'started_at' => $strings($job['started_at'] ?? null),
                'duration_ms' => is_int($job['duration_ms'] ?? null) ? $job['duration_ms'] : null,
                'message' => $strings($job['message'] ?? null),
            ];
        }
        $schedule = $strings($data['schedule'] ?? null);
        $free = $data['free_bytes'] ?? null;

        return [
            'list' => $list,
            'jobs' => $jobs,
            'busy' => ($data['busy'] ?? false) === true,
            'problem' => $strings($data['problem'] ?? null),
            'schedule' => BackupManager::isValidSchedule($schedule) ? $schedule : '',
            'keep' => BackupManager::clampKeep(is_int($data['keep'] ?? null) ? $data['keep'] : 7),
            'hour' => is_int($data['hour'] ?? null) && $data['hour'] >= 0 && $data['hour'] <= 23 ? $data['hour'] : 3,
            'used_text' => $bytes(is_int($data['used_bytes'] ?? null) ? max(0, $data['used_bytes']) : 0),
            'free_text' => is_int($free) ? $bytes(max(0, $free)) : '',
            'databases' => array_values(array_filter(is_array($data['databases'] ?? null) ? $data['databases'] : [], 'is_string')),
        ];
    }
}
