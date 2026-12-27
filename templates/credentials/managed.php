<?php
/**
 * FTP- und SFTP-Zugänge einer Webseite, die Sernuvio selbst anlegt.
 *
 * @var array<string, mixed> $website
 * @var list<array<string, mixed>> $accounts
 * @var bool $canEdit
 */
use Sernuvio\Core\FtpAccounts;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\MailManager;

$basis = '/websites/' . (int) $website['id'] . '/ftp';
$bereit = FtpAccounts::ready();
if (!$bereit && !Sernuvio\Core\Auth::isAdmin()) {
    return;
}
?>
<section class="card mb-3">
    <div class="card-header bg-transparent fw-medium"><?= e(t('ftp.title')) ?></div>
    <?php if (!$bereit): ?>
        <div class="card-body small text-secondary"><?= e(t('ftp.not_ready')) ?> <a href="/credentials"><?= e(t('ftp.setup')) ?></a></div>
</section>
        <?php return; ?>
    <?php endif; ?>
    <div class="card-body border-bottom small text-secondary">
        <?= e(t('ftp.intro', ['host' => (string) Hosting::accessHost(), 'sftp' => (string) FtpAccounts::SFTP_PORT])) ?>
    </div>
    <div class="list-group list-group-flush">
        <?php foreach ($accounts as $z): ?>
            <?php $id = (int) $z['id']; ?>
            <div class="list-group-item">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="min-w-0">
                        <div class="sv-mono text-break"><?= e($z['username']) ?></div>
                        <div class="small text-secondary"><?= e($z['path'] === '' ? t('ftp.path_all') : t('ftp.path_only', ['path' => (string) $z['path']])) ?></div>
                    </div>
                    <div class="d-flex gap-1">
                        <form method="post" action="/credentials/<?= $id ?>/reveal">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm sv-chip"><?= e(t('credentials.connection_info')) ?></button>
                        </form>
                        <?php if ($canEdit): ?>
                            <button type="button" class="btn btn-sm sv-chip" data-bs-toggle="collapse" data-bs-target="#sv-ftp-<?= $id ?>" aria-expanded="false" aria-controls="sv-ftp-<?= $id ?>"
                                    title="<?= e(t('ftp.new_password')) ?>" aria-label="<?= e(t('ftp.new_password')) ?>"><?= icon('key') ?></button>
                            <form method="post" action="<?= e($basis . '/' . $id . '/delete') ?>" data-sv-confirm="<?= e(t('ftp.delete_confirm', ['name' => (string) $z['username']])) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= e(t('common.delete')) ?>" aria-label="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($canEdit): ?>
                    <form method="post" action="<?= e($basis . '/' . $id . '/password') ?>" class="collapse mt-2" id="sv-ftp-<?= $id ?>">
                        <?= csrf_field() ?>
                        <div class="input-group input-group-sm" style="max-width: 24rem">
                            <input type="password" class="form-control" name="password" required minlength="<?= MailManager::MIN_PASSWORD ?>" autocomplete="new-password"
                                   placeholder="<?= e(t('ftp.new_password')) ?>" aria-label="<?= e(t('ftp.new_password')) ?>">
                            <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <?php if ($accounts === []): ?>
            <div class="list-group-item text-secondary small"><?= e(t('ftp.empty')) ?></div>
        <?php endif; ?>
    </div>
    <?php if ($canEdit): ?>
        <form method="post" action="<?= e($basis) ?>" class="card-body border-top row g-3 mx-0">
            <?= csrf_field() ?>
            <div class="col-12 col-lg-5">
                <label class="form-label small" for="sv-ftp-name"><?= e(t('ftp.name')) ?></label>
                <div class="input-group input-group-sm">
                    <input type="text" class="form-control sv-mono" id="sv-ftp-name" name="name" required maxlength="32" pattern="[a-z0-9]([a-z0-9._\-]{0,30}[a-z0-9])?" autocomplete="off" spellcheck="false">
                    <span class="input-group-text sv-mono text-truncate">@<?= e($website['domain']) ?></span>
                </div>
            </div>
            <div class="col-12 col-md-6 col-lg-4">
                <label class="form-label small" for="sv-ftp-password"><?= e(t('credentials.password')) ?></label>
                <input type="password" class="form-control form-control-sm" id="sv-ftp-password" name="password" required minlength="<?= MailManager::MIN_PASSWORD ?>" autocomplete="new-password">
                <div class="form-text"><?= e(t('ftp.password_hint', ['min' => (string) MailManager::MIN_PASSWORD])) ?></div>
            </div>
            <div class="col-12 col-md-6 col-lg-3">
                <label class="form-label small" for="sv-ftp-path"><?= e(t('ftp.path')) ?></label>
                <input type="text" class="form-control form-control-sm sv-mono" id="sv-ftp-path" name="path" maxlength="200" placeholder="wp-content/uploads" spellcheck="false">
                <div class="form-text"><?= e(t('ftp.path_hint')) ?></div>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary btn-sm"><?= e(t('ftp.create')) ?></button></div>
        </form>
    <?php endif; ?>
</section>
