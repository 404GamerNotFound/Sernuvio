<?php
/**
 * Seiten-Cache einer Webseite (Core\PageCache).
 *
 * @var array<string, mixed> $website
 * @var array{enabled: int, minutes: int, gen: int} $cache
 */
$id = (int) $website['id'];
?>
<section class="card mb-3" id="sv-cache">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('activity', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('cache.title')) ?></span>
        <span class="badge ms-auto text-bg-<?= $cache['enabled'] === 1 ? 'success-subtle text-success-emphasis' : 'secondary' ?>">
            <?= e(t($cache['enabled'] === 1 ? 'cache.on' : 'cache.off')) ?></span>
    </div>
    <div class="card-body">
        <p class="small text-secondary"><?= e(t('cache.intro')) ?></p>
        <form method="post" action="/websites/<?= $id ?>/cache" class="row g-2 align-items-end mb-2">
            <?= csrf_field() ?>
            <div class="col-auto">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" name="enabled" value="1" id="sv-cache-on"
                           <?= $cache['enabled'] === 1 ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-cache-on"><?= e(t('cache.enable')) ?></label>
                </div>
            </div>
            <div class="col-auto">
                <label class="form-label small mb-1" for="sv-cache-minutes"><?= e(t('cache.minutes')) ?></label>
                <input type="number" class="form-control form-control-sm" id="sv-cache-minutes" name="minutes" min="1"
                       max="<?= \Sernuvio\Core\PageCache::MAX_MINUTES ?>" value="<?= (int) $cache['minutes'] ?>" style="width: 7rem">
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
            </div>
        </form>
        <?php if ($cache['enabled'] === 1): ?>
            <form method="post" action="/websites/<?= $id ?>/cache/purge" class="mt-2">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm sv-chip"><?= icon('refresh') ?> <?= e(t('cache.purge')) ?></button>
            </form>
        <?php endif; ?>
        <div class="form-text"><?= e(t('cache.hint')) ?></div>
    </div>
</section>
