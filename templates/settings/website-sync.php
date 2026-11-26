<?php
declare(strict_types=1);

$renderCommand = static function (string $command): void { ?>
    <div class="d-flex flex-wrap align-items-start gap-2 mb-3">
        <pre class="sv-output flex-grow-1 mb-0 text-wrap text-break"><?= e($command) ?></pre>
        <button class="btn btn-sm sv-chip" type="button" data-sv-copy="<?= e($command) ?>"
                data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
    </div>
<?php };
?>
<h1 class="h4 mb-2"><?= e(t('website_sync.server_setup')) ?></h1>
<?php
$role = $topology['source'] && $topology['target'] ? 'both'
    : ($topology['source'] ? 'source' : ($topology['target'] ? 'target' : 'standalone'));
?>
<section class="card mb-4" id="sync-servers">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
            <h2 class="h5 mb-0"><?= e(t('website_sync.topology')) ?></h2>
            <a class="btn btn-sm sv-chip" href="/monitor#sync-peer-metrics"><?= e(t('monitor.title')) ?></a>
        </div>
        <ul class="list-group list-group-flush">
            <li class="list-group-item px-0 d-flex flex-wrap align-items-center gap-2">
                <strong><?= e($topology['name']) ?></strong>
                <?php if ($topology['address'] !== null): ?>
                    <span class="text-secondary sv-mono"><?= e($topology['address']) ?></span>
                <?php endif; ?>
                <span class="badge text-bg-primary"><?= e(t('website_sync.role_' . $role)) ?></span>
                <span class="small text-secondary"><?= e(t('website_sync.this_server')) ?></span>
            </li>
            <?php foreach ($topology['peers'] as $server): ?>
                <li class="list-group-item px-0 d-flex flex-wrap align-items-center gap-2">
                    <?= e($server['name']) ?>
                    <span class="text-secondary sv-mono"><?= e($server['address']) ?></span>
                    <span class="badge text-bg-secondary"><?= e(t('website_sync.role_' . $server['role'])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($topology['ha'] !== null): ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('website_sync.ha_' . $topology['ha'])) ?></p>
        <?php elseif ($role !== 'standalone'): ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('website_sync.ha_separate')) ?></p>
        <?php endif; ?>
    </div>
</section>

<details class="card"<?= $role !== 'target' || $error !== '' ? ' open' : '' ?>>
    <summary class="card-header bg-transparent"><?= e(t('website_sync.setup_more')) ?></summary>
    <div class="card-body">
        <p class="text-secondary mb-4"><?= e(t('website_sync.guide_intro')) ?></p>
        <ol class="mb-0">
            <li class="mb-4">
                <h2 class="h5"><?= e(t('website_sync.guide_source')) ?></h2>
                <?php if ($identity === null): ?>
                    <p><?= e(t('website_sync.guide_identity')) ?></p>
                    <?php $renderCommand($identityCommand); ?>
                    <a class="btn sv-chip" href="/settings/system/sync"><?= e(t('website_sync.guide_reload')) ?></a>
                <?php else: ?>
                    <p class="mb-0"><?= e(t('website_sync.guide_identity_ready')) ?></p>
                <?php endif; ?>
            </li>
            <?php if ($identity !== null): ?>
                <li class="mb-4">
                    <h2 class="h5"><?= e(t('website_sync.guide_receiver')) ?></h2>
                    <p><?= e(t('website_sync.guide_receiver_hint')) ?></p>
                    <?php $renderCommand('sudo bash ./deploy/sernuvio-sync receive ZIEL_IP QUELL_IP ' . escapeshellarg($identity)); ?>
                </li>
                <li>
                    <h2 class="h5"><?= e(t('website_sync.guide_verify')) ?></h2>
                    <?php if ($error !== ''): ?>
                        <p class="alert alert-danger" role="alert"><?= e(t($error)) ?></p>
                    <?php endif; ?>
                    <form class="row g-3" method="post" action="/settings/system/sync">
                        <?= csrf_field() ?>
                        <div class="col-12 col-md-5">
                            <label class="form-label" for="sync-name"><?= e(t('website_sync.name')) ?></label>
                            <input class="form-control" id="sync-name" name="name" maxlength="120" value="<?= e($fields['name']) ?>" required>
                        </div>
                        <div class="col-8 col-md-4">
                            <label class="form-label" for="sync-address"><?= e(t('website_sync.address')) ?></label>
                            <input class="form-control sv-mono" id="sync-address" name="address" maxlength="45" value="<?= e($fields['address']) ?>" required>
                        </div>
                        <div class="col-4 col-md-3">
                            <label class="form-label" for="sync-port"><?= e(t('website_sync.port')) ?></label>
                            <input class="form-control" id="sync-port" name="port" type="number" min="1" max="65535" value="<?= e($fields['port']) ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="sync-host-key"><?= e(t('website_sync.host_key')) ?></label>
                            <input class="form-control sv-mono" id="sync-host-key" name="host_key" maxlength="512" value="<?= e($fields['host_key']) ?>" required>
                            <div class="form-text"><?= e(t('website_sync.host_key_hint')) ?></div>
                        </div>
                        <div class="col-12">
                            <button class="btn btn-primary" type="submit"><?= e(t('website_sync.connect')) ?></button>
                        </div>
                    </form>
                </li>
            <?php endif; ?>
        </ol>
    </div>
</details>

<section class="card mt-4" id="cluster-login" aria-labelledby="cluster-login-title">
    <div class="card-body">
        <h2 class="h5" id="cluster-login-title"><?= e(t('cluster_login.title')) ?></h2>
        <?php if ($clusterLoginMode === 'issuer'): ?>
            <p class="small"><?= e(t('cluster_login.issuer_ready')) ?></p>
            <?php if ($clusterLoginTargets !== []): ?>
                <ul class="small">
                    <?php foreach ($clusterLoginTargets as $allowedPanel): ?>
                        <li class="text-break"><?= e($allowedPanel) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <p class="small mb-1"><?= e(t('cluster_login.public_key')) ?></p>
            <?php $renderCommand($clusterLoginPublicKey); ?>
            <a class="btn sv-chip" href="/users"><?= e(t('users.title')) ?></a>
        <?php elseif ($clusterLoginMode === 'target'): ?>
            <p class="small mb-0"><?= e(t('cluster_login.target_ready', ['issuer' => $clusterLoginIssuer])) ?></p>
        <?php else: ?>
            <p class="small mb-0"><?= e(t('cluster_login.disabled')) ?></p>
        <?php endif; ?>
    </div>
</section>
