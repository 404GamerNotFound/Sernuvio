<?php
/** PostgreSQL einer Webseite. @var array{rows: list<array<string, mixed>>, website: int} $pg */
?>
<section class="card mt-4" id="sv-postgres">
    <div class="card-header bg-transparent fw-medium">PostgreSQL</div>
    <ul class="list-group list-group-flush">
        <?php foreach ($pg['rows'] as $db): $pfad = '/postgres/' . (int) $db['id']; ?>
            <li class="list-group-item">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="me-auto min-w-0"><span class="sv-mono text-break"><?= e((string) $db['name']) ?></span>
                        <?php if ($db['size'] !== null): ?><span class="small text-secondary ms-2"><?= e(bytes_text((int) $db['size'])) ?></span><?php endif; ?></span>
                    <form method="post" action="<?= e($pfad) ?>/connection"><?= csrf_field() ?><button type="submit" class="btn btn-sm sv-chip"><?= e(t('db.connection_info')) ?></button></form>
                    <a class="btn btn-sm sv-chip" href="<?= e($pfad) ?>/export"><?= e(t('db.export')) ?></a>
                </div>
                <details class="mt-2"><summary class="small"><?= e(t('pg.more')) ?></summary>
                    <div class="d-grid gap-3 mt-2" style="max-width: 36rem">
                        <form method="post" action="<?= e($pfad) ?>/import" enctype="multipart/form-data" data-sv-confirm="<?= e(t('db.import_confirm')) ?>"><?= csrf_field() ?>
                            <label class="form-label small" for="pg-dump-<?= (int) $db['id'] ?>"><?= e(t('db.import_title')) ?></label>
                            <div class="input-group input-group-sm"><input type="file" class="form-control" id="pg-dump-<?= (int) $db['id'] ?>" name="dump" accept=".sql" required>
                                <button type="submit" class="btn btn-outline-primary"><?= e(t('pg.import')) ?></button></div>
                            <div class="form-text"><?= e(t('pg.import_hint')) ?></div>
                        </form>
                        <form method="post" action="<?= e($pfad) ?>/password" data-sv-confirm="<?= e(t('db.password_confirm')) ?>"><?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm sv-chip"><?= e(t('db.new_password')) ?></button></form>
                        <form method="post" action="<?= e($pfad) ?>/delete"><?= csrf_field() ?>
                            <label class="form-label small" for="pg-del-<?= (int) $db['id'] ?>"><?= e(t('db.delete_typed', ['name' => (string) $db['name']])) ?></label>
                            <div class="input-group input-group-sm"><input class="form-control sv-mono" id="pg-del-<?= (int) $db['id'] ?>" name="confirm" required autocomplete="off">
                                <button type="submit" class="btn btn-outline-danger"><?= e(t('db.delete_title')) ?></button></div>
                        </form>
                    </div>
                </details>
            </li>
        <?php endforeach; ?>
    </ul>
    <form method="post" action="/websites/<?= (int) $pg['website'] ?>/postgres" class="card-body"><?= csrf_field() ?>
        <label class="form-label small" for="pg-name"><?= e(t('db.name')) ?></label>
        <div class="input-group" style="max-width: 28rem">
            <span class="input-group-text sv-mono"><?= e(\Sernuvio\Core\Postgres::PREFIX) ?></span>
            <input class="form-control sv-mono" id="pg-name" name="name" pattern="[a-z][a-z0-9_]{1,24}" required>
            <button type="submit" class="btn btn-primary"><?= e(t('db.create_button')) ?></button>
        </div>
        <div class="form-text"><?= e(t('pg.create_hint')) ?></div>
    </form>
</section>
