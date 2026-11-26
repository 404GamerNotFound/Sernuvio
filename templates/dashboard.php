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
