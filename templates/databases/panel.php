<?php
use Sernuvio\Core\PhpMyAdmin;
use Sernuvio\Core\SqliteBrowser;

/**
 * Alle Datenbanken einer Webseite in einer Liste: MySQL und SQLite
 * nebeneinander, je eine Zeile, die sich aufklappen lässt.
 *
 * Vorher waren das drei Karten — zwei davon Formulare, zwischen denen der
 * eigentliche Inhalt stand. Angelegt wird jetzt über den Knopf in der
 * Kopfzeile, und was zu einer Datenbank gehört, steht in ihrer Zeile.
 *
 * @var int $websiteId
 * @var list<array<string, mixed>> $databases        MySQL, je Eintrag mit 'users'
 * @var array<string, mixed>|null $sqliteRegistered  die Bestandsdatenbank der Webseite
 * @var list<array{name: string, path: string, size: int, updated: int}> $sqliteManaged
 * @var bool $sqliteAvailable
 * @var bool $sqliteLocalAllowed
 * @var bool $mysqlEnabled
 * @var string|null $mysqlError
 * @var string $prefix
 * @var string $userHost
 */
$phpMyAdmin = PhpMyAdmin::available();
$sqliteBrowser = SqliteBrowser::available();
$anzahl = count($databases) + count($sqliteManaged) + ($sqliteRegistered === null ? 0 : 1);
$mysqlNeu = $mysqlEnabled && $mysqlError === null;
$sqliteNeu = $sqliteAvailable && $sqliteLocalAllowed;
// Umschalter nur, wenn es wirklich etwas zu wählen gibt. Steht nur eine Art
// zur Verfügung, bleibt das Formular ohne data-sv-case stehen — sonst würde
// der Umschalter in app.js mangels Auswahlfeld alles ausblenden.
$beideArten = $mysqlNeu && $sqliteNeu;
$kannAnlegen = $mysqlNeu || $sqliteNeu;
?>

<?php if ($mysqlError !== null): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div><?= e(t('db.unavailable')) ?></div>
            <code class="sv-mono d-block mt-1 small"><?= e($mysqlError) ?></code>
        </div>
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="fw-medium"><?= e(t('db.heading')) ?></span>
        <?php if ($kannAnlegen): ?>
            <button class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2" type="button"
                    data-bs-toggle="collapse" data-bs-target="#sv-db-neu"
                    aria-expanded="false" aria-controls="sv-db-neu">
                <?= icon('add') ?><?= e(t('db.add')) ?>
            </button>
        <?php endif; ?>
    </div>

    <?php if ($kannAnlegen): ?>
        <div class="collapse border-bottom" id="sv-db-neu">
            <div class="card-body bg-body-tertiary"<?= $beideArten ? ' data-sv-switch="db_kind"' : '' ?>>
                <?php if ($beideArten): ?>
                    <fieldset class="mb-3">
                        <legend class="form-label"><?= e(t('db.kind')) ?></legend>
                        <div class="btn-group" role="group">
                            <input type="radio" class="btn-check" name="db_kind" id="sv-kind-mysql" value="mysql" checked>
                            <label class="btn btn-sm sv-chip" for="sv-kind-mysql"><?= e(t('db.kind_mysql')) ?></label>
                            <input type="radio" class="btn-check" name="db_kind" id="sv-kind-sqlite" value="sqlite">
                            <label class="btn btn-sm sv-chip" for="sv-kind-sqlite"><?= e(t('db.kind_sqlite')) ?></label>
                        </div>
                    </fieldset>
                <?php endif; ?>

                <?php if ($mysqlNeu): ?>
                    <div<?= $beideArten ? ' data-sv-case="db_kind:mysql"' : '' ?>>
                        <form method="post" action="/websites/<?= (int) $websiteId ?>/databases" class="row g-3 align-items-start">
                            <?= csrf_field() ?>
                            <div class="col-12 col-md-5">
                                <label for="db-name" class="form-label"><?= e(t('db.name')) ?></label>
                                <div class="input-group">
                                    <span class="input-group-text sv-mono"><?= e($prefix) ?></span>
                                    <input type="text" class="form-control sv-mono" id="db-name" name="name"
                                           pattern="[a-z][a-z0-9_]{1,24}" required aria-describedby="db-name-hint">
                                </div>
                                <div class="form-text" id="db-name-hint"><?= e(t('db.name_hint')) ?></div>
                            </div>
                            <div class="col-12 col-md-5">
                                <label for="db-user" class="form-label"><?= e(t('db.user')) ?></label>
                                <div class="input-group">
                                    <span class="input-group-text sv-mono"><?= e($prefix) ?></span>
                                    <input type="text" class="form-control sv-mono" id="db-user" name="username"
                                           pattern="[a-z][a-z0-9_]{1,24}" aria-describedby="db-user-hint">
                                </div>
                                <div class="form-text" id="db-user-hint"><?= e(t('db.user_hint')) ?></div>
                            </div>
                            <div class="col-12 col-md-2">
                                <span class="form-label d-none d-md-block">&nbsp;</span>
                                <button type="submit" class="btn btn-primary w-100"><?= e(t('db.create_button')) ?></button>
                            </div>
                            <div class="col-12">
                                <span class="small text-secondary d-inline-flex align-items-center gap-1">
                                    <?= icon('shield') ?><?= e(t('db.grant_note', ['host' => $userHost])) ?>
                                </span>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>

                <?php if ($sqliteNeu): ?>
                    <div<?= $beideArten ? ' data-sv-case="db_kind:sqlite" hidden' : '' ?>>
                        <form method="post" action="/websites/<?= (int) $websiteId ?>/sqlite-databases" class="row g-3 align-items-start">
                            <?= csrf_field() ?>
                            <div class="col-12 col-md-10">
                                <label for="sqlite-name" class="form-label"><?= e(t('db.name')) ?></label>
                                <div class="input-group">
                                    <input type="text" class="form-control sv-mono" id="sqlite-name" name="name"
                                           maxlength="63" pattern="[a-zA-Z0-9][a-zA-Z0-9_\-]{0,62}" required
                                           aria-describedby="sqlite-name-hint">
                                    <span class="input-group-text">.sqlite</span>
                                </div>
                                <div class="form-text" id="sqlite-name-hint"><?= e(t('sqlite.name_invalid')) ?></div>
                            </div>
                            <div class="col-12 col-md-2">
                                <span class="form-label d-none d-md-block">&nbsp;</span>
                                <button type="submit" class="btn btn-primary w-100"><?= e(t('db.create_button')) ?></button>
                            </div>
                            <div class="col-12">
                                <span class="small text-secondary"><?= e(t('sqlite.storage_hint')) ?></span>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php elseif ($sqliteAvailable && !$sqliteLocalAllowed): ?>
        <div class="card-body border-bottom small text-secondary"><?= e(t('sqlite.local_only')) ?></div>
    <?php endif; ?>

    <?php if ($anzahl === 0): ?>
        <div class="sv-empty">
            <?= icon('database', 'mb-2') ?>
            <p class="mb-0"><?= e(t('db.empty_all')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($databases as $database): ?>
                <?php
                $id = (int) $database['id'];
                $name = (string) $database['name'];
                $benutzer = $database['users'];
                $phpMyAdminBereit = $phpMyAdmin && $mysqlError === null && $database['exists'] && $benutzer !== [];
                $merkmale = [];
                if ($database['size'] !== null) {
                    $merkmale[] = (string) $database['size_text'];
                }
                if ((int) $database['tables'] > 0) {
                    $merkmale[] = t('db.tables', ['count' => (int) $database['tables']]);
                }
                if ((string) $database['charset'] !== '') {
                    $merkmale[] = (string) $database['charset'];
                }
                $merkmale[] = $benutzer === []
                    ? t('db.no_users')
                    : t('db.users_count', ['count' => count($benutzer)]);
                ?>
                <details class="list-group-item p-0">
                    <summary class="sv-row d-flex flex-wrap align-items-center gap-2 p-3">
                        <?= icon('chevron', 'sv-row-arrow text-secondary flex-shrink-0') ?>
                        <span class="sv-mono fw-medium"><?= e($name) ?></span>
                        <span class="badge text-bg-primary-subtle text-primary-emphasis">MySQL</span>
                        <?php if (!$database['exists']): ?>
                            <span class="badge text-bg-danger"><?= e(t('db.missing_on_server')) ?></span>
                        <?php endif; ?>
                        <span class="small text-secondary flex-grow-1"><?= e(implode(' · ', $merkmale)) ?></span>
                        <span class="d-flex gap-2 ms-auto" data-sv-stop>
                            <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1" href="/databases/<?= $id ?>/export"><?= icon('download') ?><?= e(t('db.export')) ?></a>
                            <form method="post" action="/databases/<?= $id ?>/phpmyadmin"
                                  <?= $phpMyAdminBereit ? '' : 'title="' . e(t($phpMyAdmin ? 'db.phpmyadmin_account' : 'db.phpmyadmin_unavailable')) . '"' ?>>
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                        <?= $phpMyAdminBereit ? '' : 'disabled' ?>>
                                    <?= icon('database') ?>phpMyAdmin
                                </button>
                            </form>
                            <button type="button" class="btn btn-sm sv-chip text-danger"
                                    data-bs-toggle="modal" data-bs-target="#sv-db-del-<?= $id ?>"
                                    aria-label="<?= e(t('db.delete_title')) ?>: <?= e($name) ?>">
                                <?= icon('delete') ?>
                            </button>
                        </span>
                    </summary>

                    <div class="px-3 pb-3 ps-5">
                        <form method="post" action="/databases/<?= $id ?>/import" enctype="multipart/form-data"
                              class="border rounded p-2 mb-3" data-sv-confirm="<?= e(t('db.import_confirm')) ?>">
                            <?= csrf_field() ?>
                            <label class="form-label small mb-1" for="sv-db-import-<?= $id ?>"><?= e(t('db.import_title')) ?></label>
                            <div class="d-flex flex-wrap gap-2 align-items-center">
                                <input class="form-control form-control-sm" type="file" id="sv-db-import-<?= $id ?>" name="dump" accept=".sql,application/sql,text/plain" required>
                                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"><?= icon('upload') ?><?= e(t('db.import_button')) ?></button>
                            </div>
                            <div class="form-text"><?= e(t('db.import_hint')) ?></div>
                        </form>
                        <?php if ($benutzer === []): ?>
                            <p class="small text-secondary"><?= e(t('db.no_users_hint')) ?></p>
                        <?php endif; ?>

                        <?php foreach ($benutzer as $user): ?>
                            <?php $uid = (int) $user['id']; ?>
                            <div class="border rounded p-2 mb-2">
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="sv-mono flex-grow-1">
                                        <?= e((string) $user['username']) ?><span class="text-secondary">@<?= e((string) $user['host']) ?></span>
                                    </span>
                                    <form method="post" action="/databases/users/<?= $uid ?>/reveal"
                                          data-sv-connection="/databases/users/<?= $uid ?>/connection"
                                          data-sv-connection-target="sv-conn-<?= $uid ?>"
                                          data-sv-connection-error="<?= e(t('db.connection_failed')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1">
                                            <?= icon('search') ?><?= e(t('db.connection_info')) ?>
                                        </button>
                                    </form>
                                    <form method="post" action="/databases/users/<?= $uid ?>/password"
                                          data-sv-confirm="<?= e(t('db.password_confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('db.new_password')) ?></button>
                                    </form>
                                    <form method="post" action="/databases/users/<?= $uid ?>/delete"
                                          data-sv-confirm="<?= e(t('db.user_delete_confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-sm sv-chip text-danger"
                                                aria-label="<?= e(t('common.delete')) ?>: <?= e((string) $user['username']) ?>">
                                            <?= icon('delete') ?>
                                        </button>
                                    </form>
                                </div>
                                <div class="mt-2" id="sv-conn-<?= $uid ?>" hidden></div>
                            </div>
                        <?php endforeach; ?>

                        <form method="post" action="/databases/<?= $id ?>/users"
                              class="d-flex flex-wrap align-items-center gap-2">
                            <?= csrf_field() ?>
                            <div class="input-group input-group-sm" style="max-width: 22rem">
                                <span class="input-group-text sv-mono"><?= e($prefix) ?></span>
                                <label class="visually-hidden" for="db-user-<?= $id ?>"><?= e(t('db.user')) ?></label>
                                <input type="text" class="form-control sv-mono" id="db-user-<?= $id ?>" name="username"
                                       placeholder="<?= e(t('db.user')) ?>" pattern="[a-z][a-z0-9_]{1,24}" required>
                            </div>
                            <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1">
                                <?= icon('assign') ?><?= e(t('db.add_user')) ?>
                            </button>
                        </form>
                    </div>
                </details>
            <?php endforeach; ?>

            <?php if ($sqliteRegistered !== null): ?>
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2 p-3">
                    <?= icon('database', 'text-secondary flex-shrink-0') ?>
                    <span class="fw-medium"><?= e(t($sqliteRegistered['mirror'] ? 'sqlite.mirror' : 'sqlite.primary')) ?></span>
                    <span class="badge text-bg-success-subtle text-success-emphasis">SQLite</span>
                    <span class="small text-secondary flex-grow-1">
                        <?php if ($sqliteRegistered['size'] !== false && $sqliteRegistered['updated'] !== false): ?>
                            <?= e(bytes_text($sqliteRegistered['size'])) ?> · <?= e(date('d.m.Y H:i', $sqliteRegistered['updated'])) ?>
                        <?php else: ?>
                            <span class="text-warning-emphasis"><?= e(t('sqlite.missing')) ?></span>
                        <?php endif; ?>
                    </span>
                    <?php if ($sqliteBrowser && $sqliteRegistered['size'] !== false): ?>
                        <a class="btn btn-sm sv-chip ms-auto d-inline-flex align-items-center gap-1"
                           href="/websites/<?= (int) $websiteId ?>/sqlite/<?= SqliteBrowser::REGISTERED ?>"><?= icon('search') ?><?= e(t('sqlbrowser.open')) ?></a>
                    <?php endif; ?>
                    <code class="sv-mono small text-break w-100 mt-1 ps-4"><?= e((string) $sqliteRegistered['path']) ?></code>
                </div>
            <?php endif; ?>

            <?php foreach ($sqliteManaged as $datei): ?>
                <div class="list-group-item d-flex flex-wrap align-items-center gap-2 p-3">
                    <?= icon('database', 'text-secondary flex-shrink-0') ?>
                    <span class="sv-mono fw-medium"><?= e($datei['name']) ?></span>
                    <span class="badge text-bg-success-subtle text-success-emphasis">SQLite</span>
                    <span class="small text-secondary flex-grow-1">
                        <?= e(bytes_text($datei['size'])) ?> · <?= e(date('d.m.Y H:i', $datei['updated'])) ?>
                    </span>
                    <span class="d-flex flex-wrap gap-2 ms-auto">
                        <?php if ($sqliteBrowser): ?>
                            <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                               href="/websites/<?= (int) $websiteId ?>/sqlite/<?= e(rawurlencode($datei['name'])) ?>"><?= icon('search') ?><?= e(t('sqlbrowser.open')) ?></a>
                        <?php endif; ?>
                        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                           href="/websites/<?= (int) $websiteId ?>/sqlite/<?= e(rawurlencode($datei['name'])) ?>/download"><?= icon('download') ?><?= e(t('db.export')) ?></a>
                        <button type="button" class="btn btn-sm sv-chip"
                                data-sv-copy="<?= e($datei['path']) ?>"
                                data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('sqlite.copy_path')) ?></button>
                        <button type="button" class="btn btn-sm sv-chip text-danger"
                                data-bs-toggle="modal" data-bs-target="#sv-sqlite-del-<?= e($datei['name']) ?>"
                                aria-label="<?= e(t('db.delete_title')) ?>: <?= e($datei['name']) ?>"><?= icon('delete') ?></button>
                    </span>
                    <code class="sv-mono small text-break w-100 mt-1 ps-4"><?= e($datei['path']) ?></code>
                </div>
            <?php endforeach; ?>
        </div>

        <?php if ($sqliteManaged !== []): ?>
            <div class="card-footer bg-transparent small text-secondary"><?= e(t('sqlite.connect_hint')) ?></div>
        <?php endif; ?>
    <?php endif; ?>
</section>

<?php foreach ($databases as $database): ?>
    <?php $id = (int) $database['id']; $name = (string) $database['name']; ?>
    <div class="modal fade" id="sv-db-del-<?= $id ?>" tabindex="-1" aria-labelledby="sv-db-del-<?= $id ?>-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="/databases/<?= $id ?>/delete">
                <?= csrf_field() ?>
                <div class="modal-header">
                    <h2 class="modal-title h6" id="sv-db-del-<?= $id ?>-title"><?= e(t('db.delete_title')) ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.cancel')) ?>"></button>
                </div>
                <div class="modal-body">
                    <p><?= e(t('db.delete_confirm', ['name' => $name])) ?></p>
                    <label class="form-label" for="sv-db-del-name-<?= $id ?>">
                        <?= e(t('db.delete_typed', ['name' => $name])) ?>
                    </label>
                    <input type="text" class="form-control sv-mono" id="sv-db-del-name-<?= $id ?>"
                           name="confirm" autocomplete="off" spellcheck="false" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                    <button type="submit" class="btn btn-danger"><?= e(t('common.delete')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>

<?php foreach ($sqliteManaged as $datei): ?>
    <div class="modal fade" id="sv-sqlite-del-<?= e($datei['name']) ?>" tabindex="-1" aria-labelledby="sv-sqlite-del-<?= e($datei['name']) ?>-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="/websites/<?= (int) $websiteId ?>/sqlite/<?= e(rawurlencode($datei['name'])) ?>/delete">
                <?= csrf_field() ?>
                <div class="modal-header">
                    <h2 class="modal-title h6" id="sv-sqlite-del-<?= e($datei['name']) ?>-title"><?= e(t('db.delete_title')) ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.cancel')) ?>"></button>
                </div>
                <div class="modal-body">
                    <p><?= e(t('sqlbrowser.delete_confirm', ['name' => $datei['name']])) ?></p>
                    <label class="form-label" for="sv-sqlite-del-name-<?= e($datei['name']) ?>"><?= e(t('db.delete_typed', ['name' => $datei['name']])) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-sqlite-del-name-<?= e($datei['name']) ?>"
                           name="confirm" autocomplete="off" spellcheck="false" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                    <button type="submit" class="btn btn-danger"><?= e(t('common.delete')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>
