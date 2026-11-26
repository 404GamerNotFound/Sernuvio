<?php
declare(strict_types=1);

use Sernuvio\Core\ClusterSetup;

$path = '/settings/system/cluster';
$extension = $existingServers !== [];
$title = $extension ? t('cluster_setup.extend_title') : t('cluster_setup.title');
$steps = $extension ? [
    'servers' => t('cluster_setup.add_server'),
    'review' => t('cluster_setup.review'),
] : [
    'servers' => t('cluster_setup.servers'),
    'infrastructure' => t('cluster_setup.infrastructure'),
    'review' => t('cluster_setup.review'),
];

$field = static function (string $name, string $id, string $label, string $value, ?string $error, array $options = []): void {
    $type = $options['type'] ?? 'text';
    $hint = $options['hint'] ?? '';
    $describedBy = $error !== null ? $id . '-error' : ($hint !== '' ? $id . '-hint' : '');
    ?>
    <label class="form-label" for="<?= e($id) ?>"><?= e($label) ?></label>
    <input class="form-control<?= $error !== null ? ' is-invalid' : '' ?>" id="<?= e($id) ?>" name="<?= e($name) ?>"
           type="<?= e($type) ?>" value="<?= e($value) ?>" required
           <?= $type === 'number' ? 'min="1" max="65535"' : 'maxlength="' . (int) ($options['max'] ?? 255) . '"' ?>
           <?= $describedBy !== '' ? 'aria-describedby="' . e($describedBy) . '"' : '' ?>
           <?= $error !== null ? 'aria-invalid="true"' : '' ?>
           <?= isset($options['placeholder']) ? 'placeholder="' . e($options['placeholder']) . '"' : '' ?>
           autocomplete="off" spellcheck="false">
    <?php if ($error !== null): ?>
        <div class="invalid-feedback" id="<?= e($id . '-error') ?>"><?= e(t($error)) ?></div>
    <?php elseif ($hint !== ''): ?>
        <div class="form-text" id="<?= e($id . '-hint') ?>"><?= e($hint) ?></div>
    <?php endif; ?>
    <?php
};

$copyCommand = static function (string $command): void {
    ?>
    <div class="d-flex align-items-start gap-2 my-2">
        <pre class="sv-output flex-grow-1 mb-0"><?= e($command) ?></pre>
        <button type="button" class="btn btn-sm sv-chip flex-shrink-0"
                data-sv-copy="<?= e($command) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
    </div>
    <?php
};
?>
<div class="mb-3">
    <h1 class="h4 mb-1"><?= e($title) ?></h1>
    <p class="text-secondary mb-0"><?= e($extension ? t('cluster_setup.extend_intro') : t('cluster_setup.intro')) ?></p>
    <a class="btn sv-chip mt-2" href="/settings/system/sync"><?= e(t('website_sync.server_setup')) ?></a>
</div>

<ol class="nav nav-pills gap-2 mb-4" aria-label="<?= e($title) ?>">
    <?php foreach ($steps as $key => $label): ?>
        <li class="nav-item">
            <span class="nav-link<?= $key === $step ? ' active' : ' text-secondary' ?>"
                <?= $key === $step ? 'aria-current="step"' : '' ?>><?= e($label) ?></span>
        </li>
    <?php endforeach; ?>
</ol>

<?php if ($errors !== []): ?>
    <p class="alert alert-danger" role="alert"><?= e(t('cluster_setup.correct_fields')) ?></p>
<?php endif; ?>

<?php if ($step === 'servers'): ?>
    <?php if ($extension): ?>
        <details class="mb-3">
            <summary><?= e(t('cluster_setup.existing_servers', ['count' => count($existingServers)])) ?></summary>
            <ul class="mt-2 mb-0">
                <?php foreach ($existingServers as $existing): ?>
                    <li><?= e($existing['name']) ?> · <code><?= e($existing['id']) ?></code> · <?= e($existing['address']) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    <?php else: ?>
        <p class="text-secondary"><?= e(t('cluster_setup.servers_hint')) ?></p>
    <?php endif; ?>
    <form method="post" action="<?= e($path) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="step" value="servers">
        <?php foreach ($servers as $index => $server): ?>
            <fieldset class="card p-3 mb-3">
                <legend class="h6 mb-3"><?= e(t('cluster_setup.node', ['number' => count($existingServers) + $index + 1])) ?></legend>
                <div class="w-100">
                    <div class="row g-3">
                        <div class="col-12 col-md-4">
                            <?php $field("servers[$index][id]", "server-id-$index", t('cluster_setup.server_id'),
                                $server['id'], $errors[$index]['id'] ?? null, ['max' => 63]); ?>
                        </div>
                        <div class="col-12 col-md-4">
                            <?php $field("servers[$index][name]", "server-name-$index", t('cluster_setup.server_name'),
                                $server['name'], $errors[$index]['name'] ?? null, ['max' => 120]); ?>
                        </div>
                        <div class="col-12 col-md-4">
                            <?php $field("servers[$index][address]", "server-address-$index", t('cluster_setup.origin_address'),
                                $server['address'], $errors[$index]['address'] ?? null, ['max' => 45, 'placeholder' => '10.42.0.11']); ?>
                        </div>
                        <div class="col-6 col-md-4">
                            <?php $field("servers[$index][web_port]", "web-port-$index", t('cluster_setup.web_port'),
                                $server['web_port'], $errors[$index]['web_port'] ?? null, ['type' => 'number']); ?>
                        </div>
                        <div class="col-6 col-md-4">
                            <?php $field("servers[$index][panel_port]", "panel-port-$index", t('cluster_setup.panel_port'),
                                $server['panel_port'], $errors[$index]['panel_port'] ?? null, ['type' => 'number']); ?>
                        </div>
                    </div>
                </div>
            </fieldset>
        <?php endforeach; ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if (!$extension): ?>
                <button class="btn sv-chip" type="submit" name="resize" value="add" formnovalidate><?= e(t('cluster_setup.add_server')) ?></button>
                <?php if (count($servers) > ClusterSetup::MIN_SERVERS): ?>
                    <button class="btn sv-chip" type="submit" name="resize" value="remove" formnovalidate><?= e(t('cluster_setup.remove_last')) ?></button>
                <?php endif; ?>
            <?php endif; ?>
            <button class="btn btn-primary" type="submit"><?= e(t('cluster_setup.next')) ?></button>
        </div>
    </form>
<?php elseif ($step === 'infrastructure'): ?>
    <div class="card mb-3">
        <div class="card-body">
            <form method="post" action="<?= e($path) ?>" class="row g-3">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="infrastructure">
                <div class="col-12 col-lg-6">
                    <?php $field('infrastructure[panel_device]', 'panel-device', t('cluster_setup.panel_device'),
                        $infrastructure['panel_device'], $errors['panel_device'] ?? null, ['hint' => t('cluster_setup.device_hint'), 'max' => 4096]); ?>
                </div>
                <div class="col-12 col-lg-6">
                    <?php $field('infrastructure[website_root]', 'website-root', t('cluster_setup.website_root'),
                        $infrastructure['website_root'], $errors['website_root'] ?? null, ['hint' => t('cluster_setup.webroot_hint'), 'max' => 4096]); ?>
                </div>
                <div class="col-12 col-lg-6">
                    <?php $field('infrastructure[panel_host]', 'panel-host', t('cluster_setup.panel_host'),
                        $infrastructure['panel_host'], $errors['panel_host'] ?? null, ['placeholder' => 'panel.example.net', 'max' => 253]); ?>
                </div>
                <div class="col-12 col-lg-6">
                    <?php $field('infrastructure[listen_address]', 'listen-address', t('cluster_setup.listen_address'),
                        $infrastructure['listen_address'], $errors['listen_address'] ?? null, ['hint' => t('cluster_setup.listen_hint'), 'max' => 45]); ?>
                </div>
                <div class="col-12">
                    <?php $field('infrastructure[certificate_dir]', 'certificate-dir', t('cluster_setup.certificate_dir'),
                        $infrastructure['certificate_dir'], $errors['certificate_dir'] ?? null, ['hint' => t('cluster_setup.tls_hint'), 'max' => 4096]); ?>
                </div>
                <div class="col-12 d-flex gap-2">
                    <a class="btn sv-chip" href="<?= e($path) ?>"><?= e(t('cluster_setup.back')) ?></a>
                    <button class="btn btn-primary" type="submit"><?= e(t('cluster_setup.next')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php else: ?>
    <section class="card mb-3" aria-labelledby="cluster-plan">
        <div class="card-body">
            <h2 class="h6" id="cluster-plan"><?= e(t('cluster_setup.plan')) ?></h2>
            <p class="text-secondary"><?= e(t('cluster_setup.download_hint')) ?></p>
            <details class="mb-3">
                <summary><?= e(t('cluster_setup.preview')) ?></summary>
                <pre class="sv-output mt-2 mb-0"><?= e($configJson) ?></pre>
            </details>
            <form method="post" action="<?= e($path) ?>" class="d-flex flex-wrap gap-2">
                <?= csrf_field() ?>
                <input type="hidden" name="step" value="download">
                <a class="btn sv-chip" href="<?= e($path . ($extension ? '' : '?step=infrastructure')) ?>"><?= e(t('cluster_setup.back')) ?></a>
                <button type="submit" class="btn btn-primary"><?= e(t('cluster_setup.download')) ?></button>
            </form>
        </div>
    </section>
    <section class="card mb-3" aria-labelledby="cluster-local-checks">
        <div class="card-body pb-2">
            <h2 class="h6" id="cluster-local-checks"><?= e(t('cluster_setup.local_checks')) ?></h2>
            <p class="text-secondary mb-1"><?= e(t('cluster_setup.local_hint')) ?></p>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($checks as $check): ?>
                <li class="list-group-item d-flex gap-2 align-items-start">
                    <span class="badge mt-1 <?= $check['ok'] ? 'text-bg-success-subtle text-success-emphasis' : 'text-bg-warning-subtle text-warning-emphasis' ?>">
                        <?= e($check['ok'] ? t('settings.state_ok') : t('settings.state_warn')) ?>
                    </span>
                    <div>
                        <div class="fw-medium"><?= e($check['label']) ?></div>
                        <div class="small text-secondary"><?= e($check['status']) ?></div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <section class="card" aria-labelledby="cluster-install">
        <div class="card-body">
            <h2 class="h6" id="cluster-install"><?= e(t('cluster_setup.activate')) ?></h2>
            <ol class="ps-3 mb-0">
                <li class="mb-3"><?= e($extension ? t('cluster_setup.extend_prepare') : t('cluster_setup.prepare')) ?> <code>deploy/cluster.md</code></li>
                <li class="mb-3"><?= e(t('cluster_setup.check_each')) ?>
                    <?php $copyCommand('php bin/cluster-setup.php --check cluster.json'); ?>
                </li>
                <?php if ($extension): ?>
                    <li class="mb-3"><?= e(t('cluster_setup.extend_active')) ?>
                        <?php $copyCommand('sudo php bin/cluster-setup.php --extend cluster.json active'); ?>
                    </li>
                    <li class="mb-3"><?= e(t('cluster_setup.extend_standby')) ?>
                        <?php $copyCommand('sudo php bin/cluster-setup.php --extend cluster.json standby'); ?>
                    </li>
                    <li class="mb-3"><?= e(t('cluster_setup.extend_new')) ?>
                        <?php $copyCommand('sudo php bin/cluster-setup.php --install cluster.json standby'); ?>
                    </li>
                <?php else: ?>
                    <li class="mb-3"><?= e(t('cluster_setup.install_active')) ?>
                        <?php $copyCommand('sudo php bin/cluster-setup.php --install cluster.json active'); ?>
                    </li>
                    <li class="mb-3"><?= e(t('cluster_setup.install_standby')) ?>
                        <?php $copyCommand('sudo php bin/cluster-setup.php --install cluster.json standby'); ?>
                    </li>
                <?php endif; ?>
                <li><?= e($extension ? t('cluster_setup.extend_finish') : t('cluster_setup.finish')) ?>
                    <?php if (!$extension): ?>
                        <?php $copyCommand('php bin/migrate.php'); ?>
                    <?php endif; ?>
                    <details class="mt-2">
                        <summary><?= e(t('cluster_setup.deployment_exports')) ?></summary>
                        <?php
                        $exportCommands = ['php bin/cluster.php --haproxy > sernuvio-haproxy.cfg'];
                        foreach ($servers as $server) {
                            $id = $server['id'];
                            $exportCommands[] = "php bin/cluster.php --vhosts=$id > sernuvio-$id.conf";
                        }
                        $copyCommand(implode("\n", $exportCommands));
                        ?>
                    </details>
                </li>
            </ol>
        </div>
    </section>
<?php endif; ?>
