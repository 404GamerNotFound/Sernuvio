<?php
/**
 * @var array<string, mixed> $server aus SteamManager::find()
 * @var ?array<string, mixed> $m Stand auf dem Server
 * @var ?array<string, mixed> $state
 * @var ?string $error @var string $tab @var string $log @var string $path
 * @var ?array<string, mixed> $file aus SteamManager::read()
 */
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\SteamManager;
use Sernuvio\Core\View;

$base = '/steam/' . (int) $server['id'];
$game = (string) $server['game'];
$spiel = SteamCatalog::GAMES[$game] ?? SteamCatalog::GAMES[SteamCatalog::CUSTOM];
$da = $m !== null && $m['installed'];
$frei = $m !== null && !$m['busy'];
$an = $da && in_array($m['status'], ['running', 'starting'], true);
$knopf = static fn (string $aktion, string $klasse, string $symbol, string $frage = '', string $text = ''): string => '<form method="post" action="' . e($base) . '/power"' . ($frage === '' ? '' : ' data-sv-confirm="' . e($frage) . '"') . '>' . csrf_field()
    . '<input type="hidden" name="action" value="' . $aktion . '"><button class="btn btn-sm ' . $klasse . ' d-inline-flex align-items-center gap-2" type="submit">' . icon($symbol) . e(t($text ?: 'steam.action_' . $aktion)) . '</button></form>';
$ordner = static fn (string $p): string => e($base . '?tab=files&path=' . rawurlencode($p));
$warten = $m !== null && ($m['busy'] || in_array($m['status'], ['starting', 'stopping'], true)) && $tab === 'overview';
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3"<?= $warten ? ' data-sv-poll="4"' : '' ?>>
    <div>
        <h1 class="h4 mb-1 d-flex flex-wrap align-items-center gap-2"><?= e($server['name']) ?> <span class="fs-6"><?= View::partial('steam/status', ['m' => $m]) ?></span></h1>
        <p class="text-secondary mb-0"><?= e(SteamCatalog::name($game, (int) ($server['values']['app'] ?? 0))) ?></p>
    </div>
    <?php if ($frei): ?>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($an): ?><?= $knopf('restart', 'sv-chip', 'refresh') ?><?= $knopf('stop', 'sv-chip', 'pause') ?><?php elseif ($da): ?><?= $knopf('start', 'btn-primary', 'play') ?><?php endif; ?>
        <?= $da ? $knopf('update', 'sv-chip', 'download', $an ? t('steam.update_confirm') : '') : $knopf('update', 'btn-primary', 'download', '', 'steam.install') ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($error !== null || $m === null): ?><div class="alert alert-danger" role="alert"><?= e($error ?? t('steam.gone')) ?></div><?php endif; ?>
<?php if ($m !== null && ($m['job']['state'] ?? '') === 'failed'): ?>
    <div class="alert alert-danger" role="alert">
        <p class="fw-medium mb-1"><?= e(t('steam.job_failed')) ?></p>
        <p class="mb-0 small text-break"><?= e(SteamManager::jobError($m['job']['error'])) ?></p>
    </div>
<?php endif; ?>
<?php if ($m !== null && $m['busy'] && in_array($m['job']['action'], ['create', 'update'], true)): ?>
    <div class="card mb-3"><div class="card-body">
        <p class="mb-2"><?= e(t('steam.downloading')) ?></p>
        <div class="progress" role="progressbar" aria-label="<?= e(t('steam.downloading')) ?>" aria-valuenow="<?= $m['job']['percent'] ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: <?= $m['job']['percent'] ?>%"></div></div>
    </div></div>
<?php endif; ?>

<ul class="nav nav-tabs flex-nowrap overflow-auto mb-3">
    <?php foreach (['overview' => 'info', 'files' => 'folder', 'settings' => 'settings'] as $name => $symbol): ?>
        <li class="nav-item"><a class="nav-link d-inline-flex align-items-center gap-2 text-nowrap<?= $name === $tab ? ' active' : '' ?>"<?= $name === $tab ? ' aria-current="page"' : '' ?> href="<?= e($base . ($name === 'overview' ? '' : '?tab=' . $name)) ?>"><?= icon($symbol) ?><?= e(t('steam.tab_' . $name)) ?></a></li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'overview' && $m !== null): ?>
<div class="row g-3 mb-4">
    <?php foreach ([
        [t('steam.address'), $state['address'] . ':' . $m['port'], implode(', ', $m['ports'])],
        [t('steam.memory'), $an && $m['memory_used'] > 0 ? bytes_text($m['memory_used']) : '–', t('steam.of', ['value' => bytes_text((int) $server['memory_mb'] * 1048576)])],
        [t('steam.disk'), $m['size'] > 0 ? bytes_text($m['size']) : '–', t('steam.disk_free', ['value' => $state['free']])],
        [t('steam.since'), $an && $m['since'] > 0 ? date('d.m. H:i', $m['since']) : '–', $m['restarts'] > 0 ? t('steam.restarts', ['count' => $m['restarts']]) : ''],
    ] as [$titel, $wert, $dazu]): ?>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small text-secondary"><?= e($titel) ?></div><div class="fs-6 fw-medium text-break"><?= e($wert) ?></div><div class="small text-secondary"><?= e($dazu) ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<?php if (isset($spiel['hint'])): ?><div class="alert alert-info" role="note"><?= e(t($spiel['hint'])) ?></div><?php endif; ?>
<?php if ($da): ?>
<section class="card mb-4" id="steam-log">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between gap-3">
        <h2 class="h5 mb-0"><?= e(t('steam.log')) ?></h2>
        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2" href="<?= e($base) ?>"><?= icon('refresh') ?><?= e(t('steam.reload')) ?></a>
    </div>
    <div class="card-body">
        <?php if (trim($log) === ''): ?><p class="text-secondary mb-0"><?= e(t('steam.log_empty')) ?></p><?php else: ?><pre class="sv-job-log mb-0" tabindex="0"><?= e(rtrim($log)) ?></pre><?php endif; ?>
        <?php if ($m['status'] === 'running'): ?>
        <form method="post" action="<?= e($base) ?>/send" class="mt-3">
            <?= csrf_field() ?>
            <label class="form-label" for="steam-line"><?= e(t('steam.command')) ?></label>
            <div class="input-group"><input class="form-control font-monospace" id="steam-line" name="line" maxlength="200" autocapitalize="none" autocomplete="off" spellcheck="false" required><button class="btn btn-primary" type="submit"><?= e(t('steam.send')) ?></button></div>
            <div class="form-text"><?= e(t('steam.command_hint')) ?></div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php elseif ($tab === 'files'): ?>
<?php if (!$da): ?><p class="text-secondary"><?= e(t('steam.error.not_ready')) ?></p>
<?php elseif ($file !== null): ?>
    <nav aria-label="<?= e(t('steam.tab_files')) ?>"><ol class="breadcrumb small mb-2">
        <li class="breadcrumb-item"><a href="<?= $ordner('') ?>"><?= e(t('steam.tab_files')) ?></a></li>
        <?php $bis = ''; foreach (array_filter(explode('/', $path), 'strlen') as $teil): $bis = ltrim($bis . '/' . $teil, '/'); ?>
            <li class="breadcrumb-item"><?php if ($bis === $path): ?><span aria-current="page"><?= e($teil) ?></span><?php else: ?><a href="<?= $ordner($bis) ?>"><?= e($teil) ?></a><?php endif; ?></li>
        <?php endforeach; ?>
    </ol></nav>
    <?php if (isset($file['content'])): ?>
        <form class="card mb-3" method="post" action="<?= e($base) ?>/file">
            <?= csrf_field() ?><input type="hidden" name="path" value="<?= e($path) ?>">
            <div class="card-body">
                <label class="visually-hidden" for="steam-content"><?= e(basename($path)) ?></label>
                <textarea class="form-control font-monospace mb-2" id="steam-content" name="content" rows="20" spellcheck="false" autocapitalize="none"><?= e("\n" . $file['content']) ?></textarea>
                <p class="small text-secondary"><?= e(t('steam.file_hint')) ?></p>
                <button class="btn btn-primary" type="submit"><?= e(t('common.save')) ?></button>
                <a class="btn sv-chip" href="<?= $ordner(dirname($path) === '.' ? '' : dirname($path)) ?>"><?= e(t('common.cancel')) ?></a>
            </div>
        </form>
    <?php else: ?>
        <?php if ($path === ''): ?><p class="small text-secondary"><?= e(t('steam.files_intro')) ?> <a href="<?= $ordner($spiel['config']) ?>"><code><?= e($spiel['config']) ?></code></a></p><?php endif; ?>
        <div class="card mb-3"><div class="list-group list-group-flush">
            <?php foreach ($file['entries'] as $e): ?>
                <a class="list-group-item list-group-item-action d-flex align-items-center gap-3" href="<?= $ordner(ltrim($path . '/' . $e['name'], '/')) ?>">
                    <?= icon($e['dir'] ? 'folder' : 'file', 'text-secondary flex-shrink-0') ?><span class="min-w-0 flex-grow-1 text-break"><?= e($e['name']) ?></span>
                    <span class="small text-secondary text-nowrap"><?= $e['dir'] ? '' : e(bytes_text($e['size'])) ?></span>
                </a>
            <?php endforeach; ?>
            <?php if ($file['entries'] === []): ?><div class="list-group-item text-secondary"><?= e(t('steam.files_empty')) ?></div><?php endif; ?>
        </div></div>
    <?php endif; ?>
<?php else: ?>
    <p><a href="<?= $ordner('') ?>"><?= e(t('steam.files_back')) ?></a></p>
<?php endif; ?>

<?php elseif ($tab === 'settings'): ?>
<form method="post" action="<?= e($base) ?>" class="card mb-4">
    <?= csrf_field() ?>
    <div class="card-body">
        <?= View::partial('steam/fields', ['game' => $game, 'new' => false, 'total' => $state['memory'] ?? 0,
            'v' => $server['values'] + ['name' => $server['name'], 'memory_mb' => $server['memory_mb'], 'cpu' => $server['cpu'], 'port' => $m['port'] ?? $spiel['port']]]) ?>
        <p class="small text-secondary mt-3"><?= e(t('steam.save_hint')) ?></p>
        <button class="btn btn-primary" type="submit"<?= $frei ? '' : ' disabled' ?>><?= e(t('common.save')) ?></button>
    </div>
</form>
<section class="card border-danger-subtle">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('steam.delete')) ?></h2></div>
    <form method="post" action="<?= e($base) ?>/delete" class="card-body">
        <?= csrf_field() ?>
        <p class="text-secondary"><?= e(t('steam.delete_intro')) ?></p>
        <label class="form-label" for="steam-confirm"><?= e(t('steam.confirm_name', ['name' => $server['name']])) ?></label>
        <input class="form-control mb-3" id="steam-confirm" name="confirm" autocomplete="off" required>
        <button class="btn btn-outline-danger" type="submit"<?= $m !== null && $m['busy'] ? ' disabled' : '' ?>><?= e(t('steam.delete')) ?></button>
    </form>
</section>
<?php endif; ?>
