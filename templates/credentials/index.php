<?php
use Sernuvio\Core\Auth;
use Sernuvio\Core\View;

$isAdmin = Auth::isAdmin();
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('credentials.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('credentials.subtitle')) ?></p>
    </div>
    <?php if ($isAdmin && $websites !== []): ?>
        <button type="button" class="btn btn-primary d-inline-flex align-items-center gap-2"
                data-bs-toggle="collapse" data-bs-target="#svNewCredential"
                aria-expanded="false" aria-controls="svNewCredential">
            <?= icon('add') ?><span><?= e(t('credentials.add')) ?></span>
        </button>
    <?php endif; ?>
</div>

<?php if ($isAdmin && $websites === []): ?>
    <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
        <?= icon('info', 'mt-1 flex-shrink-0') ?>
        <div>
            <?= e(t('credentials.need_website')) ?>
            <a href="/websites" class="alert-link"><?= e(t('websites.add')) ?></a>
        </div>
    </div>
<?php endif; ?>

<?php if ($isAdmin && $websites !== []): ?>
    <div class="collapse mb-3" id="svNewCredential">
        <div class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('credentials.add')) ?></div>
            <div class="card-body">
                <?= View::partial('credentials/form', [
                    'websites' => $websites,
                    'types' => $types,
                    'selectedWebsite' => $selectedWebsite,
                    'returnTo' => '',
                    'lockWebsite' => false,
                ]) ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if (($ftp ?? null) !== null): ?>
    <section class="card mb-3"<?= $ftp['setup']['state'] === 'running' ? ' data-sv-poll="5"' : '' ?>>
        <div class="card-body d-flex flex-wrap justify-content-between align-items-start gap-3">
            <div class="min-w-0" style="max-width: 46rem">
                <div class="fw-medium mb-1"><?= e(t('ftp.service')) ?></div>
                <?php if ($ftp['message'] !== ''): ?>
                    <p class="small text-danger mb-0"><?= e($ftp['message']) ?></p>
                <?php elseif ($ftp['setup']['state'] === 'running'): ?>
                    <p class="small text-secondary mb-0"><?= e(t('ftp.setup_running')) ?></p>
                <?php elseif (!$ftp['installed']): ?>
                    <p class="small text-secondary mb-0"><?= e(t('ftp.setup_intro')) ?></p>
                    <?php if ($ftp['setup']['state'] === 'failed'): ?><pre class="sv-output small text-danger mt-2 mb-0"><?= e($ftp['setup']['error']) ?></pre><?php endif; ?>
                <?php else: ?>
                    <p class="small mb-0 <?= $ftp['running'] ? 'text-secondary' : 'text-danger' ?>"><?= e(t($ftp['running'] ? 'ftp.running' : 'ftp.stopped', ['sftp' => (string) \Sernuvio\Core\FtpAccounts::SFTP_PORT])) ?></p>
                    <?php if ($ftp['fingerprint'] !== ''): ?><p class="small text-secondary mb-0"><?= e(t('ftp.fingerprint')) ?> <span class="sv-mono text-break"><?= e($ftp['fingerprint']) ?></span></p><?php endif; ?>
                <?php endif; ?>
            </div>
            <?php if ($ftp['message'] === '' && $ftp['setup']['state'] !== 'running' && (!$ftp['installed'] || !$ftp['running'])): ?>
                <form method="post" action="/credentials/ftp-setup">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-primary"><?= e(t('ftp.setup')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php endif; ?>

<?= View::partial('credentials/table', [
    'credentials' => $credentials,
    'showWebsite' => true,
    'returnTo' => '',
    'isAdmin' => $isAdmin,
]) ?>
