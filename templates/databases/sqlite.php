<?php
/**
 * SQLite-Datei ansehen und bearbeiten (SqliteController).
 *
 * @var array<string, mixed> $website
 * @var array{key: string, name: string, path: string, size: int, updated: int, writable: bool, managed: bool} $datei
 * @var array<string, mixed> $state      table, view, row, page, sort, desc, sql, write, result, queryError
 * @var string|null $error
 * @var array{version: string, journal: string, page_size: int}|null $meta
 * @var list<array{name: string, type: string, rows: int|null, sql: string}> $tables
 * @var array{name: string, type: string, rows: int|null, sql: string}|null $current
 * @var list<array<string, mixed>> $columns
 * @var list<array<string, mixed>> $indexes
 * @var array{total: int, columns: list<string>, rows: list<array<string, mixed>>}|null $rows
 * @var string|null $rowid
 * @var array<string, array{value: string|null, blob: bool}>|null $editRow
 * @var string $baseUrl
 */
use Sernuvio\Core\SqliteBrowser;

$link = static function (array $abfrage) use ($baseUrl): string {
    $abfrage = array_filter($abfrage, static fn (mixed $w): bool => $w !== '' && $w !== null && $w !== false);

    return $baseUrl . ($abfrage === [] ? '' : '?' . http_build_query($abfrage));
};
$zelle = static function (array $z): string {
    return match ($z['kind']) {
        'null' => '<span class="text-secondary fst-italic">NULL</span>',
        'blob' => '<span class="text-secondary">' . e($z['text']) . '</span>',
        default => e($z['text']),
    };
};
$tabelle = $current['name'] ?? '';
$ansicht = in_array($state['view'] ?? '', ['structure', 'edit'], true) ? $state['view'] : 'data';
$bearbeitbar = $datei['writable'] && $current !== null && $rowid !== null;
$result = $state['result'] ?? null;
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3">
    <div class="min-w-0">
        <h1 class="h4 mb-1 d-flex flex-wrap align-items-center gap-2">
            <?= icon('database', 'text-secondary') ?><span class="sv-mono"><?= e($datei['name']) ?></span>
            <span class="badge text-bg-success-subtle text-success-emphasis">SQLite</span>
            <?php if (!$datei['writable']): ?>
                <span class="badge text-bg-secondary"><?= e(t('sqlbrowser.readonly')) ?></span>
            <?php endif; ?>
        </h1>
        <div class="small text-secondary">
            <?= e(bytes_text($datei['size'])) ?> · <?= e(date('d.m.Y H:i', $datei['updated'])) ?>
            <?php if ($meta !== null): ?>
                · SQLite <?= e($meta['version']) ?> · <?= e(t('sqlbrowser.journal')) ?> <?= e(strtoupper($meta['journal'])) ?>
            <?php endif; ?>
        </div>
        <code class="sv-mono small text-break"><?= e($datei['path']) ?></code>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1" href="<?= e($baseUrl) ?>/download"><?= icon('download') ?><?= e(t('sqlbrowser.download')) ?></a>
        <?php if ($datei['managed']): ?>
            <button type="button" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-1"
                    data-bs-toggle="modal" data-bs-target="#sv-sqlite-del"><?= icon('delete') ?><?= e(t('common.delete')) ?></button>
        <?php endif; ?>
        <a class="btn btn-sm sv-chip" href="/websites/<?= (int) $website['id'] ?>?tab=databases#sv-databases"><?= e(t('analytics.back')) ?></a>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-lg-3">
        <div class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('sqlbrowser.tables')) ?></div>
            <?php if ($tables === []): ?>
                <div class="card-body small text-secondary"><?= e(t('sqlbrowser.no_tables')) ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($tables as $t): ?>
                        <a class="list-group-item list-group-item-action d-flex align-items-center gap-2 small<?= $t['name'] === $tabelle ? ' active' : '' ?>"
                           href="<?= e($link(['table' => $t['name']])) ?>">
                            <span class="sv-mono text-break flex-grow-1"><?= e($t['name']) ?></span>
                            <?php if ($t['type'] === 'view'): ?>
                                <span class="badge text-bg-secondary"><?= e(t('sqlbrowser.view')) ?></span>
                            <?php elseif ($t['rows'] !== null): ?>
                                <span class="text-secondary"><?= e(number_format($t['rows'], 0, ',', '.')) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-12 col-lg-9">
        <?php if ($current !== null): ?>
            <div class="card mb-3">
                <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
                    <span class="sv-mono fw-medium"><?= e($tabelle) ?></span>
                    <ul class="nav nav-pills nav-sm ms-2">
                        <li class="nav-item"><a class="nav-link py-1 px-2<?= $ansicht === 'data' ? ' active' : '' ?>" href="<?= e($link(['table' => $tabelle])) ?>"><?= e(t('sqlbrowser.data')) ?></a></li>
                        <li class="nav-item"><a class="nav-link py-1 px-2<?= $ansicht === 'structure' ? ' active' : '' ?>" href="<?= e($link(['table' => $tabelle, 'view' => 'structure'])) ?>"><?= e(t('sqlbrowser.structure')) ?></a></li>
                    </ul>
                    <?php if ($bearbeitbar && $ansicht !== 'edit'): ?>
                        <a class="btn btn-sm btn-primary ms-auto d-inline-flex align-items-center gap-1" href="<?= e($link(['table' => $tabelle, 'view' => 'edit'])) ?>"><?= icon('add') ?><?= e(t('sqlbrowser.add_row')) ?></a>
                    <?php endif; ?>
                </div>

                <?php if ($ansicht === 'structure'): ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0 small">
                            <thead><tr>
                                <th><?= e(t('sqlbrowser.column')) ?></th><th><?= e(t('sqlbrowser.type')) ?></th>
                                <th>NOT NULL</th><th><?= e(t('sqlbrowser.default')) ?></th><th><?= e(t('sqlbrowser.primary_key')) ?></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($columns as $s): ?>
                                <tr>
                                    <td class="sv-mono"><?= e($s['name']) ?><?= $s['hidden'] !== 0 ? ' <span class="text-secondary">(' . e(t('sqlbrowser.generated')) . ')</span>' : '' ?></td>
                                    <td class="sv-mono"><?= e($s['type'] !== '' ? $s['type'] : '–') ?></td>
                                    <td><?= $s['notnull'] ? icon('check') : '' ?></td>
                                    <td class="sv-mono"><?= $s['default'] === null ? '<span class="text-secondary">–</span>' : e($s['default']) ?></td>
                                    <td><?= $s['pk'] > 0 ? e((string) $s['pk']) : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($indexes !== []): ?>
                        <div class="card-body border-top">
                            <div class="fw-medium small mb-2"><?= e(t('sqlbrowser.indexes')) ?></div>
                            <?php foreach ($indexes as $i): ?>
                                <div class="small"><span class="sv-mono"><?= e($i['name']) ?></span>
                                    <span class="text-secondary">(<?= e($i['columns']) ?>)</span>
                                    <?= $i['unique'] ? '<span class="badge text-bg-secondary">UNIQUE</span>' : '' ?></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ($current['sql'] !== ''): ?>
                        <div class="card-body border-top">
                            <pre class="sv-mono small mb-0 text-wrap"><?= e($current['sql']) ?></pre>
                        </div>
                    <?php endif; ?>

                <?php elseif ($ansicht === 'edit'): ?>
                    <?php if ($editRow === null): ?>
                        <div class="card-body small text-secondary"><?= e(t('sqlbrowser.row_missing')) ?></div>
                    <?php elseif (!$bearbeitbar): ?>
                        <div class="card-body small text-secondary"><?= e(t('sqlbrowser.readonly_error')) ?></div>
                    <?php else: ?>
                        <form method="post" action="<?= e($baseUrl) ?>/row" class="card-body">
                            <?= csrf_field() ?>
                            <input type="hidden" name="table" value="<?= e($tabelle) ?>">
                            <input type="hidden" name="row" value="<?= e((string) $state['row']) ?>">
                            <?php foreach ($columns as $i => $s): ?>
                                <?php if ($s['hidden'] !== 0) { continue; } ?>
                                <?php $feld = $editRow[$s['name']] ?? ['value' => null, 'blob' => false]; $neu = $editRow === []; ?>
                                <div class="row g-2 mb-2 align-items-start">
                                    <label class="col-12 col-md-3 col-form-label col-form-label-sm sv-mono text-break" for="sv-f-<?= $i ?>">
                                        <?= e($s['name']) ?> <span class="text-secondary small"><?= e($s['type']) ?></span>
                                    </label>
                                    <div class="col-12 col-md-7">
                                        <?php if ($feld['blob']): ?>
                                            <div class="form-control-plaintext small text-secondary"><?= e(t('sqlbrowser.blob_kept')) ?></div>
                                        <?php else: ?>
                                            <?php $wert = (string) ($feld['value'] ?? ''); ?>
                                            <textarea class="form-control form-control-sm sv-mono" id="sv-f-<?= $i ?>" name="values[<?= e($s['name']) ?>]"
                                                      rows="<?= min(8, max(1, substr_count($wert, "\n") + 1, (int) ceil(mb_strlen($wert) / 90))) ?>"
                                                      <?= $neu && $s['default'] !== null ? 'placeholder="' . e(t('sqlbrowser.default') . ': ' . $s['default']) . '"' : '' ?>
                                                      <?= $neu && $s['pk'] > 0 ? 'placeholder="' . e(t('sqlbrowser.auto')) . '"' : '' ?>><?= e($wert) ?></textarea>
                                        <?php endif; ?>
                                    </div>
                                    <div class="col-12 col-md-2">
                                        <?php if (!$feld['blob'] && !$s['notnull'] && $s['pk'] === 0): ?>
                                            <div class="form-check form-check-sm mt-1">
                                                <input class="form-check-input" type="checkbox" id="sv-n-<?= $i ?>" name="null[<?= e($s['name']) ?>]" value="1"
                                                       <?= !$neu && $feld['value'] === null ? 'checked' : '' ?>>
                                                <label class="form-check-label small" for="sv-n-<?= $i ?>">NULL</label>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <div class="d-flex gap-2 mt-3">
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                                <a class="btn btn-sm sv-chip" href="<?= e($link(['table' => $tabelle])) ?>"><?= e(t('common.cancel')) ?></a>
                            </div>
                            <?php if ($editRow === []): ?>
                                <div class="form-text"><?= e(t('sqlbrowser.new_hint')) ?></div>
                            <?php endif; ?>
                        </form>
                    <?php endif; ?>

                <?php elseif ($rows !== null): ?>
                    <?php
                    $seiten = max(1, (int) ceil($rows['total'] / SqliteBrowser::PAGE));
                    $seite = min((int) $state['page'], $seiten);
                    $sort = (string) $state['sort'];
                    ?>
                    <?php if ($rows['rows'] === []): ?>
                        <div class="card-body small text-secondary"><?= e(t('sqlbrowser.empty')) ?></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0 small">
                                <thead><tr>
                                    <?php if ($bearbeitbar): ?><th class="text-nowrap"></th><?php endif; ?>
                                    <?php foreach ($rows['columns'] as $spalte): ?>
                                        <?php $absteigend = $sort === $spalte && !$state['desc']; ?>
                                        <th class="sv-mono text-nowrap">
                                            <a class="link-body-emphasis text-decoration-none" href="<?= e($link(['table' => $tabelle, 'sort' => $spalte, 'desc' => $absteigend ? '1' : ''])) ?>">
                                                <?= e($spalte) ?><?= $sort === $spalte ? ($state['desc'] ? ' ↓' : ' ↑') : '' ?>
                                            </a>
                                        </th>
                                    <?php endforeach; ?>
                                </tr></thead>
                                <tbody>
                                <?php foreach ($rows['rows'] as $zeile): ?>
                                    <tr>
                                        <?php if ($bearbeitbar): ?>
                                            <td class="text-nowrap">
                                                <a class="btn btn-sm sv-chip py-0 px-1" href="<?= e($link(['table' => $tabelle, 'view' => 'edit', 'row' => (string) $zeile['id']])) ?>"
                                                   aria-label="<?= e(t('common.edit')) ?>"><?= icon('edit') ?></a>
                                                <form method="post" action="<?= e($baseUrl) ?>/row/delete" class="d-inline" data-sv-confirm="<?= e(t('sqlbrowser.row_delete_confirm')) ?>">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="table" value="<?= e($tabelle) ?>">
                                                    <input type="hidden" name="row" value="<?= (int) $zeile['id'] ?>">
                                                    <input type="hidden" name="page" value="<?= $seite ?>">
                                                    <button type="submit" class="btn btn-sm sv-chip text-danger py-0 px-1" aria-label="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                                                </form>
                                            </td>
                                        <?php endif; ?>
                                        <?php foreach ($zeile['cells'] as $z): ?>
                                            <td class="sv-mono<?= $z['kind'] === 'number' ? ' text-end' : '' ?> text-break" style="max-width: 28rem"><?= $zelle($z) ?></td>
                                        <?php endforeach; ?>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                    <div class="card-footer bg-transparent d-flex flex-wrap align-items-center gap-2 small">
                        <span class="text-secondary"><?= e(t('sqlbrowser.rows_total', ['count' => number_format($rows['total'], 0, ',', '.')])) ?></span>
                        <?php if ($seiten > 1): ?>
                            <span class="ms-auto d-flex align-items-center gap-2">
                                <?php if ($seite > 1): ?>
                                    <a class="btn btn-sm sv-chip" href="<?= e($link(['table' => $tabelle, 'sort' => $sort, 'desc' => $state['desc'] ? '1' : '', 'page' => (string) ($seite - 1)])) ?>">‹</a>
                                <?php endif; ?>
                                <?= e(t('sqlbrowser.page', ['current' => $seite, 'total' => $seiten])) ?>
                                <?php if ($seite < $seiten): ?>
                                    <a class="btn btn-sm sv-chip" href="<?= e($link(['table' => $tabelle, 'sort' => $sort, 'desc' => $state['desc'] ? '1' : '', 'page' => (string) ($seite + 1)])) ?>">›</a>
                                <?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <?php if ($datei['writable'] && $rowid === null): ?>
                        <div class="card-footer bg-transparent small text-secondary"><?= e(t('sqlbrowser.no_rowid')) ?></div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php elseif ($tables !== []): ?>
            <div class="alert alert-secondary small"><?= e(t('sqlbrowser.pick_table')) ?></div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('sqlbrowser.sql')) ?></div>
            <form method="post" action="<?= e($baseUrl) ?>/query" class="card-body">
                <?= csrf_field() ?>
                <input type="hidden" name="table" value="<?= e($tabelle) ?>">
                <label class="visually-hidden" for="sv-sql"><?= e(t('sqlbrowser.sql')) ?></label>
                <textarea class="form-control sv-mono small" id="sv-sql" name="sql" rows="5" spellcheck="false"
                          placeholder="<?= e($tabelle !== '' ? 'SELECT * FROM ' . SqliteBrowser::quote($tabelle) . ' LIMIT 10;' : 'SELECT name FROM sqlite_master;') ?>"><?= e((string) ($state['sql'] ?? '')) ?></textarea>
                <div class="d-flex flex-wrap align-items-center gap-3 mt-2">
                    <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1"><?= icon('play') ?><?= e(t('sqlbrowser.run')) ?></button>
                    <?php if ($datei['writable']): ?>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="sv-sql-write" name="write" value="1" <?= !empty($state['write']) ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="sv-sql-write"><?= e(t('sqlbrowser.allow_write')) ?></label>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="form-text"><?= e(t($datei['writable'] ? 'sqlbrowser.sql_hint' : 'sqlbrowser.sql_hint_readonly')) ?></div>
            </form>
            <?php if (!empty($state['queryError'])): ?>
                <div class="card-body border-top"><div class="alert alert-danger small mb-0 sv-mono text-break"><?= e((string) $state['queryError']) ?></div></div>
            <?php elseif ($result !== null): ?>
                <div class="card-body border-top small text-secondary">
                    <?= e(t('sqlbrowser.result', ['statements' => $result['statements'], 'changes' => $result['changes'], 'ms' => $result['ms']])) ?>
                    <?php if ($result['truncated']): ?> · <?= e(t('sqlbrowser.truncated', ['max' => SqliteBrowser::MAX_RESULT_ROWS])) ?><?php endif; ?>
                </div>
                <?php if ($result['columns'] !== []): ?>
                    <div class="table-responsive border-top">
                        <table class="table table-sm table-hover align-middle mb-0 small">
                            <thead><tr><?php foreach ($result['columns'] as $c): ?><th class="sv-mono text-nowrap"><?= e($c) ?></th><?php endforeach; ?></tr></thead>
                            <tbody>
                            <?php foreach ($result['rows'] as $zeile): ?>
                                <tr><?php foreach ($zeile as $z): ?><td class="sv-mono<?= $z['kind'] === 'number' ? ' text-end' : '' ?> text-break" style="max-width: 28rem"><?= $zelle($z) ?></td><?php endforeach; ?></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php if ($datei['managed']): ?>
    <div class="modal fade" id="sv-sqlite-del" tabindex="-1" aria-labelledby="sv-sqlite-del-title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="<?= e($baseUrl) ?>/delete">
                <?= csrf_field() ?>
                <div class="modal-header">
                    <h2 class="modal-title h6" id="sv-sqlite-del-title"><?= e(t('db.delete_title')) ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.cancel')) ?>"></button>
                </div>
                <div class="modal-body">
                    <p><?= e(t('sqlbrowser.delete_confirm', ['name' => $datei['key']])) ?></p>
                    <label class="form-label" for="sv-sqlite-del-name"><?= e(t('db.delete_typed', ['name' => $datei['key']])) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-sqlite-del-name" name="confirm" autocomplete="off" spellcheck="false" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                    <button type="submit" class="btn btn-danger"><?= e(t('common.delete')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
