<?php
/**
 * @var array<string, mixed> $container @var array<string, mixed> $values
 * @var array<string, mixed> $z siehe Containers::state()
 * @var string $error @var string $log @var string $host
 */
use Sernuvio\Core\Containers;
use Sernuvio\Core\View;

$base = '/containers/' . (int) $container['id'];
$live = $z['live'];
$an = in_array($z['state'], ['running', 'restarting'], true);
$knopf = static fn (string $aktion, string $klasse, string $symbol): string => '<form method="post" action="' . e($base) . '/power">' . csrf_field()
    . '<input type="hidden" name="action" value="' . $aktion . '"><button class="btn btn-sm ' . $klasse . ' d-inline-flex align-items-center gap-2" type="submit">' . icon($symbol) . e(t($aktion === 'update' ? 'ct.update' : 'docker.action_' . $aktion)) . '</button></form>';
try {
    $ports = Containers::spec($values)['ports'];
} catch (RuntimeException) {
    $ports = [];
}
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3"<?= $z['busy'] ? ' data-sv-poll="4"' : '' ?>>
    <div class="min-w-0">
        <h1 class="h4 mb-1 d-flex flex-wrap align-items-center gap-2"><?= e($container['name']) ?> <span class="fs-6"><?= View::partial('containers/status', ['state' => $z['state']]) ?></span></h1>
        <p class="text-secondary sv-mono small text-break mb-0"><?= e($container['image']) ?></p>
    </div>
    <?php if (!$z['busy'] && $z['state'] !== 'unknown'): ?>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($an): ?><?= $knopf('restart', 'sv-chip', 'refresh') ?><?= $knopf('stop', 'sv-chip', 'pause') ?><?php elseif ($live !== null): ?><?= $knopf('start', 'btn-primary', 'play') ?><?php endif; ?>
        <?= $knopf('update', 'sv-chip', 'download') ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<?php if ($z['busy']): ?>
    <div class="alert alert-info d-flex gap-2" role="status"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('ct.busy')) ?></span></div>
<?php elseif ($z['error'] !== ''): ?>
    <div class="alert alert-danger" role="alert">
        <p class="fw-medium mb-1"><?= e(t($z['kept'] ? 'ct.failed_kept' : 'ct.failed')) ?></p>
        <pre class="sv-job-log mb-0"><?= e($z['error']) ?></pre>
    </div>
<?php elseif ($z['state'] === 'restarting'): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('ct.restarting_hint')) ?></div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <?php foreach ([
        [t('monitor.cpu'), $an ? (string) $live['cpu'] : '', ''],
        [t('monitor.memory'), $an ? explode(' / ', (string) $live['memory'])[0] : '', t('steam.of', ['value' => bytes_text((int) $values['memory'] * 1048576)])],
        [t('docker.state'), (string) ($live['status'] ?? ''), ''],
    ] as [$titel, $wert, $dazu]): ?>
        <div class="col-6 col-lg-4"><div class="card h-100"><div class="card-body"><div class="small text-secondary"><?= e($titel) ?></div><div class="fs-6 fw-medium text-break"><?= e($wert !== '' ? $wert : '–') ?></div><div class="small text-secondary"><?= e($dazu) ?></div></div></div></div>
    <?php endforeach; ?>
</div>

<?php if ($ports !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('ct.reach')) ?></h2></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($ports as $p): ?>
            <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                <code class="text-break"><?= e(($p['public'] ? $host : '127.0.0.1') . ':' . $p['host'] . ($p['proto'] === 'udp' ? ' (UDP)' : '')) ?></code>
                <span class="small text-secondary"><?= e(t($p['public'] ? 'ct.port_public' : 'ct.port_local', ['port' => (string) $p['container']])) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
    <div class="card-footer bg-transparent small text-secondary"><?= e(t('ct.reach_hint')) ?></div>
</section>
<?php elseif (($z['job']['exposes'] ?? []) !== []): ?>
    <div class="alert alert-info" role="note"><?= e(t('ct.exposes', ['ports' => implode(', ', array_map(strval(...), $z['job']['exposes']))])) ?></div>
<?php endif; ?>

<section class="card mb-4" id="ct-log">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between gap-3">
        <h2 class="h5 mb-0"><?= e(t('docker.journal')) ?></h2>
        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2" href="<?= e($base) ?>"><?= icon('refresh') ?><?= e(t('steam.reload')) ?></a>
    </div>
    <div class="card-body"><?php if (trim($log) === ''): ?><p class="text-secondary mb-0"><?= e(t('ct.log_empty')) ?></p><?php else: ?><pre class="sv-job-log mb-0" tabindex="0"><?= e(rtrim($log)) ?></pre><?php endif; ?></div>
</section>

<form class="card mb-4" method="post" action="<?= e($base) ?>">
    <?= csrf_field() ?>
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('docker.settings')) ?></h2></div>
    <div class="card-body">
        <?= View::partial('containers/fields', ['v' => $values]) ?>
        <p class="small text-secondary mt-3"><?= e(t('ct.save_hint')) ?></p>
        <button class="btn btn-primary" type="submit"<?= $z['busy'] ? ' disabled' : '' ?>><?= e(t('common.save')) ?></button>
    </div>
</form>

<section class="card border-danger-subtle">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('ct.delete')) ?></h2></div>
    <form method="post" action="<?= e($base) ?>/delete" class="card-body">
        <?= csrf_field() ?>
        <p class="text-secondary"><?= e(t('ct.delete_intro')) ?></p>
        <label class="form-label" for="ct-confirm"><?= e(t('steam.confirm_name', ['name' => $container['name']])) ?></label>
        <input class="form-control mb-3" id="ct-confirm" name="confirm" autocomplete="off" required>
        <button class="btn btn-outline-danger" type="submit"<?= $z['busy'] ? ' disabled' : '' ?>><?= e(t('ct.delete')) ?></button>
    </form>
</section>
