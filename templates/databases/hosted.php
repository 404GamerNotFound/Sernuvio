<?php
$action = '/websites/' . (int) $website['id'] . '/hosting/databases';
$locked = $cmsBusy && $website['status'] === 'active';
?>
<section class="card" aria-labelledby="hosted-databases">
    <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h2 class="h6 mb-0" id="hosted-databases"><?= e(t('db.heading')) ?></h2>
        <?php if (!$locked && ($database['mysql'] || $database['sqlite'])): ?>
            <button class="btn btn-sm btn-primary" type="button" data-bs-toggle="collapse"
                    data-bs-target="#hosted-database-create" aria-expanded="false" aria-controls="hosted-database-create">
                <?= icon('add') ?> <?= e(t('db.add')) ?>
            </button>
        <?php endif; ?>
    </div>
    <?php if ($databaseError !== null || $locked): ?>
        <div class="card-body">
            <p class="text-body-secondary mb-0"><?= e($databaseError ?? t('cms.working')) ?></p>
        </div>
    <?php endif; ?>

    <?php if (!$locked && ($database['mysql'] || $database['sqlite'])): ?>
        <form method="post" action="<?= e($action) ?>" class="collapse border-bottom" id="hosted-database-create">
            <?= csrf_field() ?>
            <input type="hidden" name="operation" value="create">
            <div class="card-body row g-3 align-items-end">
                <div class="col-sm-4">
                    <label class="form-label" for="hosted-db-kind"><?= e(t('db.kind')) ?></label>
                    <select class="form-select" id="hosted-db-kind" name="kind" required>
                        <?php if ($database['mysql']): ?>
                            <option value="mysql"><?= e(t('db.kind_mysql')) ?></option>
                        <?php endif; ?>
                        <?php if ($database['sqlite']): ?>
                            <option value="sqlite"><?= e(t('db.kind_sqlite')) ?></option>
                        <?php endif; ?>
                    </select>
                </div>
                <div class="col-sm-5">
                    <label class="form-label" for="hosted-db-name"><?= e(t('db.name')) ?></label>
                    <input class="form-control sv-mono" id="hosted-db-name" name="name" maxlength="63"
                           aria-describedby="hosted-db-name-hint" required>
                </div>
                <div class="col-sm-3">
                    <button class="btn btn-primary w-100" type="submit"><?= e(t('db.create_button')) ?></button>
                </div>
                <div class="col-12 form-text" id="hosted-db-name-hint"><?= e(t('hosting.database_name_invalid')) ?></div>
            </div>
        </form>
    <?php endif; ?>

    <?php if ($databaseError === null && $database['entries'] === [] && !$locked): ?>
        <div class="card-body text-body-secondary">
            <?= e(t($database['mysql'] || $database['sqlite'] ? 'hosting.databases_empty' : 'db.unavailable')) ?>
        </div>
    <?php endif; ?>

    <?php foreach ($database['entries'] as $entry): ?>
        <?php $pending = $entry['pending'] ?? false; ?>
        <details class="border-top px-3 py-2">
            <summary class="py-1">
                <code><?= e($entry['name']) ?></code>
                <span class="badge text-bg-light border ms-2"><?= e(t($entry['kind'] === 'mysql' ? 'db.kind_mysql' : 'db.kind_sqlite')) ?></span>
                <?php if ($pending): ?>
                    <span class="badge text-bg-warning ms-2"><?= e(t('hosting.database_pending')) ?></span>
                <?php endif; ?>
            </summary>
            <div class="d-flex flex-wrap gap-2 pt-2 pb-1 align-items-center">
                <?php if ($pending && !$locked): ?>
                    <form action="<?= e($action) ?>" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="operation" value="create">
                        <input type="hidden" name="kind" value="<?= e($entry['kind']) ?>">
                        <input type="hidden" name="name" value="<?= e($entry['name']) ?>">
                        <button class="btn btn-sm sv-chip"><?= e(t('hosting.retry')) ?></button>
                    </form>
                <?php elseif (!$pending && $entry['kind'] === 'mysql'): ?>
                    <code><?= e($entry['resource']) ?></code>
                    <form action="<?= e($action) ?>" method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="operation" value="connection">
                        <input type="hidden" name="name" value="<?= e($entry['resource']) ?>">
                        <button class="btn btn-sm sv-chip"><?= e(t('db.connection_info')) ?></button>
                    </form>
                <?php elseif (isset($entry['path'])): ?>
                    <code class="text-break"><?= e($entry['path']) ?></code>
                    <button type="button" class="btn btn-sm sv-chip" data-sv-copy="<?= e($entry['path']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('sqlite.copy_path')) ?></button>
                <?php endif; ?>
            </div>
            <?php if (!$locked): ?>
                <details class="mt-2">
                    <summary class="text-danger-emphasis"><?= e(t('common.delete')) ?></summary>
                    <form action="<?= e($action) ?>" method="post" class="my-2">
                        <?= csrf_field() ?>
                        <input type="hidden" name="operation" value="remove">
                        <input type="hidden" name="kind" value="<?= e($entry['kind']) ?>">
                        <input type="hidden" name="name" value="<?= e($entry['name']) ?>">
                        <input type="hidden" name="resource" value="<?= e($entry['resource']) ?>">
                        <?php $confirmId = 'hosted-db-delete-' . hash('sha256', $entry['kind'] . ':' . $entry['resource']); ?>
                        <p class="small"><?= e(t($entry['kind'] === 'sqlite' ? 'hosting.sqlite_archive' : 'db.delete_confirm',
                            ['name' => $entry['name']])) ?></p>
                        <label class="form-label" for="<?= e($confirmId) ?>"><?= e(t('db.delete_typed', ['name' => $entry['name']])) ?></label>
                        <div class="input-group">
                            <input class="form-control sv-mono" id="<?= e($confirmId) ?>" name="confirm" autocomplete="off" required>
                            <button class="btn btn-outline-danger"><?= e(t('common.delete')) ?></button>
                        </div>
                    </form>
                </details>
            <?php endif; ?>
        </details>
    <?php endforeach; ?>
</section>
