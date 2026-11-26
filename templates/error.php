<div class="card">
    <div class="card-body text-center p-4 p-md-5">
        <div class="sv-icon-box bg-danger-subtle text-danger mx-auto mb-3">
            <?= icon('warn') ?>
        </div>
        <h1 class="h2 mb-2"><?= e($code) ?></h1>
        <p class="text-secondary"><?= e($message) ?></p>
        <a class="btn btn-outline-primary d-inline-flex align-items-center gap-2" href="/">
            <?= icon('back') ?>
            <span><?= e(t('error.back_home')) ?></span>
        </a>
    </div>
</div>
