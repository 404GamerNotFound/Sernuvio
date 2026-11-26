<section class="card">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.network')) ?></h2></div>
    <div class="card-body">
        <div class="table-responsive">
            <table class="table align-middle">
                <thead><tr><th scope="col"><?= e(t('games.connect_address')) ?></th><th scope="col"><?= e(t('games.notes')) ?></th><th scope="col" class="text-end"><?= e(t('games.actions')) ?></th></tr></thead>
                <tbody>
                    <?php foreach ($data['allocations'] as $port): ?>
                        <tr>
                            <td><code><?= e(($port['ip_alias'] ?? '') ?: $port['ip']) ?>:<?= (int) $port['port'] ?></code>
                                <?php if (!empty($port['is_default'])): ?><div class="text-secondary small"><?= e(t('games.primary_address')) ?></div><?php endif; ?>
                            </td>
                            <td>
                                <form method="post" action="<?= e($base) ?>/network" class="input-group input-group-sm">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="allocation" value="<?= (int) $port['id'] ?>">
                                    <input class="form-control" name="notes" maxlength="191" value="<?= e($port['notes'] ?? '') ?>" aria-label="<?= e(t('games.notes')) ?>">
                                    <button class="btn sv-chip" name="action" value="notes"><?= e(t('games.save')) ?></button>
                                </form>
                            </td>
                            <td>
                                <?php if (empty($port['is_default'])): ?>
                                    <div class="d-flex flex-wrap justify-content-end gap-2">
                                        <form method="post" action="<?= e($base) ?>/network">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="allocation" value="<?= (int) $port['id'] ?>">
                                            <button class="btn btn-sm sv-chip" name="action" value="primary"><?= e(t('games.make_primary')) ?></button>
                                        </form>
                                        <form method="post" action="<?= e($base) ?>/network" data-sv-confirm="<?= e(t('games.confirm_port_remove')) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="allocation" value="<?= (int) $port['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger" name="action" value="remove"><?= e(t('games.delete')) ?></button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form method="post" action="<?= e($base) ?>/network">
            <?= csrf_field() ?>
            <button class="btn btn-primary" name="action" value="add"><?= e(t('games.add_port')) ?></button>
            <a class="btn sv-chip" href="<?= e($links('settings')) ?>"><?= e(t('games.network_limit')) ?></a>
        </form>
    </div>
</section>
