<?php
/**
 * Geschützte Verzeichnisse einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var list<array<string, mixed>> $dirs   je Eintrag ergänzt: users, exists
 * @var int $limit
 * @var string $base   Ziel der Formulare; für Webseiten auf einem Hosting-Knoten /websites/{id}/hosting/protected
 */
$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/protected';
?>
<div class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('protected', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('protection.title')) ?></span>
            <span class="badge text-bg-secondary"><?= count($dirs) ?></span>
        </span>
        <span class="small text-secondary"><?= e(t('protection.hint')) ?></span>
    </div>

    <?php if ($dirs === []): ?>
        <div class="card-body">
            <p class="text-secondary mb-0"><?= e(t('protection.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($dirs as $dir): ?>
                <?php $dirId = (int) $dir['id']; ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <code class="sv-mono fw-medium"><?= e((string) $dir['path']) ?></code>
                        <?php if ((string) $dir['path'] === '/'): ?>
                            <span class="badge text-bg-warning"><?= e(t('protection.whole_site')) ?></span>
                        <?php endif; ?>
                        <?php if (!$dir['exists']): ?>
                            <span class="badge text-bg-light border text-warning-emphasis">
                                <?= e(t('protection.dir_missing')) ?>
                            </span>
                        <?php endif; ?>
                        <span class="badge text-bg-light border">
                            <?= e(t('protection.user_count', ['count' => count($dir['users'])])) ?>
                        </span>

                        <span class="ms-auto d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                                    data-bs-toggle="collapse" data-bs-target="#sv-prot-<?= $dirId ?>">
                                <?= icon('users') ?><?= e(t('protection.manage')) ?>
                            </button>
                            <form method="post" action="<?= e($base . '/' . $dirId . '/delete') ?>"
                                  data-sv-confirm="<?= e(t('protection.delete_confirm')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-2">
                                    <?= icon('delete') ?><?= e(t('protection.remove')) ?>
                                </button>
                            </form>
                        </span>
                    </div>

                    <div class="small text-secondary mt-1">
                        <?= e(t('protection.realm_is', ['realm' => (string) $dir['realm']])) ?>
                    </div>

                    <div class="collapse mt-3" id="sv-prot-<?= $dirId ?>">
                        <div class="border rounded p-3 bg-body-tertiary">
                            <div class="table-responsive">
                                <table class="table table-sm align-middle mb-3">
                                    <thead>
                                        <tr>
                                            <th><?= e(t('protection.username')) ?></th>
                                            <th class="text-end"><?= e(t('common.actions')) ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($dir['users'] as $user): ?>
                                            <?php $userId = (int) $user['id']; ?>
                                            <tr>
                                                <td class="sv-mono"><?= e((string) $user['username']) ?></td>
                                                <td>
                                                    <div class="d-flex flex-wrap justify-content-end gap-2">
                                                        <form method="post"
                                                              action="<?= e($base . '/' . $dirId . '/users/' . $userId . '/password') ?>"
                                                              class="d-flex gap-2">
                                                            <?= csrf_field() ?>
                                                            <input type="password" class="form-control form-control-sm"
                                                                   name="password" style="max-width: 14rem"
                                                                   placeholder="<?= e(t('protection.new_password')) ?>"
                                                                   autocomplete="new-password" required>
                                                            <button type="submit" class="btn btn-sm sv-chip">
                                                                <?= e(t('protection.set_password')) ?>
                                                            </button>
                                                        </form>
                                                        <form method="post"
                                                              action="<?= e($base . '/' . $dirId . '/users/' . $userId . '/delete') ?>"
                                                              data-sv-confirm="<?= e(t('protection.user_delete_confirm')) ?>">
                                                            <?= csrf_field() ?>
                                                            <button type="submit" class="btn btn-sm sv-chip text-danger">
                                                                <?= icon('delete') ?>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>

                            <form method="post" action="<?= e($base . '/' . $dirId . '/users') ?>"
                                  class="row g-2 align-items-end mb-3">
                                <?= csrf_field() ?>
                                <div class="col-sm-4">
                                    <label class="form-label" for="sv-prot-user-<?= $dirId ?>">
                                        <?= e(t('protection.add_user')) ?>
                                    </label>
                                    <input type="text" class="form-control" id="sv-prot-user-<?= $dirId ?>"
                                           name="username" autocomplete="off" required>
                                </div>
                                <div class="col-sm-4">
                                    <label class="form-label" for="sv-prot-pass-<?= $dirId ?>">
                                        <?= e(t('protection.password')) ?>
                                    </label>
                                    <input type="password" class="form-control" id="sv-prot-pass-<?= $dirId ?>"
                                           name="password" autocomplete="new-password" required>
                                </div>
                                <div class="col-sm-4">
                                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                                        <?= icon('add') ?><?= e(t('protection.add')) ?>
                                    </button>
                                </div>
                            </form>

                            <form method="post" action="<?= e($base . '/' . $dirId) ?>"
                                  class="row g-2 align-items-end">
                                <?= csrf_field() ?>
                                <div class="col-sm-8">
                                    <label class="form-label" for="sv-prot-realm-<?= $dirId ?>">
                                        <?= e(t('protection.realm')) ?>
                                    </label>
                                    <input type="text" class="form-control" id="sv-prot-realm-<?= $dirId ?>"
                                           name="realm" value="<?= e((string) $dir['realm']) ?>" maxlength="60">
                                </div>
                                <div class="col-sm-4">
                                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                                        <?= icon('check') ?><?= e(t('common.save')) ?>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if (count($dirs) < $limit): ?>
    <div class="card">
        <div class="card-header bg-transparent d-flex align-items-center gap-2">
            <?= icon('add', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('protection.new_title')) ?></span>
        </div>
        <div class="card-body">
            <form method="post" action="<?= e($base) ?>" class="row g-3">
                <?= csrf_field() ?>
                <div class="col-md-3">
                    <label class="form-label" for="sv-prot-path"><?= e(t('protection.path')) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-prot-path" name="path"
                           placeholder="/intern" required>
                    <div class="form-text"><?= e(t('protection.path_hint')) ?></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sv-prot-realm"><?= e(t('protection.realm')) ?></label>
                    <input type="text" class="form-control" id="sv-prot-realm" name="realm"
                           maxlength="60" placeholder="<?= e(t('protection.default_realm')) ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sv-prot-username"><?= e(t('protection.username')) ?></label>
                    <input type="text" class="form-control" id="sv-prot-username" name="username"
                           autocomplete="off" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="sv-prot-password"><?= e(t('protection.password')) ?></label>
                    <input type="password" class="form-control" id="sv-prot-password" name="password"
                           autocomplete="new-password" required>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2">
                        <?= icon('protected') ?><?= e(t('protection.protect')) ?>
                    </button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
