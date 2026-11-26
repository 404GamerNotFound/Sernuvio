<?php
$dir = $data['directory'] ?? '/';
$parent = $dir === '/' ? null : dirname($dir);
?>
<?php if (isset($data['file'])): ?>
    <form class="card mb-3" method="post" action="<?= e($base) ?>/files">
        <?= csrf_field() ?>
        <input type="hidden" name="dir" value="<?= e($dir) ?>">
        <input type="hidden" name="file" value="<?= e($data['file']) ?>">
        <div class="card-body">
            <label for="game-file-contents" class="form-label font-monospace"><?= e($data['file']) ?></label>
            <textarea id="game-file-contents" name="contents" class="form-control font-monospace mb-3" rows="16" spellcheck="false"><?= e("\n" . $data['text']) ?></textarea>
            <button class="btn btn-primary" name="action" value="write"><?= e(t('games.save')) ?></button>
            <a class="btn sv-chip" href="<?= e($links('files', ['dir' => $dir])) ?>"><?= e(t('games.files')) ?></a>
        </div>
    </form>
<?php endif; ?>

<?php if (isset($data['files'])): ?>
    <section class="card mb-3">
        <div class="card-header bg-transparent d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0"><code><?= e($dir) ?></code></h2>
            <?php if ($parent !== null): ?>
                <a class="btn btn-sm sv-chip" href="<?= e($links('files', ['dir' => $parent])) ?>"><?= e(t('games.parent_folder')) ?></a>
            <?php endif; ?>
        </div>
        <?php if ($data['files'] === []): ?>
            <p class="card-body mb-0 text-secondary"><?= e(t('games.files_empty')) ?></p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th scope="col"><?= e(t('games.server_name')) ?></th><th scope="col"><?= e(t('games.file_size')) ?></th><th scope="col" class="text-end"><?= e(t('games.actions')) ?></th></tr></thead>
                    <tbody>
                        <?php foreach ($data['files'] as $entry): ?>
                            <?php
                            $name = (string) $entry['name'];
                            $path = rtrim($dir, '/') . '/' . $name;
                            $isFile = (bool) $entry['is_file'];
                            $isArchive = $isFile && preg_match('/\.(zip|tar|gz|bz2|xz|tgz|rar|7z)$/iD', $name) === 1;
                            ?>
                            <tr>
                                <td class="font-monospace">
                                    <?php if (!$isFile): ?>
                                        <a href="<?= e($links('files', ['dir' => $path])) ?>"><?= e($name) ?>/</a>
                                    <?php elseif ((int) $entry['size'] <= \Sernuvio\Core\GameOperations::TEXT_LIMIT): ?>
                                        <a href="<?= e($links('files', ['dir' => $dir, 'file' => $name])) ?>"><?= e($name) ?></a>
                                    <?php else: ?>
                                        <?= e($name) ?>
                                    <?php endif; ?>
                                </td>
                                <td class="text-secondary"><?= $isFile ? e(bytes_text((int) $entry['size'])) : '—' ?></td>
                                <td>
                                    <div class="d-flex flex-wrap justify-content-end gap-2">
                                        <?php if ($isFile): ?>
                                            <form method="post" action="<?= e($base) ?>/download">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="file" value="<?= e($path) ?>">
                                                <button class="btn btn-sm sv-chip"><?= e(t('games.download')) ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <details>
                                            <summary class="btn btn-sm sv-chip"><?= e(t('games.rename')) ?></summary>
                                            <form method="post" action="<?= e($base) ?>/files" class="input-group input-group-sm mt-2">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="dir" value="<?= e($dir) ?>">
                                                <input type="hidden" name="file" value="<?= e($name) ?>">
                                                <input class="form-control" aria-label="<?= e(t('games.new_file_name')) ?>" name="new_name" value="<?= e($name) ?>" maxlength="255" required>
                                                <button class="btn btn-primary" name="action" value="rename"><?= e(t('games.save')) ?></button>
                                            </form>
                                        </details>
                                        <?php if ($isArchive): ?>
                                            <form method="post" action="<?= e($base) ?>/files" data-sv-confirm="<?= e(t('games.confirm_unpack')) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="dir" value="<?= e($dir) ?>">
                                                <input type="hidden" name="file" value="<?= e($name) ?>">
                                                <button class="btn btn-sm sv-chip" name="action" value="unpack"><?= e(t('games.unpack')) ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post" action="<?= e($base) ?>/files" data-sv-confirm="<?= e(t('games.confirm_file_delete', ['name' => $name])) ?>">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="dir" value="<?= e($dir) ?>">
                                            <input type="hidden" name="file" value="<?= e($name) ?>">
                                            <button class="btn btn-sm btn-outline-danger" name="action" value="remove"><?= e(t('games.delete')) ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
    <div class="card">
        <div class="card-body d-flex flex-column gap-3">
            <form method="post" enctype="multipart/form-data" action="<?= e($base) ?>/files">
                <?= csrf_field() ?>
                <input type="hidden" name="dir" value="<?= e($dir) ?>">
                <label class="form-label" for="game-file-upload"><?= e(t('games.upload')) ?></label>
                <div class="input-group">
                    <input class="form-control" type="file" id="game-file-upload" name="upload" required>
                    <button class="btn btn-primary" name="action" value="upload"><?= e(t('games.upload')) ?></button>
                </div>
                <div class="form-text"><?= e(t('games.upload_hint')) ?></div>
            </form>
            <form method="post" action="<?= e($base) ?>/files">
                <?= csrf_field() ?>
                <input type="hidden" name="dir" value="<?= e($dir) ?>">
                <label class="form-label" for="game-folder-name"><?= e(t('games.new_folder')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="game-folder-name" name="file" maxlength="255" required>
                    <button class="btn sv-chip" name="action" value="mkdir"><?= e(t('games.new_folder')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
