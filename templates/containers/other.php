<?php
/** @var array<string, mixed> $c Zeile aus DockerApps::overview() @var string $error @var string $log */
use Sernuvio\Core\View;

$an = in_array($c['state'], ['running', 'restarting'], true);
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3">
    <div class="min-w-0">
        <h1 class="h4 mb-1 d-flex flex-wrap align-items-center gap-2 text-break"><?= e($c['name']) ?> <span class="fs-6"><?= View::partial('containers/status', ['state' => $an || $c['state'] === 'paused' ? $c['state'] : 'stopped']) ?></span></h1>
        <p class="text-secondary sv-mono small text-break mb-0"><?= e($c['image']) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php foreach ($an ? ['restart' => 'refresh', 'stop' => 'pause'] : ['start' => 'play'] as $aktion => $symbol): ?>
            <form method="post" action="/containers/other"><?= csrf_field() ?><input type="hidden" name="name" value="<?= e($c['name']) ?>"><input type="hidden" name="action" value="<?= $aktion ?>">
                <button class="btn btn-sm <?= $aktion === 'start' ? 'btn-primary' : 'sv-chip' ?> d-inline-flex align-items-center gap-2" type="submit"><?= icon($symbol) ?><?= e(t('docker.action_' . $aktion)) ?></button></form>
        <?php endforeach; ?>
    </div>
</div>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<div class="alert alert-info" role="note"><?= e(t('ct.other_hint')) ?></div>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('docker.journal')) ?></h2></div>
    <div class="card-body"><?php if (trim($log) === ''): ?><p class="text-secondary mb-0"><?= e(t('ct.log_empty')) ?></p><?php else: ?><pre class="sv-job-log mb-0" tabindex="0"><?= e(rtrim($log)) ?></pre><?php endif; ?></div>
</section>
