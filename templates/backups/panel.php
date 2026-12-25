<?php
/**
 * Sicherungen einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var list<array<string, mixed>> $list   je Sicherung ergänzt: exists, size_text, contents_list, databases_list
 * @var list<array<string, mixed>> $jobs
 * @var bool $busy
 * @var string $problem
 * @var string $schedule
 * @var int $keep
 * @var int $hour
 * @var string $usedText
 * @var string $freeText
 * @var list<string> $databases
 * @var string $base        Ziel der Formulare; für Webseiten auf einem Hosting-Knoten
 *                          /websites/{id}/hosting/backups (HostedBackupController)
 * @var bool $withMail      E-Mail anbieten (nicht auf Hosting-Knoten: die Postfächer liegen am Hauptserver)
 * @var bool $offsite       Zweite Kopie und entfernte Kopie anbieten (nicht auf Hosting-Knoten)
 */
use Sernuvio\Core\BackupManager;

$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/backups';
$withMail ??= true;
$offsite ??= true;
$hatDatenbanken = $databases !== [];
// Mail-Domains dieser Webseite (Domain oder weiterer Hostname). Ohne Mail-Tabelle: keine.
try {
    $mailDomains = !$withMail ? [] : \Sernuvio\Core\MailBackup::domainsFor($website, array_map(
        static fn (array $d): string => (string) $d['domain'],
        (new \Sernuvio\Repositories\MailRepository())->domains()
    ));
} catch (\Throwable) {
    $mailDomains = [];
}
$hatMail = $mailDomains !== [];

$badge = [
    BackupManager::STATUS_OK => ['success', 'backup.status_ok'],
    BackupManager::STATUS_FAILED => ['danger', 'backup.status_failed'],
    BackupManager::STATUS_RUNNING => ['info', 'backup.status_running'],
];
?>
<?php if ($problem !== ''): ?>
    <div class="alert alert-warning" role="alert">
        <div class="d-flex align-items-start gap-2">
            <?= icon('warn', 'mt-1 flex-shrink-0') ?>
            <div class="min-w-0">
                <div class="fw-medium"><?= e(t('backup.tools_missing')) ?></div>
                <div class="small"><?= e($problem) ?></div>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-3"<?= $busy ? ' data-sv-poll="5"' : '' ?>>
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('disk', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('backup.title')) ?></span>
            <span class="badge text-bg-secondary"><?= count($list) ?></span>
        </span>
        <span class="small text-secondary">
            <?= e(t('backup.space', ['used' => $usedText])) ?>
            <?php if ($freeText !== ''): ?>
                · <?= e(t('backup.free', ['free' => $freeText])) ?>
            <?php endif; ?>
        </span>
    </div>

    <div class="card-body border-bottom">
        <?php if ($busy): ?>
            <div class="d-flex align-items-center gap-2 text-secondary">
                <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
                <span><?= e(t('backup.busy')) ?></span>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e($base) ?>" class="d-flex flex-wrap align-items-center gap-3">
                <?= csrf_field() ?>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" value="1" id="sv-backup-files"
                           name="files" checked>
                    <label class="form-check-label" for="sv-backup-files"><?= e(t('backup.scope_files')) ?></label>
                </div>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" value="1" id="sv-backup-databases"
                           name="databases" <?= $hatDatenbanken ? 'checked' : 'disabled' ?>>
                    <label class="form-check-label" for="sv-backup-databases">
                        <?= e($hatDatenbanken
                            ? t('backup.scope_databases_count', ['count' => count($databases)])
                            : t('backup.scope_databases_none')) ?>
                    </label>
                </div>
                <div class="form-check mb-0">
                    <input class="form-check-input" type="checkbox" value="1" id="sv-backup-mail"
                           name="mail" <?= $hatMail ? 'checked' : 'disabled' ?>>
                    <label class="form-check-label" for="sv-backup-mail">
                        <?= e($hatMail
                            ? t('backup.scope_mail_domains', ['domains' => implode(', ', $mailDomains)])
                            : t('backup.scope_mail_none')) ?>
                    </label>
                </div>
                <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2"
                        <?= $problem === '' ? '' : 'disabled' ?>>
                    <?= icon('disk') ?><?= e(t('backup.create')) ?>
                </button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($list === []): ?>
        <div class="card-body">
            <p class="text-secondary mb-0"><?= e(t('backup.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($list as $backup): ?>
                <?php $backupId = (int) $backup['id']; ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="fw-medium sv-mono"><?= e((string) $backup['created_at']) ?></span>
                        <span class="badge text-bg-light border"><?= e((string) $backup['size_text']) ?></span>
                        <?php foreach ($backup['contents_list'] as $teil): ?>
                            <span class="badge text-bg-light border"><?= e(t('backup.scope_' . $teil)) ?></span>
                        <?php endforeach; ?>
                        <?php if ((string) $backup['source'] === 'schedule'): ?>
                            <span class="badge text-bg-light border d-inline-flex align-items-center gap-1">
                                <?= icon('clock') ?><?= e(t('backup.by_schedule')) ?>
                            </span>
                        <?php endif; ?>
                        <?php if (!$backup['exists']): ?>
                            <span class="badge text-bg-danger"><?= e(t('backup.file_gone')) ?></span>
                        <?php endif; ?>

                        <span class="ms-auto d-flex flex-wrap gap-2">
                            <?php if ($backup['exists']): ?>
                                <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                                   href="<?= e($base . '/' . $backupId . '/download') ?>">
                                    <?= icon('download') ?><?= e(t('backup.download')) ?>
                                </a>
                                <button type="button" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                                        data-bs-toggle="collapse"
                                        data-bs-target="#sv-restore-<?= $backupId ?>"
                                        <?= $busy ? 'disabled' : '' ?>>
                                    <?= icon('refresh') ?><?= e(t('backup.restore')) ?>
                                </button>
                            <?php endif; ?>
                            <form method="post" action="<?= e($base . '/' . $backupId . '/delete') ?>"
                                  data-sv-confirm="<?= e(t('backup.delete_confirm')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-2"
                                        <?= $busy ? 'disabled' : '' ?>>
                                    <?= icon('delete') ?><?= e(t('common.delete')) ?>
                                </button>
                            </form>
                        </span>
                    </div>

                    <div class="small text-secondary mt-1 sv-mono text-break"><?= e((string) $backup['filename']) ?></div>

                    <?php if ($backup['databases_list'] !== []): ?>
                        <div class="small text-secondary">
                            <?= e(t('backup.contains_databases', [
                                'names' => implode(', ', $backup['databases_list']),
                            ])) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($backup['exists']): ?>
                        <div class="collapse mt-3" id="sv-restore-<?= $backupId ?>">
                            <form method="post" action="<?= e($base . '/' . $backupId . '/restore') ?>"
                                  class="border rounded p-3 bg-body-tertiary"
                                  data-sv-confirm="<?= e(t('backup.restore_confirm')) ?>">
                                <?= csrf_field() ?>
                                <div class="fw-medium mb-1"><?= e(t('backup.restore_title')) ?></div>
                                <p class="small text-secondary mb-3"><?= e(t('backup.restore_hint')) ?></p>
                                <?php if (in_array('mail', $backup['contents_list'], true)): ?>
                                    <p class="small text-secondary mb-3"><?= e(t('backup.restore_mail_hint')) ?></p>
                                <?php endif; ?>

                                <div class="d-flex flex-wrap gap-3 mb-2">
                                    <?php $hatDateien = in_array('files', $backup['contents_list'], true); ?>
                                    <?php $hatDbs = $backup['databases_list'] !== []; ?>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               id="sv-restore-files-<?= $backupId ?>" name="files"
                                               <?= $hatDateien ? 'checked' : 'disabled' ?>>
                                        <label class="form-check-label" for="sv-restore-files-<?= $backupId ?>">
                                            <?= e(t('backup.scope_files')) ?>
                                        </label>
                                    </div>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               id="sv-restore-dbs-<?= $backupId ?>" name="databases"
                                               <?= $hatDbs ? 'checked' : 'disabled' ?>>
                                        <label class="form-check-label" for="sv-restore-dbs-<?= $backupId ?>">
                                            <?= e(t('backup.scope_databases')) ?>
                                        </label>
                                    </div>
                                    <?php $hatMailSicherung = in_array('mail', $backup['contents_list'], true); ?>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               id="sv-restore-mail-<?= $backupId ?>" name="mail"
                                               <?= $hatMailSicherung ? '' : 'disabled' ?>>
                                        <label class="form-check-label" for="sv-restore-mail-<?= $backupId ?>">
                                            <?= e(t('backup.scope_mail')) ?>
                                        </label>
                                    </div>
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" value="1"
                                               id="sv-restore-clean-<?= $backupId ?>" name="clean">
                                        <label class="form-check-label" for="sv-restore-clean-<?= $backupId ?>">
                                            <?= e(t('backup.restore_clean')) ?>
                                        </label>
                                    </div>
                                </div>

                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <button type="submit" class="btn btn-sm btn-warning d-inline-flex align-items-center gap-2"
                                            <?= $busy ? 'disabled' : '' ?>>
                                        <?= icon('refresh') ?><?= e(t('backup.restore_start')) ?>
                                    </button>
                                    <?php if ($offsite): /* nur lokal: Knoten haben kein Durchblättern */ ?>
                                        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                                           href="<?= e($base . '/' . $backupId . '/browse') ?>">
                                            <?= icon('files') ?><?= e(t('backup.restore_pick')) ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('clock', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('backup.schedule_title')) ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="<?= e($base . '/schedule') ?>" class="row g-3 align-items-end">
            <?= csrf_field() ?>
            <div class="col-sm-4">
                <label class="form-label" for="sv-backup-schedule"><?= e(t('backup.schedule')) ?></label>
                <select class="form-select" id="sv-backup-schedule" name="schedule">
                    <?php foreach (BackupManager::SCHEDULES as $wert): ?>
                        <option value="<?= e($wert) ?>" <?= $schedule === $wert ? 'selected' : '' ?>>
                            <?= e(t('backup.schedule_' . ($wert === '' ? 'off' : $wert))) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-3">
                <label class="form-label" for="sv-backup-keep"><?= e(t('backup.keep')) ?></label>
                <input type="number" class="form-control" id="sv-backup-keep" name="keep"
                       min="1" max="100" value="<?= $keep ?>">
            </div>
            <div class="col-sm-5 d-flex align-items-end gap-2">
                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('check') ?><?= e(t('common.save')) ?>
                </button>
            </div>
        </form>
        <p class="small text-secondary mb-0 mt-3">
            <?= e(t('backup.schedule_hint', ['hour' => sprintf('%02d:00', $hour)])) ?>
        </p>
    </div>
</div>

<?php if ($offsite && \Sernuvio\Core\Auth::isAdmin()): ?>
<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('folder', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('backup.copy_title')) ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="<?= e($base . '/copy') ?>" class="row g-3 align-items-end">
            <?= csrf_field() ?>
            <div class="col-sm-9">
                <label class="form-label" for="sv-backup-copy"><?= e(t('backup.copy_dir')) ?></label>
                <input type="text" class="form-control sv-mono" id="sv-backup-copy" name="dir" maxlength="255"
                       value="<?= e($copy_dir) ?>" placeholder="/mnt/sicherung">
            </div>
            <div class="col-sm-3 d-flex align-items-end">
                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('check') ?><?= e(t('common.save')) ?>
                </button>
            </div>
        </form>
        <p class="small text-secondary mb-0 mt-3"><?= e(t('backup.copy_hint')) ?></p>
    </div>
</div>
<?php endif; ?>

<?php if ($offsite && \Sernuvio\Core\Auth::isAdmin()): ?>
<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('upload', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('backup.remote_title')) ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="<?= e($base . '/remote') ?>" class="row g-3 align-items-end">
            <?= csrf_field() ?>
            <div class="col-sm-5">
                <label class="form-label" for="sv-backup-remote-url"><?= e(t('backup.remote_url')) ?></label>
                <input type="text" class="form-control sv-mono" id="sv-backup-remote-url" name="url" maxlength="255"
                       value="<?= e($remote_url) ?>" placeholder="ftps://ftp.example.com/backups">
            </div>
            <div class="col-sm-3">
                <label class="form-label" for="sv-backup-remote-user"><?= e(t('backup.remote_user')) ?></label>
                <input type="text" class="form-control" id="sv-backup-remote-user" name="user" maxlength="100"
                       value="<?= e($remote_user) ?>" autocomplete="off">
            </div>
            <div class="col-sm-2">
                <label class="form-label" for="sv-backup-remote-password"><?= e(t('backup.remote_password')) ?></label>
                <input type="password" class="form-control" id="sv-backup-remote-password" name="password"
                       autocomplete="new-password"
                       placeholder="<?= e($remote_set ? t('backup.remote_password_keep') : '') ?>">
            </div>
            <div class="col-sm-2 d-flex align-items-end">
                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('check') ?><?= e(t('common.save')) ?>
                </button>
            </div>
        </form>
        <p class="small text-secondary mb-0 mt-3"><?= e(t('backup.remote_hint')) ?></p>
    </div>
</div>
<?php endif; ?>

<?php if ($jobs !== []): ?>
    <div class="card">
        <div class="card-header bg-transparent d-flex align-items-center gap-2">
            <?= icon('logs', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('backup.history')) ?></span>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach ($jobs as $job): ?>
                <?php [$tone, $label] = $badge[(string) $job['status']] ?? ['secondary', 'backup.status_running']; ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                        <span class="fw-medium">
                            <?= e(t('backup.action_' . (string) $job['action'])) ?>
                        </span>
                        <span class="small text-secondary sv-mono"><?= e((string) $job['started_at']) ?></span>
                        <?php if ($job['duration_ms'] !== null): ?>
                            <span class="small text-secondary">
                                <?= e(t('backup.duration', [
                                    'seconds' => number_format((int) $job['duration_ms'] / 1000, 1, ',', '.'),
                                ])) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if ((string) $job['message'] !== ''): ?>
                        <pre class="sv-output mt-2 mb-0"><?= e((string) $job['message']) ?></pre>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
