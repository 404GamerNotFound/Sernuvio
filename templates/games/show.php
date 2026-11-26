<?php
$base = '/games/' . $id;
$links = static fn (string $section, array $query = []): string => $base . '?' . http_build_query(['tab' => $section] + $query);
$tabLabels = [
    'console' => t('games.console'),
    'files' => t('games.files'),
    'backups' => t('games.backups'),
    'startup' => t('games.startup'),
    'network' => t('games.network'),
    'schedules' => t('games.schedules'),
    'settings' => t('games.server_settings'),
];
?>
<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e($server['name'] ?? t('games.manage')) ?></h1>
        <?php if ($server !== null): ?>
            <div class="text-secondary"><?= e($server['node']) ?><?= !empty($server['is_node_under_maintenance']) ? ' · ' . e(t('games.node_maintenance')) : '' ?></div>
        <?php endif; ?>
    </div>
    <a class="btn sv-chip" href="/games"><?= e(t('games.title')) ?></a>
</div>

<?php if ($server !== null): ?>
    <nav class="nav nav-tabs mb-3" aria-label="<?= e(t('games.manage')) ?>">
        <?php foreach ($tabs as $section): ?>
            <a class="nav-link<?= $tab === $section ? ' active' : '' ?>" <?= $tab === $section ? 'aria-current="page"' : '' ?> href="<?= e($links($section)) ?>"><?= e($tabLabels[$section]) ?></a>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>

<?php if ($error !== null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php endif; ?>

<?php if ($server !== null): ?>
    <?php if ($tab === 'console' || $tab === 'settings' || $data !== []): ?>
        <?= \Sernuvio\Core\View::partial('games/' . $tab, compact('base', 'server', 'data', 'links')) ?>
    <?php endif; ?>
<?php endif; ?>
