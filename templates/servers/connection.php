<?php
/**
 * Verbindung zu einem Server prüfen, reparieren und den Server entfernen.
 *
 * @var array{id: int, name: string, address: string, joined: bool, public_ip: string} $server
 * @var bool $hosting als Hosting-Server eingetragen
 * @var list<array{step: string, state: string, text: string}> $checks
 * @var array{websites: int, users: int, copies: int} $usage
 * @var string $endpoint Adresse dieses Servers
 */
$symbol = ['ok' => ['ok', 'text-success-emphasis'], 'fail' => ['warn', 'text-danger-emphasis'], 'skip' => ['info', 'text-secondary']];
$fehler = in_array('fail', array_column($checks, 'state'), true);
$ziel = '/servers/' . $server['id'];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1 text-break"><?= e($server['name']) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('servers.private_address') . ' ' . $server['address']) ?></p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($ziel) ?>/connection"><?= icon('refresh') ?><?= e(t('cluster_join.check_again')) ?></a>
</div>

<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('cluster_join.connection')) ?></h2></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($checks as $c): ?>
            <li class="list-group-item d-flex gap-3 py-3">
                <?= icon($symbol[$c['state']][0], $symbol[$c['state']][1] . ' flex-shrink-0 mt-1') ?>
                <span class="min-w-0"><span class="fw-medium d-block"><?= e(t('cluster_join.step_' . $c['step'])) ?></span>
                    <span class="small text-secondary text-break"><?= e($c['state'] === 'skip' ? t('cluster_join.skipped') : $c['text']) ?></span></span>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if ($fehler && $server['joined']): ?>
        <div class="card-body border-top">
            <p><?= e(t('cluster_join.repair_hint')) ?></p>
            <form method="post" action="<?= e($ziel) ?>/connection"><?= csrf_field() ?><button class="btn btn-primary" type="submit" name="action" value="repair"><?= e(t('cluster_join.repair')) ?></button></form>
            <p class="mt-3 mb-1"><?= e(t('cluster_join.repair_there')) ?></p>
            <pre class="sv-mono small border rounded p-3 mb-0 text-break" style="white-space: pre-wrap">sudo sernuvio-cluster --repair=<?= e($endpoint) ?></pre>
        </div>
    <?php endif; ?>
</section>

<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('cluster_join.details')) ?></h2></div>
    <div class="card-body">
        <form method="post" action="<?= e($ziel) ?>/connection">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="server-name"><?= e(t('cluster_join.name')) ?></label>
                    <input class="form-control" id="server-name" name="name" value="<?= e($server['name']) ?>" maxlength="120" required>
                </div>
                <?php if ($hosting): ?>
                <div class="col-md-6">
                    <label class="form-label" for="server-ip"><?= e(t('servers.public_address')) ?></label>
                    <input class="form-control" id="server-ip" name="public_ip" value="<?= e($server['public_ip']) ?>" required>
                    <div class="form-text"><?= e(t('cluster_join.public_ip_hint')) ?></div>
                </div>
                <?php endif; ?>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><?= e(t('common.save')) ?></button>
        </form>
    </div>
</section>

<section class="card border-danger-subtle mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('cluster_join.remove')) ?></h2></div>
    <div class="card-body">
        <?php if (array_sum($usage) > 0): ?>
            <p class="mb-0"><?= e(t('cluster_join.in_use', array_map(strval(...), $usage))) ?></p>
        <?php else: ?>
        <p><?= e(t($server['joined'] ? 'cluster_join.remove_hint' : 'cluster_join.remove_hint_manual')) ?></p>
        <form method="post" action="<?= e($ziel) ?>/remove">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-6">
                    <label class="form-label" for="remove-name"><?= e(t('cluster_join.remove_name', ['name' => $server['name']])) ?></label>
                    <input class="form-control" id="remove-name" name="confirm" required autocomplete="off">
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="remove-password"><?= e(t('account.current_password')) ?></label>
                    <input class="form-control" id="remove-password" type="password" name="current_password" required autocomplete="current-password">
                </div>
            </div>
            <button class="btn btn-outline-danger mt-3" type="submit"><?= e(t('cluster_join.remove')) ?></button>
        </form>
        <?php endif; ?>
    </div>
</section>
