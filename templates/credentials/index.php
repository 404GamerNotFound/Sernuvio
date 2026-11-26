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

<?= View::partial('credentials/table', [
    'credentials' => $credentials,
    'showWebsite' => true,
    'returnTo' => '',
    'isAdmin' => $isAdmin,
]) ?>
