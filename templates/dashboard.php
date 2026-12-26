<?php
use Sernuvio\Core\Auth;
use Sernuvio\Core\View;

$tiles = [
    ['value' => $websiteCount, 'label' => t('dashboard.websites'), 'icon' => 'websites',
        'url' => '/websites', 'tone' => 'primary'],
    ['value' => $credentialCount, 'label' => t('dashboard.credentials'), 'icon' => 'credentials',
        'url' => '/credentials', 'tone' => 'warning'],
    ['value' => $sslCount, 'label' => t('dashboard.ssl_active'), 'icon' => 'ssl',
        'url' => null, 'tone' => 'success'],
];

if ($userCount !== null) {
    $tiles[] = ['value' => $userCount, 'label' => t('dashboard.users'), 'icon' => 'users',
        'url' => '/users', 'tone' => 'info'];
}
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('dashboard.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('dashboard.greeting', ['name' => Auth::user()['name'] ?? ''])) ?></p>
    </div>
</div>

<?php if ($usageNotice ?? false): ?>
    <p class="small text-secondary"><?= e(t('usage_report.notice')) ?> <a href="/settings/license"><?= e(t('usage_report.notice_link')) ?></a></p>
<?php endif; ?>
<?php if ($alerts !== []): ?>
    <div class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('alerts.title')) ?></div>
        <ul class="list-group list-group-flush">
            <?php foreach (array_slice($alerts, 0, 8) as $alert): ?>
                <li class="list-group-item d-flex align-items-start gap-2">
                    <span class="sv-light mt-2 flex-shrink-0 bg-<?= $alert['level'] === 'high' ? 'danger' : 'warning' ?>" aria-hidden="true"></span>
                    <div class="min-w-0">
                        <a class="text-decoration-none" href="<?= e($alert['path']) ?>"><?= e($alert['title']) ?></a>
                        <?php if ($alert['detail'] !== ''): ?>
                            <div class="small text-secondary text-truncate"><?= e($alert['detail']) ?></div>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
            <?php if (count($alerts) > 8): ?>
                <li class="list-group-item small text-secondary"><?= e(t('alerts.more', ['count' => count($alerts) - 8])) ?></li>
            <?php endif; ?>
        </ul>
    </div>
<?php endif; ?>

<div class="row g-3 mb-4">
    <?php foreach ($tiles as $tile): ?>
        <div class="col-6 col-xl-3">
            <div class="card sv-site-card">
                <div class="card-body d-flex align-items-center gap-3">
                    <span class="sv-icon-box bg-<?= e($tile['tone']) ?>-subtle text-<?= e($tile['tone']) ?>">
                        <?= icon($tile['icon']) ?>
                    </span>
                    <div class="min-w-0">
                        <div class="sv-stat-value"><?= (int) $tile['value'] ?></div>
                        <?php if ($tile['url'] !== null): ?>
                            <a class="small text-decoration-none" href="<?= e($tile['url']) ?>"><?= e($tile['label']) ?></a>
                        <?php else: ?>
                            <div class="small text-secondary"><?= e($tile['label']) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<?php if (($care['wp_sites'] ?? 0) > 0 || ($care['malware'] ?? 0) > 0 || ($care['lights'] ?? null) !== null): ?>
    <div class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('dashboard.care')) ?></div>
        <div class="card-body d-flex flex-wrap gap-4">
            <?php if (($care['lights'] ?? null) !== null): ?>
                <a class="d-flex align-items-center gap-2 text-decoration-none" href="/security-audit">
                    <?php foreach (['red' => 'danger', 'yellow' => 'warning', 'green' => 'success'] as $licht => $ton): ?>
                        <span class="sv-light bg-<?= $ton ?>" aria-hidden="true"></span><span class="me-2"><?= (int) $care['lights'][$licht] ?></span>
                    <?php endforeach; ?>
                    <span class="small"><?= e(t('nav.security_audit')) ?></span>
                </a>
            <?php endif; ?>
            <?php if ($care['wp_sites'] > 0): ?>
                <a class="text-decoration-none small" href="/wordpress"><?= icon('wordpress') ?>
                    <?= e(t('dashboard.wp_care', ['sites' => $care['wp_sites'], 'updates' => $care['wp_updates']])) ?></a>
            <?php endif; ?>
            <?php if ($care['malware'] > 0): ?>
                <span class="small text-danger-emphasis"><?= icon('bug') ?> <?= e(t('dashboard.malware_care', ['count' => $care['malware']])) ?></span>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?= \Sernuvio\Core\Plugins::slot('dashboard') ?>

<?php if ($serverOverview !== null): ?>
    <?= View::partial('dashboard-servers', ['overview' => $serverOverview]) ?>
<?php endif; ?>

<div class="card">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between">
        <span class="fw-medium"><?= e(t('dashboard.recent_websites')) ?></span>
        <a class="btn btn-sm btn-outline-primary" href="/websites"><?= e(t('common.show_all')) ?></a>
    </div>
    <?php if ($websites === []): ?>
        <div class="sv-empty">
            <?= icon('websites', 'mb-2') ?>
            <p class="mb-0"><?= e(t('websites.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach (array_slice($websites, 0, 5) as $website): ?>
                <a class="list-group-item list-group-item-action d-flex align-items-center gap-3"
                   href="/websites/<?= (int) $website['id'] ?>">
                    <span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('websites') ?></span>
                    <span class="flex-grow-1 min-w-0">
                        <span class="d-block fw-medium text-truncate"><?= e($website['name']) ?></span>
                        <span class="d-block small text-secondary text-truncate"><?= e($website['domain']) ?></span>
                    </span>
                    <?php if ((string) $website['status'] === 'suspended'): ?>
                        <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                    <?php endif; ?>
                    <span class="badge text-bg-light border"><?= (int) $website['credential_count'] ?> <?= e(t('nav.credentials')) ?></span>
                    <?= icon('chevron', 'text-secondary') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
