<?php
$id = (int) $website['id'];
$url = '/websites/' . $id;
$filesUrl = $url . '?tab=files';
?>
<?php if ($filesAvailable): ?>
    <section class="card mb-3" aria-labelledby="hosting-files">
        <div class="card-header bg-transparent">
            <h2 class="h5 mb-0" id="hosting-files"><?= e(t('files.title')) ?></h2>
        </div>
        <div class="card-body">
            <?php if ($error !== null): ?>
                <p class="alert alert-warning"><?= e($error) ?></p>
            <?php endif; ?>
            <div class="d-flex gap-3 align-items-center mb-3">
                <?php if ($path !== ''): ?>
                    <a class="btn btn-sm sv-chip" href="<?= e($filesUrl . '&path=' . rawurlencode((string) $parent)) ?>"><?= icon('back') ?> <?= e(t('hosting.parent')) ?></a>
                <?php endif; ?>
                <code>/<?= e($path) ?></code>
            </div>
            <?php if ($cmsBusy): ?>
                <p class="form-text"><?= e(t('hosting.cms_busy')) ?></p>
            <?php endif; ?>
            <?php if (!$cmsBusy && is_string($contents)): ?>
                <form method="post" action="<?= e($url . '/hosting/files') ?>" class="mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="operation" value="save">
                    <input type="hidden" name="folder" value="<?= e($path) ?>">
                    <input type="hidden" name="path" value="<?= e($edit) ?>">
                    <label class="form-label" for="hosting-editor"><?= e(basename($edit)) ?></label>
                    <textarea class="form-control sv-mono mb-2" name="contents" id="hosting-editor" rows="10"><?= e($contents) ?></textarea>
                    <button class="btn btn-primary" type="submit"><?= e(t('common.save')) ?></button>
                </form>
            <?php endif; ?>
            <ul class="list-group mb-3">
                <?php foreach ($entries as $entry): ?>
                    <?php $relative = (string) $entry['path']; ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <?php if ($entry['is_dir'] && !$entry['outside']): ?>
                            <a href="<?= e($filesUrl . '&path=' . rawurlencode($relative)) ?>"><?= e($entry['name']) ?></a>
                        <?php else: ?>
                            <span class="text-break"><?= e($entry['name']) ?></span>
                        <?php endif; ?>
                        <?php if (!$entry['outside']): ?>
                            <div class="d-flex gap-2 flex-wrap">
                                <?php if (!$entry['is_dir']): ?>
                                    <a class="btn btn-sm sv-chip" href="<?= e($url . '/hosting/download?path=' . rawurlencode($relative)) ?>"><?= e(t('hosting.download')) ?></a>
                                    <?php if (!$entry['managed'] && !$cmsBusy): ?>
                                        <a class="btn btn-sm sv-chip" href="<?= e($filesUrl . '&path=' . rawurlencode($path) . '&edit=' . rawurlencode($relative)) ?>"><?= e(t('hosting.edit')) ?></a>
                                    <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($entry['is_dir']): ?>
                                    <a class="btn btn-sm sv-chip" href="<?= e($url . '/hosting/download?zip=1&path=' . rawurlencode($relative)) ?>"><?= e(t('zip.download')) ?></a>
                                <?php elseif (!$cmsBusy && str_ends_with(strtolower((string) $entry['name']), '.zip')): ?>
                                    <details>
                                        <summary class="btn btn-sm sv-chip"><?= e(t('zip.extract')) ?></summary>
                                        <form method="post" action="<?= e($url . '/hosting/files') ?>" class="mt-2">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="operation" value="unzip">
                                            <input type="hidden" name="folder" value="<?= e($path) ?>">
                                            <input type="hidden" name="path" value="<?= e($relative) ?>">
                                            <label class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="replace" value="1"> <?= e(t('zip.replace')) ?></label>
                                            <button class="btn btn-sm btn-primary" type="submit"><?= e(t('zip.extract')) ?></button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                                <?php if (!$entry['managed'] && !$cmsBusy): ?>
                                    <details>
                                        <summary class="btn btn-sm sv-chip"><?= e(t('hosting.rename')) ?></summary>
                                        <form method="post" action="<?= e($url . '/hosting/files') ?>" class="input-group input-group-sm mt-2">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="operation" value="rename">
                                            <input type="hidden" name="folder" value="<?= e($path) ?>">
                                            <input type="hidden" name="path" value="<?= e($relative) ?>">
                                            <input class="form-control" name="name" required
                                                   value="<?= e($entry['name']) ?>" aria-label="<?= e(t('hosting.file_name')) ?>">
                                            <button class="btn btn-primary" type="submit"><?= e(t('common.save')) ?></button>
                                        </form>
                                    </details>
                                    <form method="post" action="<?= e($url . '/hosting/files') ?>"
                                          data-sv-confirm="<?= e(t('hosting.confirm_delete')) ?>">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="operation" value="delete">
                                        <input type="hidden" name="folder" value="<?= e($path) ?>">
                                        <input type="hidden" name="path" value="<?= e($relative) ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('common.delete')) ?></button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($error === null && !$cmsBusy): ?>
                <form method="post" action="<?= e($url . '/hosting/files') ?>" enctype="multipart/form-data" class="mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="operation" value="upload">
                    <input type="hidden" name="folder" value="<?= e($path) ?>">
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <label class="form-label" for="hosting-upload"><?= e(t('hosting.upload')) ?> (8 MB)</label>
                    <div class="input-group">
                        <input type="file" class="form-control" id="hosting-upload" name="upload" required>
                        <button class="btn btn-primary"><?= e(t('hosting.upload')) ?></button>
                    </div>
                </form>
                <form method="post" action="<?= e($url . '/hosting/files') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="folder" value="<?= e($path) ?>">
                    <input type="hidden" name="path" value="<?= e($path) ?>">
                    <label class="form-label" for="hosting-file-name"><?= e(t('hosting.file_name')) ?></label>
                    <div class="input-group">
                        <input class="form-control" id="hosting-file-name" name="name" required>
                        <button class="btn sv-chip" name="operation" value="create-file"><?= e(t('hosting.new_file')) ?></button>
                        <button class="btn sv-chip" name="operation" value="create-directory"><?= e(t('hosting.new_directory')) ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </section>
<?php else: ?>
    <p class="alert alert-warning"><?= e(t('hosting.unavailable')) ?></p>
<?php endif; ?>
