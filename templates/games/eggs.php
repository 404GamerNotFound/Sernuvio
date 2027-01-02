<?php
declare(strict_types=1);

/**
 * @var bool $connected
 * @var list<array<string, mixed>> $nests siehe GameEggs::nests()
 * @var string $error
 * @var string $problem Warum sich hier nichts importieren lässt; `remote`: Pterodactyl läuft woanders
 * @var string $url Adresse von Pterodactyl
 * @var ?array<string, mixed> $job letzter Auftrag
 * @var bool $running
 * @var ?array{added: int, updated: int, deleted: int, failed: list<string>} $result
 * @var ?array{id: string, items: list<array<string, mixed>>, ignored: int} $preview
 */
$anzahl = array_sum(array_map(static fn (array $n): int => count($n['eggs']), $nests));
$bereit = $connected && $problem === '';
$bilanz = $result === null ? '' : implode(' · ', array_filter([
    $result['added'] > 0 ? t('eggs.result_added', ['count' => (string) $result['added']]) : '',
    $result['updated'] > 0 ? t('eggs.result_updated', ['count' => (string) $result['updated']]) : '',
    $result['deleted'] > 0 ? t('eggs.result_deleted', ['count' => (string) $result['deleted']]) : '',
    $result['failed'] !== [] ? t('eggs.result_failed', ['count' => (string) count($result['failed'])]) : '',
]));
$stufen = ['new' => 'success', 'exists' => 'warning', 'double' => 'secondary', 'invalid' => 'danger'];
$zahlen = $preview === null ? [] : array_count_values(array_column($preview['items'], 'state'));
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('nav.eggs')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('eggs.subtitle')) ?></p>
    </div>
    <?php if ($connected): ?><a class="btn sv-chip" href="/games/eggs?fresh=1"><?= e(t('eggs.refresh')) ?></a><?php endif; ?>
</div>

<?php if (!$connected): ?>
    <div class="alert alert-info"><?= e(t('eggs.not_connected')) ?> <a class="alert-link" href="/games/connection"><?= e(t('games.connection')) ?></a></div>
<?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-warning" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($problem === 'remote'): ?>
    <div class="alert alert-info"><?= e(t('eggs.remote')) ?>
        <a class="alert-link" href="<?= e($url) ?>/admin/nests" target="_blank" rel="noopener noreferrer"><?= e(t('eggs.remote_open')) ?></a></div>
<?php elseif ($problem !== ''): ?>
    <div class="alert alert-warning"><?= e($problem) ?></div>
<?php endif; ?>

<?php if ($running): ?>
<section class="card mb-4" data-sv-poll="4">
    <div class="card-body">
        <p class="d-flex gap-2 mb-0"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span>
            <span><strong><?= e(t('eggs.running')) ?></strong> <?= e($bilanz) ?></span></p>
    </div>
</section>
<?php elseif ($job !== null && time() - (int) strtotime($job['created_at']) < 86400): ?>
<?php $schlecht = $job['status'] === \Sernuvio\Core\UpdateManager::JOB_FAILED || $result['failed'] !== []; ?>
<section class="card mb-4<?= $schlecht ? ' border-warning' : '' ?>">
    <div class="card-body">
        <h2 class="h6"><?= e(t($job['status'] === \Sernuvio\Core\UpdateManager::JOB_FAILED ? 'eggs.last_failed' : 'eggs.last_done')) ?></h2>
        <p class="mb-0"><?= e($bilanz) ?></p>
        <?php if ($result['failed'] !== []): ?>
            <ul class="small mt-2 mb-0"><?php foreach (array_slice($result['failed'], 0, 50) as $zeile): ?><li class="text-break"><?= e($zeile) ?></li><?php endforeach; ?></ul>
        <?php elseif ($schlecht): ?>
            <pre class="sv-job-log mt-2 mb-0"><?= e(implode("\n", array_slice(explode("\n", rtrim($job['log'])), -15))) ?></pre>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($bereit && $preview !== null): ?>
<form method="post" action="/games/eggs/import" class="card mb-4" id="egg-preview" data-sv-eggs>
    <?= csrf_field() ?>
    <input type="hidden" name="preview" value="<?= e($preview['id']) ?>">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('eggs.preview_heading', ['count' => (string) count($preview['items'])])) ?></h2></div>
    <div class="card-body">
        <p><?= e(implode(' · ', array_map(static fn (string $s, int $n): string => $n . ' ' . t('eggs.state_' . $s), array_keys($zahlen), $zahlen))) ?><?php if ($preview['ignored'] > 0): ?>
            <span class="text-secondary"><?= e(t('eggs.ignored', ['count' => (string) $preview['ignored']])) ?></span><?php endif; ?></p>
        <?php if (isset($zahlen['exists'])): ?><p class="text-secondary"><?= e(t('eggs.overwrite_hint')) ?></p><?php endif; ?>
        <div class="d-flex flex-wrap gap-2 mb-2 d-none" data-sv-eggs-tools>
            <input class="form-control w-auto flex-grow-1" type="search" placeholder="<?= e(t('eggs.search')) ?>" aria-label="<?= e(t('eggs.search')) ?>" data-sv-eggs-search>
            <button class="btn sv-chip" type="button" data-sv-eggs-pick="new"><?= e(t('eggs.pick_new')) ?></button>
            <button class="btn sv-chip" type="button" data-sv-eggs-pick="all"><?= e(t('eggs.pick_all')) ?></button>
            <button class="btn sv-chip" type="button" data-sv-eggs-pick="none"><?= e(t('eggs.pick_none')) ?></button>
        </div>
        <ul class="list-group overflow-auto mb-3 sv-egg-list">
            <?php foreach ($preview['items'] as $nr => $item): ?>
            <li class="list-group-item d-flex gap-2 align-items-start" data-sv-eggs-text="<?= e(mb_strtolower($item['name'] . ' ' . $item['author'] . ' ' . $item['path'])) ?>">
                <input class="form-check-input flex-shrink-0" type="checkbox" name="pick[]" value="<?= (int) $nr ?>" id="egg-<?= (int) $nr ?>" data-sv-state="<?= e($item['state']) ?>"
                    <?= $item['state'] === 'new' ? 'checked' : '' ?> <?= $item['state'] === 'invalid' ? 'disabled' : '' ?>>
                <label class="flex-grow-1 text-break" for="egg-<?= (int) $nr ?>">
                    <?= e($item['name']) ?>
                    <span class="d-block small text-secondary"><?= e($item['path']) ?></span>
                    <?php if ($item['reason'] !== ''): ?><span class="d-block small text-danger"><?= e(t('eggs.reason_' . $item['reason'])) ?></span><?php endif; ?>
                </label>
                <span class="badge text-bg-<?= $stufen[$item['state']] ?>"><?= e(t('eggs.state_' . $item['state'])) ?></span>
            </li>
            <?php endforeach; ?>
        </ul>
        <div class="row g-3">
            <div class="col-md-6">
                <label class="form-label" for="egg-nest"><?= e(t('eggs.nest')) ?></label>
                <select class="form-select" id="egg-nest" name="nest" aria-describedby="egg-nest-help">
                    <?php foreach ($nests as $nest): ?><option value="<?= (int) $nest['id'] ?>"><?= e($nest['name']) ?></option><?php endforeach; ?>
                    <option value="0"><?= e(t('eggs.nest_new')) ?></option>
                </select>
                <div class="form-text" id="egg-nest-help"><?= e(t('eggs.nest_hint')) ?></div>
            </div>
            <div class="col-md-6" data-sv-eggs-new>
                <label class="form-label" for="egg-nest-name"><?= e(t('eggs.nest_name')) ?></label>
                <input class="form-control" id="egg-nest-name" name="nest_name" maxlength="100">
            </div>
        </div>
    </div>
    <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"<?= $running ? ' disabled' : '' ?>><?= e(t('eggs.import')) ?> <span data-sv-eggs-count></span></button>
        <button class="btn sv-chip" type="submit" formaction="/games/eggs/discard" formnovalidate><?= e(t('eggs.discard')) ?></button>
    </div>
</form>
<?php elseif ($bereit): ?>
<section class="card mb-4" id="egg-import">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('eggs.import_heading')) ?></h2></div>
    <div class="card-body">
        <div class="row g-4">
            <form method="post" action="/games/eggs/preview" enctype="multipart/form-data" class="col-lg-6" data-sv-eggs-upload>
                <?= csrf_field() ?>
                <input type="hidden" name="link" value="">
                <label class="form-label" for="egg-files"><?= e(t('eggs.files')) ?></label>
                <input class="form-control" type="file" id="egg-files" name="files[]" accept=".json,.zip,application/json,application/zip" multiple required aria-describedby="egg-files-help">
                <div class="form-text mb-3" id="egg-files-help"><?= e(t('eggs.files_hint')) ?></div>
                <button class="btn btn-primary" type="submit"><?= icon('upload') ?> <?= e(t('eggs.read')) ?></button>
            </form>
            <form method="post" action="/games/eggs/preview" class="col-lg-6">
                <?= csrf_field() ?>
                <label class="form-label" for="egg-link"><?= e(t('eggs.link')) ?></label>
                <input class="form-control" type="url" id="egg-link" name="link" required placeholder="https://github.com/pelican-eggs/games-steamcmd" list="egg-links" aria-describedby="egg-link-help">
                <datalist id="egg-links">
                    <?php foreach (['pterodactyl/game-eggs', 'pelican-eggs/minecraft', 'pelican-eggs/games-steamcmd'] as $repo): ?><option value="https://github.com/<?= e($repo) ?>"><?php endforeach; ?>
                </datalist>
                <div class="form-text mb-3" id="egg-link-help"><?= e(t('eggs.link_hint')) ?></div>
                <button class="btn btn-primary" type="submit"><?= icon('download') ?> <?= e(t('eggs.read')) ?></button>
            </form>
        </div>
        <p class="small text-secondary mt-4 mb-0"><?= e(t('eggs.trust')) ?></p>
    </div>
</section>
<?php endif; ?>

<?php if ($connected && $error === ''): ?>
<form method="post" action="/games/eggs/delete" class="card mb-4" data-sv-eggs>
    <?= csrf_field() ?>
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('eggs.list_heading', ['count' => (string) $anzahl])) ?></h2></div>
    <div class="card-body">
        <div class="mb-3 d-none" data-sv-eggs-tools>
            <input class="form-control" type="search" placeholder="<?= e(t('eggs.search')) ?>" aria-label="<?= e(t('eggs.search')) ?>" data-sv-eggs-search>
        </div>
        <?php foreach ($nests as $nest): ?>
        <details class="mb-2" data-sv-eggs-nest<?= $anzahl <= 40 ? ' open' : '' ?>>
            <summary class="py-1"><strong><?= e($nest['name']) ?></strong> <span class="text-secondary"><?= count($nest['eggs']) ?></span></summary>
            <?php if ($nest['eggs'] === []): ?><p class="text-secondary small mt-2"><?= e(t('eggs.nest_empty')) ?></p><?php else: ?>
            <ul class="list-group my-2">
                <?php foreach ($nest['eggs'] as $egg): ?>
                <li class="list-group-item d-flex gap-2 align-items-start" data-sv-eggs-text="<?= e(mb_strtolower($egg['name'] . ' ' . $egg['author'] . ' ' . $egg['description'])) ?>">
                    <?php if ($bereit): ?>
                    <input class="form-check-input flex-shrink-0" type="checkbox" name="egg[]" value="<?= $egg['id'] ?>" aria-label="<?= e($egg['name']) ?>"<?= $egg['servers'] > 0 ? ' disabled' : '' ?>>
                    <?php endif; ?>
                    <div class="flex-grow-1 text-break">
                        <a href="/games/eggs/<?= $nest['id'] ?>/<?= $egg['id'] ?>"><?= e($egg['name']) ?></a>
                        <?php if ($egg['description'] !== ''): ?><span class="d-block small text-secondary"><?= e($egg['description']) ?></span><?php endif; ?>
                    </div>
                    <?php if ($egg['servers'] > 0): ?><span class="small text-secondary text-nowrap"><?= e(t('eggs.servers', ['count' => (string) $egg['servers']])) ?></span><?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </details>
        <?php endforeach; ?>
    </div>
    <?php if ($bereit && $anzahl > 0): ?>
    <div class="card-footer bg-transparent d-flex flex-wrap align-items-center gap-3">
        <button class="btn btn-outline-danger" type="submit" data-sv-confirm="<?= e(t('eggs.delete_confirm')) ?>"<?= $running ? ' disabled' : '' ?>><?= e(t('eggs.delete')) ?> <span data-sv-eggs-count></span></button>
        <span class="small text-secondary"><?= e(t('eggs.delete_hint')) ?></span>
    </div>
    <?php endif; ?>
</form>
<?php endif; ?>
<script src="<?= e(asset('/assets/eggs.js')) ?>" defer></script>
