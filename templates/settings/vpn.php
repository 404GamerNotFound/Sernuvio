<?php
/**
 * Geräte von Administratoren im VPN des Verbunds.
 *
 * @var ?array{tools: bool, cluster: ?array{dev: string, nets: list<string>}, active: bool, firewalld: bool, port: int, subnet: string,
 *             nets: list<string>, outdated: bool,
 *             devices: list<array{id: string, name: string, owner: int, owner_name: string, ip: string, created: int, seen: int}>} $state
 * @var string $error
 * @var array<string, string> $servers
 * @var string $endpoint
 * @var list<string> $adminNetworks
 * @var ?array{name: string, config: string, own_key: bool} $created
 */
use Sernuvio\Core\QrCode;

$datei = $created === null ? '' : (trim(substr((string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $created['name']), 0, 12), '-') ?: 'sernuvio') . '.conf';
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('vpn.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('vpn.intro')) ?></p>
</div>

<?php if ($state === null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
    <?php return; ?>
<?php endif; ?>

<?php if ($created !== null): ?>
    <section class="card border-success mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('vpn.created_title', ['name' => $created['name']])) ?></div>
        <div class="card-body">
            <p><?= e(t($created['own_key'] ? 'vpn.created_own_key' : 'vpn.created_once')) ?></p>
            <div class="row g-4">
                <?php if (!$created['own_key']): ?>
                    <div class="col-12 col-md-auto">
                        <div style="width: 260px; max-width: 100%"><?= QrCode::svg($created['config'], t('vpn.qr_label')) ?></div>
                        <p class="small text-secondary mt-2 mb-0"><?= e(t('vpn.qr_hint')) ?></p>
                    </div>
                <?php endif; ?>
                <div class="col-12 col-md">
                    <pre class="sv-mono small border rounded p-3 mb-3 text-break" style="white-space: pre-wrap"><?= e($created['config']) ?></pre>
                    <a class="btn btn-primary btn-sm" download="<?= e($datei) ?>"
                       href="data:application/octet-stream;base64,<?= e(base64_encode($created['config'])) ?>"><?= e(t('vpn.download')) ?></a>
                    <button type="button" class="btn btn-sm sv-chip" data-sv-copy="<?= e($created['config']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                    <p class="small text-secondary mt-3 mb-0"><?= e(t('vpn.import_hint')) ?></p>
                </div>
            </div>
        </div>
    </section>
<?php endif; ?>

<?php if ($state['outdated']): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('vpn.outdated')) ?></div>
<?php endif; ?>
<?php if ($adminNetworks !== [] && $state['subnet'] !== '' && !in_array($state['subnet'], $adminNetworks, true)): ?>
    <div class="alert alert-info" role="alert"><?= e(t('vpn.admin_networks', ['net' => $state['subnet']])) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-12 col-xl-7">
        <section class="card">
            <div class="card-header bg-transparent d-flex justify-content-between gap-2">
                <span class="fw-medium"><?= e(t('vpn.devices')) ?></span>
                <?php if ($state['devices'] !== []): ?>
                    <span class="badge text-bg-<?= $state['active'] ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>">
                        <?= e(t($state['active'] ? 'vpn.running' : 'vpn.stopped')) ?>
                    </span>
                <?php endif; ?>
            </div>
            <?php if ($state['devices'] === []): ?>
                <div class="card-body text-secondary"><?= e(t('vpn.empty')) ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($state['devices'] as $geraet): ?>
                        <div class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <div>
                                <div class="fw-medium text-break"><?= e($geraet['name']) ?></div>
                                <div class="small text-secondary">
                                    <?= e($geraet['owner_name']) ?> · <span class="sv-mono"><?= e($geraet['ip']) ?></span> ·
                                    <?= e($geraet['seen'] > 0 ? t('vpn.seen', ['time' => date('Y-m-d H:i', $geraet['seen'])]) : t('vpn.never_seen')) ?>
                                </div>
                            </div>
                            <form method="post" action="/settings/system/vpn/<?= e($geraet['id']) ?>/delete"
                                  data-sv-confirm="<?= e(t('vpn.remove_confirm', ['name' => $geraet['name']])) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('vpn.remove')) ?></button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($state['cluster'] !== null): ?>
            <section class="card mt-4">
                <div class="card-header bg-transparent fw-medium"><?= e(t('vpn.reach_title')) ?></div>
                <ul class="list-group list-group-flush">
                    <?php if ($state['subnet'] !== ''): ?>
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span><?= e(t('vpn.this_server')) ?></span>
                            <span class="sv-mono small"><?= e((string) preg_replace('#\.0/24$#', '.1', $state['subnet'])) ?></span>
                        </li>
                    <?php endif; ?>
                    <?php foreach ($servers as $adresse => $name): ?>
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span class="text-break"><?= e($name) ?></span><span class="sv-mono small"><?= e($adresse) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div class="card-body small text-secondary"><?= e(t('vpn.reach_hint', ['nets' => implode(', ', $state['cluster']['nets'])])) ?></div>
            </section>
        <?php endif; ?>
    </div>

    <div class="col-12 col-xl-5">
        <section class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('vpn.add_title')) ?></div>
            <?php $grund = !$state['tools'] ? 'no_tools' : ($state['firewalld'] ? 'firewalld' : ($state['cluster'] === null ? 'no_cluster' : '')); ?>
            <?php if ($grund !== ''): ?>
                <div class="card-body text-secondary"><?= e(t('vpn.error.' . $grund)) ?></div>
            <?php else: ?>
                <form class="card-body" method="post" action="/settings/system/vpn">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label small" for="sv-vpn-name"><?= e(t('vpn.name')) ?></label>
                        <input class="form-control form-control-sm" id="sv-vpn-name" name="name" maxlength="60" required placeholder="<?= e(t('vpn.name_example')) ?>">
                    </div>
                    <div class="mb-3">
                        <label class="form-label small" for="sv-vpn-endpoint"><?= e(t('vpn.endpoint')) ?></label>
                        <input class="form-control form-control-sm sv-mono" id="sv-vpn-endpoint" name="endpoint" maxlength="253" required value="<?= e($endpoint) ?>">
                        <div class="form-text"><?= e(t('vpn.endpoint_hint', ['port' => (string) $state['port']])) ?></div>
                    </div>
                    <details class="mb-3">
                        <summary class="small"><?= e(t('vpn.own_key')) ?></summary>
                        <label class="form-label small mt-2" for="sv-vpn-key"><?= e(t('vpn.public_key')) ?></label>
                        <input class="form-control form-control-sm sv-mono" id="sv-vpn-key" name="public_key" maxlength="44" autocomplete="off" spellcheck="false">
                        <div class="form-text"><?= e(t('vpn.own_key_hint')) ?></div>
                    </details>
                    <div class="mb-3">
                        <label class="form-label small" for="sv-vpn-password"><?= e(t('ssh.password')) ?></label>
                        <input type="password" class="form-control form-control-sm" id="sv-vpn-password" name="current_password" autocomplete="current-password" required>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t('vpn.add')) ?></button>
                </form>
            <?php endif; ?>
        </section>
    </div>
</div>
