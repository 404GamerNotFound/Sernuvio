<?php
/**
 * @var string $networks
 * @var bool $require2fa
 * @var bool $alerts
 * @var int $threshold
 * @var string $clientIp
 * @var list<string> $adminsWithout2fa
 */
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('security.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('security.subtitle')) ?></p>
    </div>
</div>

<form method="post" action="/settings/system/security" class="card mb-4">
    <?= csrf_field() ?>
    <div class="card-body">
        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('security.networks_heading')) ?></h2>
        <div class="mb-4">
            <label class="form-label" for="admin_networks"><?= e(t('security.networks')) ?></label>
            <textarea class="form-control sv-mono" id="admin_networks" name="admin_networks" rows="4"
                      placeholder="203.0.113.10&#10;10.253.44.0/24&#10;2001:db8::/48"><?= e($networks) ?></textarea>
            <div class="form-text"><?= e(t('security.networks_hint')) ?></div>
            <div class="form-text"><?= e(t('security.your_ip')) ?> <span class="sv-mono"><?= e($clientIp !== '' ? $clientIp : '–') ?></span></div>
        </div>

        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('security.twofa_heading')) ?></h2>
        <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" id="require_admin_2fa" name="require_admin_2fa" value="1"
                   <?= $require2fa ? 'checked' : '' ?>>
            <label class="form-check-label" for="require_admin_2fa"><?= e(t('security.require_2fa')) ?></label>
        </div>
        <p class="small text-secondary"><?= e(t('security.require_2fa_hint')) ?></p>
        <?php if ($adminsWithout2fa !== []): ?>
            <div class="alert alert-warning small mb-4">
                <?= e(t('security.admins_without_2fa')) ?>
                <span class="sv-mono"><?= e(implode(', ', $adminsWithout2fa)) ?></span>
            </div>
        <?php else: ?>
            <p class="small text-success mb-4"><?= e(t('security.all_admins_2fa')) ?></p>
        <?php endif; ?>

        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('security.alerts_heading')) ?></h2>
        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" id="security_alerts" name="security_alerts" value="1"
                   <?= $alerts ? 'checked' : '' ?>>
            <label class="form-check-label" for="security_alerts"><?= e(t('security.alerts')) ?></label>
        </div>
        <div class="row g-3">
            <div class="col-md-4">
                <label class="form-label" for="login_alert_threshold"><?= e(t('security.threshold')) ?></label>
                <input class="form-control" id="login_alert_threshold" name="login_alert_threshold" type="number"
                       min="5" max="100000" value="<?= (int) $threshold ?>">
            </div>
        </div>
        <p class="small text-secondary mt-2 mb-0"><?= e(t('security.alerts_hint')) ?></p>
    </div>
    <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"><?= e(t('security.save')) ?></button>
        <a class="btn sv-chip" href="/settings/system/notifications"><?= e(t('notifications.title')) ?></a>
        <a class="btn sv-chip" href="/settings/system/firewall"><?= e(t('firewall.title')) ?></a>
        <a class="btn sv-chip" href="/settings/system/ports"><?= e(t('ports.title')) ?></a>
        <a class="btn sv-chip" href="/settings/system/ssh"><?= e(t('ssh.title')) ?></a>
    </div>
</form>

<div class="card">
    <div class="card-body small text-secondary">
        <div class="fw-semibold text-body mb-1"><?= e(t('security.rescue_heading')) ?></div>
        <?= e(t('security.rescue')) ?>
        <div class="sv-mono mt-1">php bin/security.php --clear-admin-networks</div>
    </div>
</div>
