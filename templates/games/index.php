<?php
/**
 * Spieleserver verwalten. Verbindung und Schlüssel stehen unter /games/connection, die Spiele unter /games/eggs.
 *
 * @var array<string, mixed> $settings
 * @var list<array<string, mixed>> $servers
 * @var ?array $inventory
 * @var ?string $opsError
 * @var ?string $error
 * @var bool $admin @var bool $canCreate @var bool $pending
 * @var array<string, array{used: int, limit: int}> $quota
 * @var ?array{ready: bool, servers: list<array<string, mixed>>, states: array<int, string>} $steam nur für Administratoren
 */
$bereit = $settings['enabled'] && $settings['key_set'];
$fits = \Sernuvio\Core\GameQuota::form($quota, $admin)['fits'];
$known = array_column($servers, null, 'ptero_server_id');
$liste = $inventory ?? $servers;
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('games.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t($admin ? 'games.subtitle' : 'games.customer_subtitle')) ?></p>
    </div>
    <?php if ($canCreate && $bereit && !$pending && $fits && $error === null): ?>
        <a class="btn btn-primary d-inline-flex align-items-center gap-2" href="/games/new"><?= icon('add') ?><?= e(t('games.create_heading')) ?></a>
    <?php endif; ?>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-warning" role="alert"><?= e($admin ? t('games.panel_unreachable', ['error' => $error]) : t('games.customer_unavailable')) ?>
        <?php if ($admin): ?><a class="alert-link" href="/games/connection"><?= e(t('games.connection_check')) ?></a><?php endif; ?></div>
<?php elseif ($admin && ($opsError !== null || !$settings['client_key_set'] || !$bereit)): ?>
    <div class="alert alert-warning" role="alert"><?= e($opsError ?? t($bereit ? 'games.ops_not_configured' : 'games.not_configured')) ?>
        <a class="alert-link" href="/games/connection"><?= e(t('games.connection_check')) ?></a></div>
<?php elseif (!$admin && $canCreate && !$bereit): ?>
    <div class="alert alert-info" role="note"><?= e(t('games.customer_unavailable')) ?></div>
<?php endif; ?>

<?php if ($pending): ?>
    <section class="card mb-4"><div class="card-body">
        <p><?= e(t('games.provision_pending')) ?></p>
        <form method="post" action="/games/retry"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= e(t('games.provision_retry')) ?></button></form>
    </div></section>
<?php elseif ($canCreate && $bereit && !$fits): ?>
    <div class="alert alert-info" role="note"><?= e(t('games.capacity_exhausted')) ?></div>
<?php endif; ?>

<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.servers_heading')) ?></h2></div>
    <?php if ($liste === []): ?>
        <p class="card-body mb-0 text-secondary"><?= e(t('games.no_servers')) ?></p>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($liste as $server): ?>
                <?php
                $local = $inventory === null ? $server : ($known[$server['internal_id'] ?? 0] ?? []);
                $offen = $inventory !== null;
                $ziel = $offen ? '/games/' . $server['identifier'] : '';
                $zeile = implode(' · ', array_filter([(string) ($local['egg_name'] ?? ''), (string) ($admin ? ($server['node'] ?? '') : ($server['address'] ?? ''))]));
                ?>
                <div class="list-group-item d-flex align-items-center gap-3 py-3 position-relative<?= $offen ? ' list-group-item-action' : '' ?>">
                    <span class="min-w-0 flex-grow-1">
                        <?php if ($offen): ?>
                            <a class="fw-medium d-block text-truncate text-body text-decoration-none stretched-link" href="<?= e($ziel) ?>"><?= e($server['name']) ?></a>
                        <?php else: ?>
                            <span class="fw-medium d-block text-truncate"><?= e($server['name']) ?></span>
                        <?php endif; ?>
                        <span class="small text-secondary d-block text-break"><?= e($zeile) ?></span>
                    </span>
                    <span class="small text-secondary text-end d-none d-sm-block" title="<?= e(t('games.limits')) ?>">
                        <?= e(bytes_text((int) ($server['limits']['memory'] ?? $local['memory_mb'] ?? 0) * 1048576)) ?> RAM<br>
                        <?= e(bytes_text((int) ($server['limits']['disk'] ?? $local['disk_mb'] ?? 0) * 1048576)) ?> · <?= (int) ($server['limits']['cpu'] ?? $local['cpu_percent'] ?? 0) ?> % CPU
                    </span>
                    <?php if ($offen): ?>
                        <?php // Liegt über dem Verweis der ganzen Zeile ?>
                        <a class="btn btn-sm sv-chip position-relative z-2 flex-shrink-0" href="<?= e($ziel) ?>?tab=settings" title="<?= e(t('games.configuration')) ?>" aria-label="<?= e(t('games.configuration') . ': ' . $server['name']) ?>"><?= icon('settings') ?></a>
                        <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($steam !== null): ?><?= \Sernuvio\Core\View::partial('games/steam', $steam) ?><?php endif; ?>

<?php if (!$admin): ?>
    <section class="card mb-4">
        <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.quota_heading')) ?></h2></div>
        <dl class="card-body row mb-0">
            <?php foreach ($quota as $field => $entry): ?>
                <div class="col-6 col-lg-3 mb-2">
                    <dt class="small text-secondary"><?= e(t('games.quota_' . $field)) ?></dt>
                    <dd class="mb-0"><?= $entry['used'] ?> / <?= e($entry['limit'] === 0 ? t('plan.unlimited') : $entry['limit']) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endif; ?>

<?php if ($admin): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.setup_links')) ?></h2></div>
    <div class="list-group list-group-flush">
        <?php foreach (['/games/connection' => ['link', 'games.connection', 'games.connection_hint'], '/games/eggs' => ['package', 'nav.eggs', 'games.eggs_hint'],
            '/steam' => ['play', 'nav.steam', $steam['ready'] ?? false ? 'steam.hub_ready' : 'steam.hub']] as $url => [$symbol, $titel, $hinweis]): ?>
            <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="<?= e($url) ?>">
                <?= icon($symbol, 'text-secondary flex-shrink-0') ?>
                <span class="min-w-0 flex-grow-1"><span class="fw-medium d-block"><?= e(t($titel)) ?></span><span class="small text-secondary d-block"><?= e(t($hinweis)) ?></span></span>
                <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>
