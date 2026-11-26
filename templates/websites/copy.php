<?php $sourceUrl = '/websites/' . (int) $source['id']; ?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('website_copy.title')) ?></h1>
        <span class="text-body-secondary"><?= e($source['domain']) ?></span>
    </div>
    <a class="btn sv-chip" href="<?= e($sourceUrl) ?>"><?= icon('back') ?> <?= e(t('common.cancel')) ?></a>
</div>

<section class="card">
    <form class="card-body" action="<?= e($sourceUrl . '/copy') ?>" method="post">
        <?= csrf_field() ?>
        <p class="text-body-secondary"><?= e(t('website_copy.description')) ?></p>
        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label" for="copy-name"><?= e(t('websites.name')) ?></label>
                <input class="form-control" id="copy-name" name="name" maxlength="180"
                       value="<?= e(t('website_copy.suggested_name', ['name' => mb_substr($source['name'], 0, 145)])) ?>" required>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="copy-domain"><?= e(t('websites.domain')) ?></label>
                <input class="form-control sv-mono" id="copy-domain" name="domain" maxlength="253" required
                       autocomplete="off" placeholder="staging.example.com">
            </div>
        </div>
        <?php if ($hasDatabases): ?>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="databases" id="copy-databases" value="1" checked>
                <label class="form-check-label" for="copy-databases"><?= e(t('website_copy.databases')) ?></label>
            </div>
        <?php endif; ?>
        <p class="small text-body-secondary"><?= e(t('website_copy.rebind')) ?></p>
        <button class="btn btn-primary" type="submit"><?= icon('copy') ?> <?= e(t('website_copy.title')) ?></button>
    </form>
</section>
