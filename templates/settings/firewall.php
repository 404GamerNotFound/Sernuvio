<?php
/**
 * Eigene Firewall-Regeln.
 *
 * @var bool $available
 * @var list<array<string, mixed>> $rules
 * @var array{backend: ?string, lines: list<string>, error: string} $status
 * @var array<string, array{0: string, 1: string}> $services
 * @var string $clientIp
 */
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('firewall.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('firewall.intro')) ?></p>
</div>

<?php if (!$available): ?>
    <div class="alert alert-warning"><?= e(t('firewall.not_installed')) ?></div>
<?php elseif ($status['backend'] === null): ?>
    <div class="alert alert-warning"><?= e($status['error'] !== '' ? $status['error'] : t('firewall.no_backend')) ?></div>
<?php endif; ?>

<?php if (\Sernuvio\Core\SshGuard::restrictedToVpn()): ?>
    <div class="alert alert-info"><?= e(t('ssh.vpn_notice')) ?> <a href="/settings/system/ssh"><?= e(t('ssh.title')) ?></a></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-12 col-xl-7">
        <section class="card mb-4">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('shield', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('firewall.rules')) ?></span>
                <?php if ($status['backend'] !== null): ?>
                    <span class="badge text-bg-success-subtle text-success-emphasis ms-auto"><?= e($status['backend']) ?></span>
                <?php endif; ?>
            </div>
            <?php if ($rules === []): ?>
                <div class="sv-empty"><?= icon('shield', 'mb-2') ?><p class="mb-0"><?= e(t('firewall.empty')) ?></p></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th><?= e(t('firewall.col_action')) ?></th>
                                <th><?= e(t('firewall.col_source')) ?></th>
                                <th><?= e(t('firewall.col_service')) ?></th>
                                <th><?= e(t('firewall.col_note')) ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rules as $regel): ?>
                                <tr>
                                    <td><span class="badge text-bg-<?= $regel['action'] === 'deny' ? 'danger' : 'success' ?>">
                                        <?= e(t('firewall.action_' . $regel['action'])) ?></span></td>
                                    <td class="sv-mono small"><?= e($regel['source'] === 'any' ? t('firewall.anyone') : ($regel['source'] === 'public' ? t('ports.public') : (string) $regel['source'])) ?></td>
                                    <td class="small">
                                        <?= e(t('firewall.service_' . $regel['service'])) ?>
                                        <?php if ((string) $regel['ports'] !== ''): ?>
                                            <span class="sv-mono text-secondary"><?= e($regel['ports'] . '/' . ($regel['proto'] === 'both' ? 'tcp+udp' : $regel['proto'])) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="small text-secondary"><?= e((string) $regel['note']) ?></td>
                                    <td class="text-end">
                                        <form method="post" action="/settings/system/firewall/<?= (int) $regel['id'] ?>/delete"
                                              data-sv-confirm="<?= e(t('firewall.delete_confirm')) ?>">
                                            <?= csrf_field() ?>
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('common.delete')) ?></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <?php if ($status['lines'] !== []): ?>
            <section class="card">
                <div class="card-header bg-transparent fw-medium"><?= e(t('firewall.current')) ?></div>
                <div class="card-body">
                    <p class="small text-secondary"><?= e(t('firewall.current_hint')) ?></p>
                    <pre class="sv-job-log mb-0"><?= e(implode("\n", $status['lines'])) ?></pre>
                </div>
            </section>
        <?php endif; ?>
    </div>

    <div class="col-12 col-xl-5">
        <form method="post" action="/settings/system/firewall" class="card">
            <?= csrf_field() ?>
            <div class="card-header bg-transparent fw-medium"><?= e(t('firewall.add')) ?></div>
            <div class="card-body">
                <div class="mb-3">
                    <span class="form-label d-block"><?= e(t('firewall.col_action')) ?></span>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="action" id="sv-fw-allow" value="allow" checked>
                        <label class="form-check-label" for="sv-fw-allow"><?= e(t('firewall.action_allow_long')) ?></label>
                    </div>
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="action" id="sv-fw-deny" value="deny">
                        <label class="form-check-label" for="sv-fw-deny"><?= e(t('firewall.action_deny_long')) ?></label>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="sv-fw-source"><?= e(t('firewall.col_source')) ?></label>
                    <input type="text" class="form-control sv-mono" id="sv-fw-source" name="source" maxlength="50"
                           placeholder="203.0.113.7 · 198.51.100.0/24">
                    <div class="form-text"><?= e(t('firewall.source_hint', ['ip' => $clientIp])) ?></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="sv-fw-service"><?= e(t('firewall.col_service')) ?></label>
                    <select class="form-select" id="sv-fw-service" name="service">
                        <?php foreach ($services as $name => [$ports, $proto]): ?>
                            <option value="<?= e($name) ?>"><?= e(t('firewall.service_' . $name)) ?><?= $ports !== '' ? ' (' . e($ports) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-8">
                        <label class="form-label" for="sv-fw-ports"><?= e(t('firewall.ports')) ?></label>
                        <input type="text" class="form-control sv-mono" id="sv-fw-ports" name="ports" maxlength="120" placeholder="8080, 9000-9100">
                    </div>
                    <div class="col-4">
                        <label class="form-label" for="sv-fw-proto"><?= e(t('firewall.proto')) ?></label>
                        <select class="form-select" id="sv-fw-proto" name="proto">
                            <option value="tcp">TCP</option>
                            <option value="udp">UDP</option>
                            <option value="both">TCP+UDP</option>
                        </select>
                    </div>
                    <div class="col-12 form-text mt-1"><?= e(t('firewall.ports_hint')) ?></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="sv-fw-note"><?= e(t('firewall.col_note')) ?></label>
                    <input type="text" class="form-control" id="sv-fw-note" name="note" maxlength="120">
                </div>
                <button type="submit" class="btn btn-primary" <?= $available && $status['backend'] !== null ? '' : 'disabled' ?>><?= e(t('firewall.add_button')) ?></button>
            </div>
            <div class="card-footer bg-transparent small text-secondary"><?= e(t('firewall.footer')) ?></div>
        </form>
    </div>
</div>
