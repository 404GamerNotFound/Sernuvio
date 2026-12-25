<?php
/**
 * Eine Sicherung durchblättern und Teile davon zurückholen.
 *
 * @var array<string, mixed> $website
 * @var array<string, mixed> $backup
 * @var string $dir
 * @var array{dirs: list<string>, files: list<string>} $listing
 * @var list<string> $databases
 * @var bool $busy
 */
$id = (int) $website['id'];
$base = '/websites/' . $id . '/backups/' . (int) $backup['id'];
$browse = static fn (string $ordner): string => $base . '/browse' . ($ordner === '' ? '' : '?dir=' . rawurlencode($ordner));
$teile = $dir === '' ? [] : explode('/', $dir);
$pfad = static fn (string $name): string => $dir === '' ? $name : $dir . '/' . $name;
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('backup.browse_title')) ?></h1>
        <p class="text-secondary mb-0 sv-mono small text-break"><?= e((string) $backup['filename']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= $id ?>#sv-backups"><?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span></a>
</div>

<p class="text-secondary small"><?= e(t('backup.browse_intro')) ?></p>

<form method="post" action="<?= e($base) ?>/restore-selected" data-sv-confirm="<?= e(t('backup.restore_selected_confirm')) ?>">
    <?= csrf_field() ?>
    <div class="row g-3">
        <div class="col-12 col-xl-8">
            <section class="card">
                <div class="card-header bg-transparent small">
                    <a href="<?= e($browse('')) ?>"><?= icon('files') ?> <?= e(t('backup.browse_root')) ?></a>
                    <?php $bisher = ''; foreach ($teile as $teil): $bisher = $bisher === '' ? $teil : $bisher . '/' . $teil; ?>
                        <span class="text-secondary">/</span> <a href="<?= e($browse($bisher)) ?>"><?= e($teil) ?></a>
                    <?php endforeach; ?>
                </div>
                <?php if ($listing['dirs'] === [] && $listing['files'] === []): ?>
                    <div class="card-body small text-secondary"><?= e(t('backup.browse_empty')) ?></div>
                <?php else: ?>
                    <ul class="list-group list-group-flush">
                        <?php foreach ($listing['dirs'] as $name): ?>
                            <li class="list-group-item d-flex align-items-center gap-2">
                                <input class="form-check-input mt-0" type="checkbox" name="paths[]" value="<?= e($pfad($name) . '/') ?>"
                                       aria-label="<?= e($name) ?>">
                                <?= icon('folder', 'text-secondary') ?>
                                <a class="text-break" href="<?= e($browse($pfad($name))) ?>"><?= e($name) ?>/</a>
                            </li>
                        <?php endforeach; ?>
                        <?php foreach ($listing['files'] as $name): ?>
                            <li class="list-group-item d-flex align-items-center gap-2">
                                <input class="form-check-input mt-0" type="checkbox" name="paths[]" value="<?= e($pfad($name)) ?>"
                                       aria-label="<?= e($name) ?>">
                                <?= icon('file', 'text-secondary') ?>
                                <span class="text-break"><?= e($name) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        </div>
        <div class="col-12 col-xl-4">
            <section class="card mb-3">
                <div class="card-header bg-transparent fw-medium"><?= e(t('backup.scope_databases')) ?></div>
                <div class="card-body small">
                    <?php if ($databases === []): ?>
                        <span class="text-secondary"><?= e(t('backup.browse_no_databases')) ?></span>
                    <?php else: ?>
                        <?php foreach ($databases as $i => $db): ?>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="dbs[]" value="<?= e($db) ?>" id="sv-bdb-<?= (int) $i ?>">
                                <label class="form-check-label sv-mono" for="sv-bdb-<?= (int) $i ?>"><?= e($db) ?></label>
                            </div>
                        <?php endforeach; ?>
                        <div class="form-text"><?= e(t('backup.browse_db_hint')) ?></div>
                    <?php endif; ?>
                </div>
            </section>
            <button type="submit" class="btn btn-warning w-100" <?= $busy ? 'disabled' : '' ?>>
                <?= icon('refresh') ?> <?= e(t('backup.restore_selected')) ?>
            </button>
            <p class="form-text"><?= e(t('backup.restore_selected_hint')) ?></p>
        </div>
    </div>
</form>
