<?php
$limit = (int) ($server['feature_limits']['backups'] ?? 0);
?>
<section class="card mb-3">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.backups')) ?></h2></div>
    <?php if ($data['backups'] === []): ?>
        <p class="card-body mb-0 text-secondary"><?= e(t('games.backups_empty')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th scope="col"><?= e(t('games.server_name')) ?></th><th scope="col"><?= e(t('games.status')) ?></th><th scope="col"><?= e(t('games.file_size')) ?></th><th scope="col" class="text-end"><?= e(t('games.actions')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($data['backups'] as $backup): ?>
                        <?php
                        $complete = !empty($backup['completed_at']);
                        $ready = $complete && !empty($backup['is_successful']);
                        $locked = !empty($backup['is_locked']);
                        $actions = [];
                        if ($ready) {
                            $actions['download'] = [t('games.download'), null];
                            $actions['restore'] = [t('games.restore'), t('games.confirm_restore')];
                            $actions['lock'] = [$locked ? t('games.unlock_backup') : t('games.lock_backup'), null];
                        }
                        if ($complete && !$locked) {
                            $actions['delete'] = [t('games.delete'), t('games.confirm_backup_delete')];
                        }
                        ?>
                        <tr>
                            <td><div><?= e($backup['name']) ?></div><small class="text-secondary"><?= e($backup['created_at'] ?? '') ?></small></td>
                            <td><?= e($ready ? t('games.backup_ready') : ($complete ? t('games.backup_failed') : t('games.backup_progress'))) ?></td>
                            <td><?= e(bytes_text((int) $backup['bytes'])) ?></td>
                            <td>
                                <div class="d-flex flex-wrap justify-content-end gap-2">
                                    <?php foreach ($actions as $action => [$label, $confirm]): ?>
                                        <form method="post" action="<?= e($base) ?>/<?= $action === 'download' ? 'download' : 'backup' ?>"
                                              <?= $confirm !== null ? 'data-sv-confirm="' . e($confirm) . '"' : '' ?>>
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="backup" value="<?= e($backup['uuid']) ?>">
                                            <button class="btn btn-sm <?= $action === 'delete' ? 'btn-outline-danger' : 'sv-chip' ?>" name="action" value="<?= e($action) ?>"><?= e($label) ?></button>
                                        </form>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <div class="card-footer bg-transparent">
        <?php if ($limit > 0): ?>
            <form method="post" action="<?= e($base) ?>/backup">
                <?= csrf_field() ?>
                <label for="game-backup-name" class="form-label"><?= e(t('games.backup_name')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="game-backup-name" name="name" maxlength="60" required>
                    <button name="action" value="create" class="btn btn-primary"><?= e(t('games.backup_create')) ?></button>
                </div>
            </form>
        <?php else: ?>
            <a href="<?= e($links('settings')) ?>"><?= e(t('games.backup_enable')) ?></a>
        <?php endif; ?>
    </div>
</section>
