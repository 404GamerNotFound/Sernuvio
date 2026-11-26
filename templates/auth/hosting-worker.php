<div class="card p-4">
    <h1 class="h4"><?= e(t('hosting.central_login')) ?></h1>
    <p class="text-body-secondary"><?= e(t('hosting.worker_hint')) ?></p>
    <?php if ($primary !== null): ?>
        <a class="btn btn-primary align-self-start" href="<?= e($primary . '/login') ?>"><?= e(t('hosting.open_primary')) ?></a>
    <?php endif; ?>
</div>
