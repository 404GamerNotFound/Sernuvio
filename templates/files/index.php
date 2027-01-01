<?php
/**
 * @var array<string, mixed> $website
 * @var string $path
 * @var string|null $parent
 * @var list<array{label: string, path: string}> $crumbs
 * @var list<array<string, mixed>> $entries
 * @var string|null $error
 * @var string $root
 * @var bool $rootWritable der gezeigte Ordner
 * @var bool $canRepair
 * @var int $maxUpload
 */
use Sernuvio\Core\SiteArchive;

$id = (int) $website['id'];
$base = '/websites/' . $id . '/files';
$link = static fn (string $p): string => $p === '' ? $base : $base . '?path=' . rawurlencode($p);

$size = static function (?int $bytes): string {
    if ($bytes === null) {
        return '';
    }
    $units = ['B', 'KB', 'MB', 'GB'];
    $index = 0;
    $value = (float) $bytes;
    while ($value >= 1024 && $index < count($units) - 1) {
        $value /= 1024;
        $index++;
    }

    return number_format($value, $index === 0 ? 0 : 1, ',', '.') . ' ' . $units[$index];
};
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="min-w-0">
        <h1 class="h3 mb-1"><?= e(t('files.title')) ?></h1>
        <p class="text-secondary mb-0 sv-mono text-break"><?= e($root) ?></p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/websites/<?= $id ?>">
        <?= icon('back') ?><span><?= e($website['name']) ?></span>
    </a>
</div>

<?php if (!$rootWritable): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('files.readonly')) ?>
            <?php if ($canRepair): ?>
                <form method="post" action="/websites/<?= $id ?>/files/repair" class="mt-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('files.repair')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($error !== null): ?>
    <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e($error) ?></div>
    </div>
<?php endif; ?>

<!-- Pfad und Werkzeuge -->
<div class="card mb-3">
    <div class="card-body d-flex flex-wrap align-items-center gap-2">
        <nav aria-label="<?= e(t('files.path')) ?>" class="flex-grow-1 min-w-0">
            <ol class="breadcrumb mb-0">
                <li class="breadcrumb-item<?= $crumbs === [] ? ' active' : '' ?>">
                    <?php if ($crumbs === []): ?>
                        <?= icon('folder') ?> <?= e(t('files.root')) ?>
                    <?php else: ?>
                        <a href="<?= e($link('')) ?>"><?= icon('folder') ?> <?= e(t('files.root')) ?></a>
                    <?php endif; ?>
                </li>
                <?php foreach ($crumbs as $index => $crumb): ?>
                    <?php $isLast = $index === count($crumbs) - 1; ?>
                    <li class="breadcrumb-item<?= $isLast ? ' active' : '' ?>">
                        <?php if ($isLast): ?>
                            <?= e($crumb['label']) ?>
                        <?php else: ?>
                            <a href="<?= e($link($crumb['path'])) ?>"><?= e($crumb['label']) ?></a>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </nav>

        <?php if ($rootWritable): ?>
            <button type="button" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                    data-bs-toggle="modal" data-bs-target="#svNewEntry">
                <?= icon('add') ?><span><?= e(t('files.new')) ?></span>
            </button>
            <button type="button" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1"
                    data-bs-toggle="collapse" data-bs-target="#svUpload">
                <?= icon('upload') ?><span><?= e(t('files.upload')) ?></span>
            </button>
        <?php endif; ?>
    </div>

    <?php if ($rootWritable): ?>
        <div class="collapse" id="svUpload">
            <div class="card-body border-top">
                <form method="post" action="/websites/<?= $id ?>/files/upload" enctype="multipart/form-data"
                      class="d-flex flex-wrap align-items-end gap-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <div class="flex-grow-1" style="min-width: 16rem">
                        <label for="sv-files" class="form-label"><?= e(t('files.choose')) ?></label>
                        <input class="form-control" type="file" id="sv-files" name="files[]" multiple required>
                        <div class="form-text"><?= e(t('files.max_upload', ['size' => $size($maxUpload)])) ?></div>
                    </div>
                    <button type="submit" class="btn btn-primary"><?= e(t('files.upload')) ?></button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Inhalt -->
<div class="card">
    <?php if ($entries === [] && $parent === null): ?>
        <div class="sv-empty">
            <?= icon('files', 'mb-2') ?>
            <p class="mb-0"><?= e(t('files.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('files.name')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('files.size')) ?></th>
                        <th scope="col"><?= e(t('files.modified')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if ($parent !== null): ?>
                    <tr>
                        <td colspan="4">
                            <a class="text-decoration-none d-inline-flex align-items-center gap-2"
                               href="<?= e($link($parent)) ?>">
                                <?= icon('back') ?><span><?= e(t('files.up')) ?></span>
                            </a>
                        </td>
                    </tr>
                <?php endif; ?>

                <?php foreach ($entries as $entry): ?>
                    <tr>
                        <td>
                            <span class="d-inline-flex align-items-center gap-2">
                                <span class="<?= $entry['is_dir'] ? 'text-primary' : 'text-secondary' ?>">
                                    <?= icon($entry['is_dir'] ? 'folder' : 'file') ?>
                                </span>
                                <?php if ($entry['outside']): ?>
                                    <span class="sv-mono"><?= e($entry['name']) ?></span>
                                    <span class="badge text-bg-danger"><?= e(t('files.outside')) ?></span>
                                <?php elseif ($entry['is_dir']): ?>
                                    <a class="sv-mono text-decoration-none" href="<?= e($link((string) $entry['path'])) ?>">
                                        <?= e($entry['name']) ?>
                                    </a>
                                <?php else: ?>
                                    <span class="sv-mono"><?= e($entry['name']) ?></span>
                                <?php endif; ?>
                                <?php if ($entry['is_link'] && !$entry['outside']): ?>
                                    <span class="badge text-bg-light border"><?= e(t('files.symlink')) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($entry['managed'])): ?>
                                    <span class="badge text-bg-light border"><?= e(t('files.managed')) ?></span>
                                <?php endif; ?>
                            </span>
                        </td>
                        <td class="text-end text-secondary small"><?= e($size($entry['size'])) ?></td>
                        <td class="text-secondary small"><?= e(date('Y-m-d H:i', (int) $entry['modified'])) ?></td>
                        <td class="text-end">
                            <?php if (!$entry['outside']): ?>
                            <div class="d-inline-flex gap-1">
                                <?php if (!$entry['is_dir']): ?>
                                    <?php if (empty($entry['managed'])): ?>
                                    <a class="btn btn-sm sv-chip" title="<?= e(t('files.edit')) ?>"
                                       href="/websites/<?= $id ?>/files/edit?path=<?= rawurlencode((string) $entry['path']) ?>">
                                        <?= icon('edit') ?>
                                    </a>
                                    <?php endif; ?>
                                    <a class="btn btn-sm sv-chip" title="<?= e(t('files.download')) ?>"
                                       href="/websites/<?= $id ?>/files/download?path=<?= rawurlencode((string) $entry['path']) ?>">
                                        <?= icon('download') ?>
                                    </a>
                                <?php endif; ?>
                                <?php if ($entry['is_dir']): ?>
                                    <a class="btn btn-sm sv-chip" title="<?= e(t('zip.download')) ?>"
                                       href="/websites/<?= $id ?>/files/zip?path=<?= rawurlencode((string) $entry['path']) ?>"><?= icon('download') ?></a>
                                <?php elseif ($rootWritable && str_ends_with(strtolower((string) $entry['name']), '.zip') && SiteArchive::canExtract()): ?>
                                    <button type="button" class="btn btn-sm sv-chip" data-bs-toggle="modal" data-bs-target="#svUnzip"
                                            data-sv-path="<?= e($entry['path']) ?>" data-sv-name="<?= e($entry['name']) ?>"><?= e(t('zip.extract')) ?></button>
                                <?php endif; ?>
                                <?php if ($rootWritable && empty($entry['managed'])): ?>
                                    <button type="button" class="btn btn-sm sv-chip" title="<?= e(t('files.rename')) ?>"
                                            data-bs-toggle="modal" data-bs-target="#svRename"
                                            data-sv-path="<?= e($entry['path']) ?>" data-sv-name="<?= e($entry['name']) ?>">
                                        <?= icon('copy') ?>
                                    </button>
                                    <form method="post" action="/websites/<?= $id ?>/files/delete"
                                          data-sv-confirm="<?= e(t('files.delete_confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="path" value="<?= e($entry['path']) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                                title="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php if ($entries !== []): ?>
    <p class="mt-3 mb-0"><a class="btn btn-sm sv-chip" href="/websites/<?= $id ?>/files/zip?path=<?= rawurlencode($path) ?>"><?= icon('download') ?> <?= e(t('zip.download_folder')) ?></a></p>
<?php endif; ?>

<?php if ($rootWritable): ?>
<!-- Neuer Eintrag -->
<div class="modal fade" id="svNewEntry" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/websites/<?= $id ?>/files/create">
            <?= csrf_field() ?>
            <input type="hidden" name="path" value="<?= e($path) ?>">
            <div class="modal-header">
                <h2 class="modal-title h5"><?= e(t('files.new')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="new-name" class="form-label"><?= e(t('files.name')) ?></label>
                    <input type="text" class="form-control sv-mono" id="new-name" name="name" required>
                </div>
                <div class="d-flex gap-3">
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="kind" value="dir" id="kind-dir" checked>
                        <label class="form-check-label" for="kind-dir"><?= e(t('files.folder')) ?></label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="kind" value="file" id="kind-file">
                        <label class="form-check-label" for="kind-file"><?= e(t('files.file')) ?></label>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(t('files.create')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Entpacken -->
<div class="modal fade" id="svUnzip" tabindex="-1" aria-hidden="true" data-sv-rename>
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/websites/<?= $id ?>/files/unzip">
            <?= csrf_field() ?>
            <input type="hidden" name="path" value="" data-sv-rename-path>
            <div class="modal-header">
                <h2 class="modal-title h5"><?= e(t('zip.extract')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <input type="text" class="form-control-plaintext sv-mono pt-0" readonly data-sv-rename-name aria-label="<?= e(t('files.name')) ?>">
                <p class="small text-secondary"><?= e(t('zip.extract_hint')) ?></p>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="replace" value="1" id="unzip-replace">
                    <label class="form-check-label" for="unzip-replace"><?= e(t('zip.replace')) ?></label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(t('zip.extract')) ?></button>
            </div>
        </form>
    </div>
</div>

<!-- Umbenennen -->
<div class="modal fade" id="svRename" tabindex="-1" aria-hidden="true" data-sv-rename>
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/websites/<?= $id ?>/files/rename">
            <?= csrf_field() ?>
            <input type="hidden" name="path" value="" data-sv-rename-path>
            <div class="modal-header">
                <h2 class="modal-title h5"><?= e(t('files.rename')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <label for="rename-name" class="form-label"><?= e(t('files.new_name')) ?></label>
                <input type="text" class="form-control sv-mono" id="rename-name" name="name" required data-sv-rename-name>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(t('files.rename')) ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
