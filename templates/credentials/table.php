<?php
/**
 * @var list<array<string, mixed>> $credentials
 * @var bool $showWebsite   Spalte "Webseite" anzeigen
 * @var string $returnTo    "website" oder "" – wohin nach dem Löschen zurück
 * @var bool $isAdmin
 */
$spalten = 4 + ($showWebsite ? 1 : 0) + ($isAdmin ? 1 : 0);
?>
<div class="card">
    <?php if ($credentials === []): ?>
        <div class="sv-empty">
            <?= icon('credentials', 'mb-2') ?>
            <p class="mb-0"><?= e(t('credentials.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('credentials.type')) ?></th>
                        <?php if ($showWebsite): ?>
                            <th scope="col"><?= e(t('credentials.website')) ?></th>
                        <?php endif; ?>
                        <th scope="col"><?= e(t('credentials.host')) ?></th>
                        <th scope="col"><?= e(t('credentials.username')) ?></th>
                        <?php if ($isAdmin): ?>
                            <th scope="col"><?= e(t('credentials.assigned_users')) ?></th>
                        <?php endif; ?>
                        <th scope="col" class="text-end"><?= e(t('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($credentials as $credential): ?>
                    <?php
                    $isSsh = (string) $credential['type'] === 'ssh';
                    $eigen = (int) ($credential['managed'] ?? 0) === 1;
                    ?>
                    <tr>
                        <td>
                            <span class="badge d-inline-flex align-items-center gap-1 <?= $isSsh ? 'text-bg-dark' : 'text-bg-secondary' ?>">
                                <?= icon($isSsh ? 'ssh' : 'ftp') ?>
                                <?= e($eigen ? 'SFTP / FTP' : strtoupper((string) $credential['type'])) ?>
                            </span>
                        </td>
                        <?php if ($showWebsite): ?>
                            <td>
                                <a class="text-decoration-none" href="/websites/<?= (int) $credential['website_id'] ?>">
                                    <?= e($credential['website_name']) ?>
                                </a>
                                <div class="small text-secondary"><?= e($credential['website_domain']) ?></div>
                            </td>
                        <?php endif; ?>
                        <td class="sv-mono"><?= e($credential['host']) ?>:<?= (int) $credential['port'] ?></td>
                        <td class="sv-mono"><?= e($credential['username']) ?></td>
                        <?php if ($isAdmin): ?>
                            <td>
                                <?php if ((int) $credential['user_count'] === 0): ?>
                                    <span class="badge bg-body-tertiary border text-secondary"><?= e(t('credentials.unassigned')) ?></span>
                                <?php else: ?>
                                    <span class="badge text-bg-light border"><?= (int) $credential['user_count'] ?></span>
                                <?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <form method="post" action="/credentials/<?= (int) $credential['id'] ?>/reveal">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                            title="<?= e(t('credentials.connection_info')) ?>">
                                        <?= icon('search') ?>
                                        <span class="d-none d-xl-inline"><?= e(t('credentials.connection_info')) ?></span>
                                    </button>
                                </form>
                                <?php if ($isAdmin): ?>
                                    <?php if (!$eigen): ?>
                                    <button type="button" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                            data-bs-toggle="collapse" data-bs-target="#svEdit<?= (int) $credential['id'] ?>"
                                            aria-expanded="false" aria-controls="svEdit<?= (int) $credential['id'] ?>"
                                            title="<?= e(t('credentials.edit')) ?>"><?= icon('edit') ?></button>
                                    <?php endif; ?>
                                    <form method="post" action="/credentials/<?= (int) $credential['id'] ?>/delete"
                                          data-sv-confirm="<?= e(t('credentials.delete_confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                title="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php if ($isAdmin && !$eigen): ?>
                        <tr class="collapse" id="svEdit<?= (int) $credential['id'] ?>">
                            <td colspan="<?= $spalten ?>" class="bg-body-tertiary">
                                <form method="post" action="/credentials/<?= (int) $credential['id'] ?>/update"
                                      class="row g-2 align-items-end" novalidate>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">
                                    <div class="col-12 col-md-4">
                                        <label class="form-label small mb-1" for="svEu<?= (int) $credential['id'] ?>"><?= e(t('credentials.username')) ?></label>
                                        <input type="text" class="form-control form-control-sm sv-mono" id="svEu<?= (int) $credential['id'] ?>"
                                               name="username" value="<?= e($credential['username']) ?>" required autocomplete="off">
                                    </div>
                                    <div class="col-6 col-md-2">
                                        <label class="form-label small mb-1" for="svEp<?= (int) $credential['id'] ?>"><?= e(t('credentials.port')) ?></label>
                                        <input type="number" class="form-control form-control-sm sv-mono" id="svEp<?= (int) $credential['id'] ?>"
                                               name="port" value="<?= (int) $credential['port'] ?>" min="1" max="65535" required>
                                    </div>
                                    <div class="col-12 col-md-4">
                                        <label class="form-label small mb-1" for="svEw<?= (int) $credential['id'] ?>"><?= e(t('credentials.password')) ?></label>
                                        <input type="password" class="form-control form-control-sm" id="svEw<?= (int) $credential['id'] ?>"
                                               name="password" autocomplete="new-password" placeholder="<?= e(t('credentials.password_keep')) ?>">
                                    </div>
                                    <div class="col-12 col-md-2 text-md-end">
                                        <button type="submit" class="btn btn-sm btn-primary"><?= e(t('credentials.update')) ?></button>
                                    </div>
                                </form>
                            </td>
                        </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
