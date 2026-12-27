<?php
/**
 * Sicherung des ganzen Servers.
 *
 * @var ?array<string, mixed> $state aus ServerBackup::normalize()
 * @var string $error
 * @var bool $recoverySaved
 * @var ?array<string, mixed> $form Eingaben nach einem Fehler, `scan` mit dem noch nicht bestätigten Host-Schlüssel
 */
use Sernuvio\Core\ServerBackup;

$zeit = static fn (int $wann): string => date('d.m.Y H:i', $wann);
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('server_backup.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('server_backup.intro')) ?></p>
</div>

<?php if ($state === null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
    <?php return; ?>
<?php endif; ?>
<?php
$z = $state['target'];
$lauf = $state['run'];
$wert = static fn (string $feld, string $stand): string => is_scalar($form[$feld] ?? null) ? (string) $form[$feld] : $stand;
$typ = $wert('type', $z['type']);
$scan = is_array($form['scan'] ?? null) ? $form['scan'] : null;
$feld = static function (string $name, string $stand, string $label, string $platzhalter = '', bool $pflicht = true, string $art = 'text') use ($wert): void { ?>
    <label class="form-label small" for="sv-sb-<?= e($name) ?>"><?= e(t($label)) ?></label>
    <input type="<?= e($art) ?>" class="form-control form-control-sm sv-mono mb-3" id="sv-sb-<?= e($name) ?>" name="<?= e($name) ?>" value="<?= $art === 'password' ? '' : e($wert($name, $stand)) ?>"
           placeholder="<?= e($platzhalter) ?>" spellcheck="false" autocomplete="<?= $art === 'password' ? 'new-password' : 'off' ?>" <?= $pflicht ? 'required' : '' ?>>
<?php };
?>

<?php if ($state['configured'] && !$recoverySaved): ?>
    <div class="alert alert-danger" role="alert"><?= e(t('server_backup.recovery_missing')) ?></div>
<?php endif; ?>
<?php if ($state['configured'] && $state['same_disk']): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('server_backup.same_disk')) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-12 col-xl-6">
        <?php if ($state['configured']): ?>
            <section class="card mb-4"<?= $lauf['state'] === 'running' ? ' data-sv-poll="10"' : '' ?>>
                <div class="card-header bg-transparent d-flex justify-content-between align-items-center gap-2">
                    <span class="fw-medium"><?= e(t('server_backup.last')) ?></span>
                    <?php if ($lauf['state'] !== ''): ?>
                        <span class="badge text-bg-<?= ['ok' => 'success-subtle text-success-emphasis', 'failed' => 'danger-subtle text-danger-emphasis', 'running' => 'primary-subtle text-primary-emphasis'][$lauf['state']] ?>"><?= e(t('server_backup.state_' . $lauf['state'])) ?></span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if ($lauf['ok_at'] > 0): ?>
                        <p class="mb-2"><?= e(t('server_backup.last_ok', ['time' => $zeit($lauf['ok_at']), 'minutes' => (string) max(1, (int) round($lauf['seconds'] / 60)), 'added' => $lauf['added'] ?: '–'])) ?></p>
                    <?php elseif ($lauf['state'] === ''): ?>
                        <p class="text-secondary mb-2"><?= e(t('server_backup.never')) ?></p>
                    <?php endif; ?>
                    <?php if ($lauf['state'] === 'failed'): ?>
                        <pre class="sv-output small text-danger mb-3"><?= e($lauf['error']) ?></pre>
                    <?php endif; ?>
                    <?php foreach ($lauf['warnings'] as $warnung): ?>
                        <p class="small text-warning-emphasis mb-2"><?= icon('warn') ?> <?= e($warnung) ?></p>
                    <?php endforeach; ?>
                    <form method="post" action="/settings/server-backup/run">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary btn-sm" <?= $lauf['state'] === 'running' ? 'disabled' : '' ?>><?= e(t($lauf['state'] === 'running' ? 'server_backup.state_running' : 'server_backup.run')) ?></button>
                    </form>
                </div>
                <?php if ($lauf['snapshots'] !== []): ?>
                    <ul class="list-group list-group-flush border-top small">
                        <?php foreach (array_slice($lauf['snapshots'], 0, 10) as $stand): ?>
                            <li class="list-group-item d-flex justify-content-between"><span><?= e($zeit($stand['time'])) ?></span><span class="sv-mono text-secondary"><?= e($stand['id']) ?></span></li>
                        <?php endforeach; ?>
                        <?php if (count($lauf['snapshots']) > 10): ?>
                            <li class="list-group-item text-secondary"><?= e(t('server_backup.more', ['count' => (string) (count($lauf['snapshots']) - 10)])) ?></li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="card mb-4">
                <div class="card-header bg-transparent fw-medium"><?= e(t('server_backup.recovery_title')) ?></div>
                <div class="card-body">
                    <p class="small text-secondary"><?= e(t('server_backup.recovery_intro')) ?></p>
                    <form method="post" action="/settings/server-backup/recovery" class="mb-3">
                        <?= csrf_field() ?>
                        <label class="form-label small" for="sv-sb-password"><?= e(t('ssh.password')) ?></label>
                        <div class="input-group input-group-sm">
                            <input type="password" class="form-control" id="sv-sb-password" name="current_password" autocomplete="current-password" required>
                            <button type="submit" class="btn <?= $recoverySaved ? 'sv-chip' : 'btn-primary' ?>"><?= icon('download') ?> <?= e(t('server_backup.recovery_download')) ?></button>
                        </div>
                    </form>
                    <p class="small mb-2"><?= e(t('server_backup.restore_intro')) ?></p>
                    <pre class="sv-output small mb-0">sudo sernuvio-serverbackup --restore=sernuvio-wiederherstellung.json</pre>
                </div>
            </section>
        <?php endif; ?>

        <section class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('server_backup.contents_title')) ?></div>
            <div class="card-body small">
                <p class="mb-2"><?= e(t('server_backup.contents')) ?></p>
                <p class="text-secondary mb-0"><?= e(t('server_backup.contents_not')) ?></p>
            </div>
        </section>
    </div>

    <div class="col-12 col-xl-6" id="sv-backup-target">
        <section class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('server_backup.target_title')) ?></div>
            <form class="card-body" method="post" action="/settings/server-backup" data-sv-switch="type" autocomplete="off">
                <?= csrf_field() ?>
                <label class="form-label small" for="sv-sb-type"><?= e(t('server_backup.type')) ?></label>
                <select class="form-select form-select-sm mb-3" id="sv-sb-type" name="type">
                    <?php foreach (ServerBackup::TYPES as $t): ?>
                        <option value="<?= e($t) ?>" <?= $t === $typ ? 'selected' : '' ?>><?= e(t('server_backup.type_' . $t)) ?></option>
                    <?php endforeach; ?>
                </select>

                <div data-sv-case="type:sftp"<?= $typ === 'sftp' ? '' : ' hidden' ?>>
                    <?php if ($state['public_key'] === ''): ?>
                        <p class="small text-secondary"><?= e(t('server_backup.key_none')) ?></p>
                        <button type="submit" class="btn btn-sm sv-chip mb-3" formaction="/settings/server-backup/key" formnovalidate><?= e(t('server_backup.key_create')) ?></button>
                    <?php else: ?>
                        <label class="form-label small"><?= e(t('server_backup.key_label')) ?></label>
                        <pre class="sv-output small mb-1"><?= e($state['public_key']) ?></pre>
                        <button type="button" class="btn btn-sm sv-chip mb-3" data-sv-copy="<?= e($state['public_key']) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                        <?php $feld('host', $z['host'], 'server_backup.host', 'backup.example.com'); ?>
                        <div class="row g-3">
                            <div class="col-8"><?php $feld('user', $z['user'], 'server_backup.user'); ?></div>
                            <div class="col-4"><?php $feld('port', (string) $z['port'], 'server_backup.port', '22'); ?></div>
                        </div>
                        <?php $feld('sftp_path', $z['type'] === 'sftp' ? $z['path'] : '', 'server_backup.path', 'sernuvio'); ?>
                        <?php if ($scan !== null): ?>
                            <div class="alert alert-info small">
                                <p class="mb-2"><?= e(t('server_backup.trust_intro')) ?></p>
                                <p class="sv-mono text-break mb-2"><?= e($scan['fingerprint']) ?></p>
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" id="sv-sb-trust" name="hostkey" value="<?= e($scan['hostkey']) ?>" required>
                                    <label class="form-check-label" for="sv-sb-trust"><?= e(t('server_backup.trust')) ?></label>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div data-sv-case="type:s3"<?= $typ === 's3' ? '' : ' hidden' ?>>
                    <?php
                    $feld('endpoint', $z['endpoint'], 'server_backup.endpoint', 's3.eu-central-1.amazonaws.com');
                    $feld('bucket', $z['type'] === 's3' ? $z['path'] : '', 'server_backup.bucket', 'mein-bucket/server1');
                    $feld('region', $z['region'], 'server_backup.region', 'us-east-1', false);
                    $feld('key_id', $z['key_id'], 'server_backup.key_id');
                    $feld('secret', '', $z['type'] === 's3' && $z['key_id'] !== '' ? 'server_backup.secret_keep' : 'server_backup.secret', '', $z['key_id'] === '', 'password');
                    ?>
                </div>

                <div data-sv-case="type:local"<?= $typ === 'local' ? '' : ' hidden' ?>>
                    <?php $feld('local_path', $z['type'] === 'local' ? $z['path'] : '', 'server_backup.local_path', '/mnt/backup'); ?>
                    <p class="small text-secondary"><?= e(t('server_backup.local_hint')) ?></p>
                </div>

                <hr>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="sv-sb-enabled" name="enabled" value="1" <?= $state['enabled'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-sb-enabled"><?= e(t('server_backup.daily_on')) ?></label>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-6 col-md-3">
                        <label class="form-label small" for="sv-sb-hour"><?= e(t('server_backup.hour')) ?></label>
                        <select class="form-select form-select-sm" id="sv-sb-hour" name="hour">
                            <?php for ($h = 0; $h < 24; $h++): ?>
                                <option value="<?= $h ?>" <?= $h === (int) $wert('hour', (string) $state['hour']) ? 'selected' : '' ?>><?= sprintf('%02d:00', $h) ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <?php foreach (['daily' => [1, 60], 'weekly' => [0, 52], 'monthly' => [0, 60]] as $art => [$min, $max]): ?>
                        <div class="col-6 col-md-3">
                            <label class="form-label small" for="sv-sb-<?= $art ?>"><?= e(t('server_backup.keep_' . $art)) ?></label>
                            <input type="number" class="form-control form-control-sm" id="sv-sb-<?= $art ?>" name="<?= $art ?>" min="<?= $min ?>" max="<?= $max ?>" required value="<?= e($wert($art, (string) $state[$art])) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary btn-sm"><?= e(t('server_backup.save')) ?></button>
                <p class="small text-secondary mt-2 mb-0"><?= e(t('server_backup.save_hint')) ?></p>
            </form>
        </section>
    </div>
</div>
