<?php
/** @var int $websiteId */
/** @var array|null $registered */
/** @var list<array{name: string, path: string, size: int, updated: int}> $databases */
/** @var bool $available */
/** @var bool $localStorageAllowed */
?>
<section class="card mb-3" aria-labelledby="sqlite-heading">
    <div class="card-header bg-transparent fw-medium" id="sqlite-heading"><?= e(t('sqlite.heading')) ?></div>

    <?php if ($databases !== [] || $registered !== null): ?>
        <ul class="list-group list-group-flush">
            <?php if ($registered !== null): ?>
                <li class="list-group-item p-3">
                    <div class="fw-medium"><?= e(t($registered['mirror'] ? 'sqlite.mirror' : 'sqlite.primary')) ?></div>
                    <code class="text-break"><?= e($registered['path']) ?></code>
                    <?php if ($registered['size'] !== false && $registered['updated'] !== false): ?>
                        <div class="small text-body-secondary"><?= e(bytes_text($registered['size'])) ?> · <?= e(date('Y-m-d H:i', $registered['updated'])) ?></div>
                    <?php else: ?>
                        <div class="small text-warning-emphasis"><?= e(t('sqlite.missing')) ?></div>
                    <?php endif; ?>
                </li>
            <?php endif; ?>
            <?php foreach ($databases as $database): ?>
                <li class="list-group-item d-flex align-items-start justify-content-between gap-3 flex-wrap p-3">
                    <div class="min-w-0">
                        <div class="fw-medium"><?= e($database['name']) ?></div>
                        <code class="text-break"><?= e($database['path']) ?></code>
                        <div class="small text-body-secondary"><?= e(bytes_text($database['size'])) ?> · <?= e(date('Y-m-d H:i', $database['updated'])) ?></div>
                    </div>
                    <button class="btn btn-sm sv-chip" type="button" data-sv-copy="<?= e($database['path']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('sqlite.copy_path')) ?></button>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <div class="card-body">
        <?php if ($available && $localStorageAllowed): ?>
            <form method="post" action="/websites/<?= $websiteId ?>/sqlite-databases" class="row g-3 align-items-end">
                <?= csrf_field() ?>
                <div class="col-12 col-md-8">
                    <label for="sqlite-name" class="form-label"><?= e(t('db.name')) ?></label>
                    <div class="input-group">
                        <input type="text" class="form-control sv-mono" id="sqlite-name" name="name"
                               maxlength="63" pattern="[a-zA-Z0-9][a-zA-Z0-9_\-]{0,62}" required
                               aria-describedby="sqlite-storage-hint sqlite-name-hint">
                        <span class="input-group-text">.sqlite</span>
                    </div>
                    <div class="form-text" id="sqlite-name-hint"><?= e(t('sqlite.name_invalid')) ?></div>
                </div>
                <div class="col-12 col-md-4">
                    <button type="submit" class="btn btn-primary w-100"><?= e(t('sqlite.create')) ?></button>
                </div>
            </form>
            <p class="form-text mb-0 mt-2" id="sqlite-storage-hint"><?= e(t('sqlite.storage_hint')) ?></p>
            <?php if ($databases !== []): ?>
                <p class="form-text mb-0"><?= e(t('sqlite.connect_hint')) ?></p>
            <?php endif; ?>
        <?php else: ?>
            <p class="small text-body-secondary mb-0"><?= e(t($localStorageAllowed ? 'sqlite.unavailable' : 'sqlite.local_only')) ?></p>
        <?php endif; ?>
    </div>
</section>
