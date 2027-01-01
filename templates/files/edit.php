<?php
/**
 * @var array<string, mixed> $website
 * @var string $path
 * @var string $parent
 * @var string $content
 * @var bool $writable
 * @var bool $canRepair
 */
$id = (int) $website['id'];
$back = '/websites/' . $id . '/files' . ($parent === '' ? '' : '?path=' . rawurlencode($parent));
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="min-w-0">
        <h1 class="h4 mb-1 sv-mono text-break"><?= e(basename($path)) ?></h1>
        <p class="text-secondary mb-0 sv-mono small text-break"><?= e($path) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($back) ?>">
            <?= icon('back') ?><span><?= e(t('files.title')) ?></span>
        </a>
        <a class="btn sv-chip d-inline-flex align-items-center gap-2"
           href="/websites/<?= $id ?>/files/download?path=<?= rawurlencode($path) ?>">
            <?= icon('download') ?><span><?= e(t('files.download')) ?></span>
        </a>
    </div>
</div>

<?php if (!$writable): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('files.file_readonly')) ?>
            <?php if ($canRepair): ?>
                <form method="post" action="/websites/<?= $id ?>/files/repair" class="mt-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <input type="hidden" name="file" value="1">
                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('files.repair')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="card">
    <form method="post" action="/websites/<?= $id ?>/files/save">
        <?= csrf_field() ?>
        <input type="hidden" name="path" value="<?= e($path) ?>">
        <div class="card-body">
            <label for="content" class="form-label visually-hidden"><?= e(t('files.content')) ?></label>
            <textarea class="form-control sv-mono" id="content" name="content" rows="24"
                      spellcheck="false" <?= $writable ? '' : 'readonly' ?>><?= e($content) ?></textarea>
        </div>
        <?php if ($writable): ?>
            <div class="card-footer bg-transparent">
                <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
            </div>
        <?php endif; ?>
    </form>
</div>
