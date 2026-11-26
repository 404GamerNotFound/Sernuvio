<section class="card mb-3">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.server_settings')) ?></h2></div>
    <div class="card-body">
        <form method="post" action="<?= e($base) ?>/settings" class="mb-4">
            <?= csrf_field() ?>
            <label for="game-settings-name" class="form-label"><?= e(t('games.server_name')) ?></label>
            <div class="input-group">
                <input id="game-settings-name" class="form-control" name="name" value="<?= e($server['name']) ?>" maxlength="60" required>
                <button class="btn sv-chip" name="action" value="rename"><?= e(t('games.rename')) ?></button>
            </div>
        </form>
        <form method="post" action="<?= e($base) ?>/settings">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-sm-6 col-xl-3">
                    <label for="game-limit-memory" class="form-label"><?= e(t('games.memory')) ?></label>
                    <input id="game-limit-memory" class="form-control" name="memory" type="number" min="0" value="<?= (int) $server['limits']['memory'] ?>" required>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label for="game-limit-disk" class="form-label"><?= e(t('games.disk')) ?></label>
                    <input id="game-limit-disk" class="form-control" name="disk" type="number" min="0" value="<?= (int) $server['limits']['disk'] ?>" required>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label for="game-limit-cpu" class="form-label"><?= e(t('games.cpu')) ?></label>
                    <input id="game-limit-cpu" class="form-control" name="cpu" type="number" min="0" max="10000" value="<?= (int) $server['limits']['cpu'] ?>" required>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label for="game-limit-backups" class="form-label"><?= e(t('games.backup_limit')) ?></label>
                    <input id="game-limit-backups" class="form-control" name="backups" type="number" min="0" max="100" value="<?= (int) $server['feature_limits']['backups'] ?>" required>
                </div>
                <div class="col-sm-6 col-xl-3">
                    <label for="game-limit-allocations" class="form-label"><?= e(t('games.network_limit')) ?></label>
                    <input id="game-limit-allocations" class="form-control" name="allocations" type="number" min="0" max="100" value="<?= (int) $server['feature_limits']['allocations'] ?>" required>
                </div>
            </div>
            <button class="btn btn-primary mt-3" name="action" value="limits"><?= e(t('games.save')) ?></button>
        </form>
    </div>
</section>

<section class="card border-danger-subtle">
    <div class="card-header bg-transparent"><h2 class="h6 mb-0"><?= e(t('games.maintenance')) ?></h2></div>
    <div class="card-body">
        <?php if (\Sernuvio\Core\Auth::isAdmin()): ?>
        <form method="post" action="<?= e($base) ?>/settings" data-sv-confirm="<?= e(t('games.confirm_reinstall')) ?>" class="mb-4">
            <?= csrf_field() ?>
            <button class="btn btn-outline-danger" name="action" value="reinstall"><?= e(t('games.reinstall')) ?></button>
        </form>
        <?php endif; ?>
        <form method="post" action="<?= e($base) ?>/delete" data-sv-confirm="<?= e(t('games.confirm_server_delete')) ?>">
            <?= csrf_field() ?>
            <label class="form-label" for="game-delete-name"><?= e(t('games.delete_name', ['name' => $server['name']])) ?></label>
            <div class="input-group">
                <input id="game-delete-name" class="form-control" name="name" autocomplete="off" required>
                <button class="btn btn-outline-danger"><?= e(t('games.delete_server')) ?></button>
            </div>
        </form>
    </div>
</section>
