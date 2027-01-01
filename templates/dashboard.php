<?php
/**
 * Startseite: erst was eine Handlung braucht und wohin der Server seine Kraft steckt, dann Webseiten und Server.
 *
 * @var list<array<string, mixed>> $websites  die zuletzt angelegten
 * @var array<string, array<string, mixed>> $flow  ResourceFlow
 * @var ?array<string, mixed> $serverOverview nur für Administratoren
 */
use Sernuvio\Core\Auth;
use Sernuvio\Core\View;

$admin = Auth::isAdmin();
$zahlen = [
    [t('dashboard.websites'), (string) (int) $websiteCount, '/websites', ''],
    [t('dashboard.ssl_active'), $sslCount . ' / ' . $websiteCount, null, $sslCount < $websiteCount ? 'warning' : ''],
    [t('dashboard.credentials'), (string) (int) $credentialCount, '/credentials', ''],
];
if ($userCount !== null) {
    $zahlen[] = [t('dashboard.users'), (string) (int) $userCount, '/users', ''];
}
if (($care['wp_sites'] ?? 0) > 0) {
    $zahlen[] = [t('dashboard.wp_updates'), (string) (int) $care['wp_updates'], '/wordpress', $care['wp_updates'] > 0 ? 'warning' : ''];
}
if ($serverOverview !== null && count($serverOverview['servers']) > 1) {
    $zahlen[] = [t('dashboard.servers'), $serverOverview['current'] . ' / ' . count($serverOverview['servers']), '/servers',
        $serverOverview['current'] < count($serverOverview['servers']) ? 'warning' : ''];
}
$rot = count(array_filter($alerts, static fn (array $a): bool => $a['level'] === 'high'));
?>
<div class="d-flex flex-wrap align-items-end justify-content-between gap-3 mb-4">
    <div>
        <p class="text-secondary mb-1"><?= e(t('dashboard.greeting', ['name' => Auth::user()['name'] ?? ''])) ?></p>
        <h1 class="h3 mb-0"><?= e(t('dashboard.title')) ?></h1>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($admin): ?>
            <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/monitor"><?= icon('activity') ?> <?= e(t('nav.monitor')) ?></a>
        <?php endif; ?>
        <a class="btn btn-primary d-inline-flex align-items-center gap-2" href="/websites"><?= icon('websites') ?> <?= e(t('dashboard.websites')) ?></a>
    </div>
</div>

<dl class="card sv-strip mb-3">
    <?php foreach ($zahlen as [$name, $wert, $ziel, $ton]): ?>
        <div>
            <dt><?= e($name) ?></dt>
            <dd class="<?= $ton !== '' ? 'text-' . $ton . '-emphasis' : '' ?>"><?php if ($ziel !== null): ?><a class="stretched-link" href="<?= e($ziel) ?>"><?= e($wert) ?></a><?php else: ?><?= e($wert) ?><?php endif; ?></dd>
        </div>
    <?php endforeach; ?>
</dl>

<div class="row g-3 mb-3">
    <?php if ($flow !== [] || $serverOverview !== null): ?>
        <div class="col-12 col-xl-8">
            <?= View::partial('dashboard-flow', ['flow' => $flow, 'server' => $serverOverview['servers'][0] ?? null]) ?>
        </div>
    <?php endif; ?>

    <div class="col-12<?= $flow !== [] || $serverOverview !== null ? ' col-xl-4' : '' ?> d-flex flex-column gap-3">
        <section class="card">
            <div class="card-body">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <?= icon($alerts === [] ? 'ok' : 'warn', $alerts === [] ? 'text-success' : ($rot > 0 ? 'text-danger' : 'text-warning')) ?>
                    <h2 class="h6 mb-0 flex-grow-1"><?= e(t($alerts === [] ? 'dashboard.all_good' : 'alerts.title')) ?></h2>
                    <?php if ($alerts !== []): ?><span class="badge rounded-pill text-bg-<?= $rot > 0 ? 'danger' : 'warning' ?>"><?= count($alerts) ?></span><?php endif; ?>
                </div>
                <?php if ($alerts === []): ?>
                    <p class="small text-secondary mb-0"><?= e(t('dashboard.all_good_hint')) ?></p>
                <?php else: ?>
                    <ul class="sv-lines">
                        <?php foreach (array_slice($alerts, 0, 6) as $alert): ?>
                            <li>
                                <span class="sv-dot bg-<?= $alert['level'] === 'high' ? 'danger' : 'warning' ?>" aria-hidden="true"></span>
                                <span class="min-w-0">
                                    <a class="text-decoration-none text-break" href="<?= e($alert['path']) ?>"><?= e($alert['title']) ?></a>
                                    <?php if ($alert['detail'] !== ''): ?><span class="d-block small text-secondary text-truncate"><?= e($alert['detail']) ?></span><?php endif; ?>
                                </span>
                            </li>
                        <?php endforeach; ?>
                        <?php if (count($alerts) > 6): ?>
                            <li class="text-secondary"><?= e(t('alerts.more', ['count' => count($alerts) - 6])) ?></li>
                        <?php endif; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <?php if (($care['lights'] ?? null) !== null): ?>
            <?php $ampeln = ['red' => ['danger', 'dashboard.sites_red'], 'yellow' => ['warning', 'dashboard.sites_yellow'], 'green' => ['success', 'dashboard.sites_green']]; $alle = max(1, array_sum(array_intersect_key($care['lights'], $ampeln))); ?>
            <section class="card">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <?= icon('shield', 'text-secondary') ?>
                        <h2 class="h6 mb-0 flex-grow-1"><?= e(t('dashboard.care')) ?></h2>
                        <a class="small text-decoration-none" href="/security-audit"><?= e(t('overview.open')) ?></a>
                    </div>
                    <div class="sv-share mb-3" aria-hidden="true">
                        <?php foreach ($ampeln as $licht => [$ton]): if ($care['lights'][$licht] > 0): ?>
                            <span class="bg-<?= $ton ?>" style="width:<?= round($care['lights'][$licht] / $alle * 100, 2) ?>%"></span>
                        <?php endif; endforeach; ?>
                    </div>
                    <ul class="sv-legend">
                        <?php foreach ($ampeln as $licht => [$ton, $text]): ?>
                            <li><span class="sv-dot bg-<?= $ton ?>"></span><?= e(t($text)) ?><strong><?= (int) $care['lights'][$licht] ?></strong></li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if ($care['malware'] > 0): ?>
                        <p class="small text-danger-emphasis mt-2 mb-0"><?= icon('bug') ?> <?= e(t('dashboard.malware_care', ['count' => $care['malware']])) ?></p>
                    <?php endif; ?>
                </div>
            </section>
        <?php elseif (($care['malware'] ?? 0) > 0): ?>
            <section class="card"><div class="card-body small text-danger-emphasis"><?= icon('bug') ?> <?= e(t('dashboard.malware_care', ['count' => $care['malware']])) ?></div></section>
        <?php endif; ?>

        <section>
            <div class="d-flex align-items-center justify-content-between mb-2">
                <h2 class="h6 mb-0"><?= e(t('dashboard.recent_websites')) ?></h2>
                <a class="small text-decoration-none" href="/websites"><?= e(t('common.show_all')) ?></a>
            </div>
            <?php if ($websites === []): ?>
                <div class="card sv-empty">
                    <?= icon('websites', 'mb-2') ?>
                    <p class="mb-0"><?= e(t('websites.empty')) ?></p>
                </div>
            <?php else: ?>
                <div class="sv-recent">
                    <?php foreach ($websites as $website): ?>
                        <a class="card" href="/websites/<?= (int) $website['id'] ?>">
                            <span class="sv-recent-shot">
                                <?php if ($website['has_screenshot']): ?>
                                    <img src="/websites/<?= (int) $website['id'] ?>/screenshot?size=klein" alt="" loading="lazy" decoding="async">
                                <?php else: ?>
                                    <?= icon('websites') ?>
                                <?php endif; ?>
                            </span>
                            <span class="min-w-0 flex-grow-1">
                                <span class="d-block fw-medium text-truncate"><?= e($website['name']) ?></span>
                                <span class="d-block small text-secondary text-truncate"><?= e($website['domain']) ?></span>
                            </span>
                            <?php if ((string) $website['status'] === 'suspended'): ?>
                                <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<?= \Sernuvio\Core\Plugins::slot('dashboard') ?>

<?php if ($serverOverview !== null && (count($serverOverview['servers']) > 1 || $serverOverview['alerts'] !== [])): ?>
    <?= View::partial('dashboard-servers', ['overview' => $serverOverview]) ?>
<?php endif; ?>
