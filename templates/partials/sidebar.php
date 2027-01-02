<?php
/**
 * @var string $currentPath
 * @var bool $offcanvas  true, wenn die Leiste als ausfahrbares Menü gezeigt wird
 */
use Sernuvio\Core\App;
use Sernuvio\Core\MainNav;
use Sernuvio\Core\WebsiteNav;

$offcanvas ??= false;
// Ist eine Webseite geöffnet, klappen ihre Bereiche unter „Webseiten“ auf
$siteNav = WebsiteNav::forPath($currentPath);
?>
<div class="d-flex align-items-center">
    <a class="sv-brand flex-grow-1" href="/">
        <span class="sv-brand-mark"><?= icon('stack') ?></span>
        <span><?= e(App::config('name', 'Sernuvio')) ?></span>
    </a>
    <?php if ($offcanvas): ?>
        <button type="button" class="btn-close btn-close-white me-3" data-bs-dismiss="offcanvas"
                aria-label="<?= e(t('common.close')) ?>"></button>
    <?php endif; ?>
</div>

<ul class="sv-nav">
    <?php foreach (MainNav::group(MainNav::pages(), $currentPath) as $gruppe => $bereiche): ?>
    <li class="sv-nav-label"><?= e(t('nav.group_' . $gruppe)) ?></li>
    <?php foreach ($bereiche as $item): ?>
        <?php $site = $item['url'] === '/websites' ? $siteNav : null; ?>
        <li>
            <a class="sv-nav-link<?= $item['active'] && $site === null ? ' active' : '' ?><?= $site !== null ? ' sv-nav-parent' : '' ?>"
               href="<?= e($item['url']) ?>"<?= $item['active'] && $site === null ? ' aria-current="page"' : '' ?>>
                <?= icon($item['icon']) ?>
                <span><?= e($item['label']) ?></span>
            </a>
            <?php if ($site !== null): ?>
                <?php
                // Die geöffnete Webseite mit ihren Bereichen. Auf der Detailseite
                // schalten die Reiter ohne Neuladen um (live); im ausfahrbaren Menü
                // und auf Unterseiten sind es gewöhnliche Verweise.
                $umschalten = $site['live'] && !$offcanvas;
                ?>
                <div class="sv-subnav">
                    <a class="sv-subnav-site" href="/websites/<?= (int) $site['id'] ?>" title="<?= e($site['name']) ?>">
                        <?= e($site['name']) ?>
                    </a>
                    <ul class="nav flex-column"<?= $umschalten ? ' role="tablist"' : '' ?> aria-label="<?= e(t('website.nav_label')) ?>">
                        <?php foreach (WebsiteNav::sections($site['groups']) as $abschnitt): ?>
                            <?php if ($abschnitt['title'] !== null): ?>
                                <li<?= $umschalten ? ' role="presentation"' : '' ?>>
                                    <details class="sv-subnav-group" name="sv-subnav<?= $offcanvas ? '-menu' : '' ?>"<?= $abschnitt['open'] ? ' open' : '' ?>>
                                        <summary>
                                            <span class="flex-grow-1"><?= e($abschnitt['title']) ?></span>
                                            <?php if ($abschnitt['alert'] !== null): ?>
                                                <span class="sv-subnav-dot sv-subnav-badge-<?= e($abschnitt['alert']) ?>" role="img" aria-label="<?= e(t('nav.group_alert')) ?>"></span>
                                            <?php endif; ?>
                                            <?= icon('chevron') ?>
                                        </summary>
                                        <ul class="list-unstyled mb-1"<?= $umschalten ? ' role="presentation"' : '' ?>>
                            <?php endif; ?>
                            <?php foreach ($abschnitt['items'] as $eintrag): ?>
                                <?php $ziel = $umschalten ? ($eintrag['target'] ?? null) : null; ?>
                                <li<?= $umschalten ? ' role="presentation"' : '' ?>>
                                    <a class="sv-nav-link sv-subnav-link<?= !empty($eintrag['active']) ? ' active' : '' ?>"
                                       href="<?= e($eintrag['href'] ?? '#' . $ziel) ?>"
                                       <?php if ($ziel !== null): ?>
                                           data-bs-toggle="tab" data-bs-target="#<?= e($ziel) ?>" role="tab"
                                           aria-controls="<?= e($ziel) ?>" aria-selected="<?= !empty($eintrag['active']) ? 'true' : 'false' ?>"
                                       <?php elseif (!empty($eintrag['active'])): ?>
                                           aria-current="page"
                                       <?php endif; ?>>
                                        <?= icon((string) $eintrag['icon']) ?>
                                        <span class="flex-grow-1"><?= e((string) $eintrag['label']) ?></span>
                                        <?php if (($eintrag['badge'] ?? null) !== null): ?>
                                            <?php [$badgeText, $badgeTone] = $eintrag['badge']; ?>
                                            <span class="sv-subnav-badge sv-subnav-badge-<?= e((string) $badgeTone) ?>"><?= e((string) $badgeText) ?></span>
                                        <?php endif; ?>
                                    </a>
                                </li>
                            <?php endforeach; ?>
                            <?php if ($abschnitt['title'] !== null): ?>
                                        </ul>
                                    </details>
                                </li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    <?php endforeach; ?>
</ul>

<div class="sv-sidebar-footer">
    <?= \Sernuvio\Core\Plugins::slot('footer') ?>
    <?= e(App::config('name', 'Sernuvio')) ?> <?= e(App::config('version', '')) ?> <?php if (\Sernuvio\Core\Version::STAGE !== ''): ?><span title="<?= e(t('license.beta')) ?>"><?= e(\Sernuvio\Core\Version::STAGE) ?></span><?php endif; ?>
    <br><a class="link-secondary" href="<?= e(\Sernuvio\Core\License::source()) ?>" target="_blank" rel="noopener"><?= e(t('license.source')) ?></a> · AGPL-3.0
    <br><?= e(\Sernuvio\Core\License::COPYRIGHT) ?>
</div>
