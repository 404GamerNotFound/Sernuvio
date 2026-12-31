<?php
/** Separate layout: same local Sernuvio stylesheet and symbols, no productive partials. */
$nav = ['/' => ['hosting', 'dashboard', 'nav.dashboard'], '/websites' => ['hosting', 'websites', 'nav.websites']] + $pages;
$sidebar = static function (bool $mobile = false) use ($nav, $path, $site, $siteId, $tab, $sections): void { ?>
    <div class="d-flex align-items-center">
        <a class="sv-brand flex-grow-1" href="<?= e(url('/')) ?>"><span class="sv-brand-mark"><?= icon('stack') ?></span><span>Sernuvio</span></a>
        <?php if ($mobile): ?><button type="button" class="btn-close btn-close-white me-3" data-bs-dismiss="offcanvas" aria-label="<?= e(t('common.close')) ?>"></button><?php endif; ?>
    </div>
    <ul class="sv-nav">
    <?php foreach (['hosting', 'admin'] as $group): ?>
        <li class="sv-nav-label"><?= e(t('nav.group_' . $group)) ?></li>
        <?php foreach ($nav as $href => [$category, $symbol, $label]): if ($category !== $group) { continue; } ?>
            <?php $active = $path === $href || ($href === '/websites' && $site !== null); ?>
            <li><a class="sv-nav-link<?= $active ? ' active' : '' ?>" href="<?= e(url($href)) ?>"<?= $active ? ' aria-current="page"' : '' ?>><?= icon($symbol) ?><span><?= e(t($label)) ?></span></a>
                <?php if ($href === '/websites' && $site !== null): ?>
                    <div class="sv-subnav">
                        <a class="sv-subnav-site" href="<?= e(url('/websites/' . $siteId)) ?>"><?= e($site['domain']) ?></a>
                        <ul class="nav flex-column">
                            <li><a class="sv-nav-link sv-subnav-link<?= $tab === 'overview' ? ' active' : '' ?>" href="<?= e(url('/websites/' . $siteId)) ?>"><?= icon('dashboard') ?><span><?= e(t('nav.dashboard')) ?></span></a></li>
                            <?php foreach (['files', 'dev', 'security', 'admin'] as $sectionGroup): ?>
                                <li><details class="sv-subnav-group"<?= ($sections[$tab][0] ?? 'files') === $sectionGroup ? ' open' : '' ?>>
                                    <summary><span class="flex-grow-1"><?= e(t($sectionGroup === 'admin' ? 'nav.group_admin' : 'website.group_' . $sectionGroup)) ?></span><?= icon('chevron') ?></summary>
                                    <ul class="list-unstyled mb-1">
                                        <?php foreach ($sections as $slug => [$g, $sym, $key]): if ($g !== $sectionGroup) { continue; } ?>
                                            <li><a class="sv-nav-link sv-subnav-link<?= $tab === $slug ? ' active' : '' ?>" href="<?= e(url('/websites/' . $siteId . '/' . $slug)) ?>"><?= icon($sym) ?><span><?= e(t($key)) ?></span></a></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </details></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    <?php endforeach; ?>
    </ul>
    <?php
};
?>
<!doctype html>
<html lang="<?= e(DemoPanel::language()) ?>">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">
    <title><?= e($title) ?> · Sernuvio Demo</title>
    <link rel="stylesheet" href="/assets/vendor/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/demo.js" defer></script>
</head>
<body>
<?php if ($type === 'disabled'): ?>
    <main class="container py-5"><div class="card mx-auto" style="max-width: 32rem"><div class="card-body p-4"><h1 class="h4">Sernuvio Demo</h1><p class="mb-0"><?= e($notice) ?></p></div></div></main>
<?php else: ?>
<div class="sv-shell">
    <aside class="sv-sidebar sv-sidebar-panel d-none d-lg-flex"><?php $sidebar(); ?><div class="sv-sidebar-footer">Sernuvio <?= e($version) ?> · Demo<br><a class="link-secondary" href="https://sernuvio.de/quellcode" target="_blank" rel="noopener noreferrer">AGPL-3.0 · <?= e(t('license.source')) ?></a></div></aside>
    <div class="offcanvas offcanvas-start sv-sidebar-panel d-lg-none" tabindex="-1" id="svSidebar" aria-label="<?= e(t('nav.menu')) ?>" style="--bs-offcanvas-width: var(--sv-sidebar-width)"><?php $sidebar(true); ?></div>
    <div class="sv-main">
        <header class="sv-topbar">
            <button type="button" class="btn btn-sm sv-chip d-lg-none" data-bs-toggle="offcanvas" data-bs-target="#svSidebar" aria-label="<?= e(t('nav.menu')) ?>"><?= icon('menu') ?></button>
            <nav aria-label="breadcrumb" class="flex-grow-1 min-w-0"><ol class="breadcrumb"><li class="breadcrumb-item"><a href="<?= e(url('/')) ?>"><?= e(t('nav.dashboard')) ?></a></li><?php if ($site !== null): ?><li class="breadcrumb-item"><a href="<?= e(url('/websites')) ?>"><?= e(t('nav.websites')) ?></a></li><?php endif; ?><?php if ($path !== '/'): ?><li class="breadcrumb-item active text-truncate" aria-current="page"><?= e($title) ?></li><?php endif; ?></ol></nav>
            <div class="d-flex gap-2 align-items-center">
                <button class="btn btn-sm sv-chip" type="button" id="demo-theme" aria-label="<?= e(t('nav.theme')) ?>"><?= icon('settings') ?></button>
                <div class="dropdown"><button class="btn btn-sm sv-chip" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e(t('nav.language')) ?>"><?= icon('language') ?> <?= e(strtoupper(DemoPanel::language())) ?></button><ul class="dropdown-menu dropdown-menu-end">
                    <?php $languagePath = $type === 'website' ? '/websites/' . $siteId . ($tab === 'overview' ? '' : '/' . $tab) : ($type === 'notice' ? '/' : $path); ?>
                    <?php foreach (DemoPanel::LANGUAGES as $locale => $name): ?><li><a class="dropdown-item<?= DemoPanel::language() === $locale ? ' active' : '' ?>" href="<?= e(url($languagePath, $locale)) ?>"><?= e($name) ?></a></li><?php endforeach; ?>
                </ul></div>
                <span class="badge text-bg-secondary">Demo Admin</span>
            </div>
        </header>
        <main class="sv-content">
            <div class="alert alert-info d-flex align-items-start gap-2" role="status"><?= icon('info') ?><div><strong><?= e(t('demo.mode')) ?></strong> · <?= e(t('demo.readonly')) ?></div></div>
            <div id="demo-feedback" class="alert alert-success d-none" role="status" aria-live="polite" data-message="<?= e(t('demo.simulated')) ?>"></div>
            <?php require $root . '/content.php'; ?>
        </main>
    </div>
</div>
<script src="/assets/vendor/bootstrap.bundle.min.js"></script>
<?php endif; ?>
</body>
</html>
