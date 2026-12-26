<?php
/**
 * @var string $currentPath
 * @var bool $offcanvas  true, wenn die Leiste als ausfahrbares Menü gezeigt wird
 */
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Repositories\GameServerRepository;

$offcanvas ??= false;
// Ist eine Webseite geöffnet, klappen ihre Bereiche unter „Webseiten“ auf
$siteNav = \Sernuvio\Core\WebsiteNav::forPath($currentPath);

$items = [
    ['url' => '/', 'label' => t('nav.dashboard'), 'icon' => 'dashboard', 'match' => 'exact'],
    ['url' => '/websites', 'label' => t('nav.websites'), 'icon' => 'websites', 'match' => 'prefix'],
    ['url' => '/credentials', 'label' => t('nav.credentials'), 'icon' => 'credentials', 'match' => 'prefix'],
    ['url' => '/cron', 'label' => t('nav.cron'), 'icon' => 'cron', 'match' => 'prefix'],
];

// WordPress-Übersicht: nur wenn WP-CLI eingerichtet ist und das Konto die Funktion hat
if (\Sernuvio\Core\WordPress::available()
    && (Auth::isAdmin() || (($konto = Auth::user()) !== null && FeatureAccess::allows($konto, 'wordpress')))) {
    $items[] = ['url' => '/wordpress', 'label' => t('nav.wordpress'), 'icon' => 'wordpress', 'match' => 'prefix'];
}

// Rechnungen sieht nur ein Kunde: ein Administrator hat keinen Vertrag mit
// sich selbst, und die Seite wäre für ihn leer. Verwalten tut er sie am Konto
// des Kunden.
if (App::config('billing.enabled', false) === true && !Auth::isAdmin()) {
    $items[] = ['url' => '/billing', 'label' => t('nav.billing'), 'icon' => 'billing', 'match' => 'prefix'];
}

// Kunden sehen DNS und Mail nur, wenn ihr Konto die Funktion freigeschaltet hat und der Dienst
// auf diesem Server eingerichtet ist; sonst führte der Eintrag auf eine Seite »nicht eingerichtet«.
if (!Auth::isAdmin() && \Sernuvio\Core\CustomerAccess::may('dns') && \Sernuvio\Core\PowerDns::fromConfig() !== null) {
    $items[] = ['url' => '/dns', 'label' => t('nav.dns'), 'icon' => 'link', 'match' => 'prefix'];
}
if (!Auth::isAdmin() && \Sernuvio\Core\CustomerAccess::may('mail') && is_file('/usr/local/sbin/' . \Sernuvio\Core\MailManager::HELPER)) {
    $items[] = ['url' => '/mail', 'label' => t('nav.mail'), 'icon' => 'key', 'match' => 'prefix'];
}

if (Auth::isAdmin()) {
    $items[] = ['url' => '/dns', 'label' => t('nav.dns'), 'icon' => 'link', 'match' => 'prefix'];
    $items[] = ['url' => '/mail', 'label' => t('nav.mail'), 'icon' => 'key', 'match' => 'prefix'];
    $items[] = ['url' => '/servers', 'label' => t('nav.servers'), 'icon' => 'database', 'match' => 'prefix'];
    $items[] = ['url' => '/monitor', 'label' => t('nav.monitor'), 'icon' => 'activity', 'match' => 'prefix'];
    $items[] = ['url' => '/security-audit', 'label' => t('nav.security_audit'), 'icon' => 'security', 'match' => 'prefix'];
    $items[] = ['url' => '/games', 'label' => t('nav.games'), 'icon' => 'stack', 'match' => 'prefix'];
    $items[] = ['url' => '/users', 'label' => t('nav.users'), 'icon' => 'users', 'match' => 'prefix'];
    $items[] = ['url' => '/ereignisse', 'label' => t('nav.audit'), 'icon' => 'clock', 'match' => 'prefix'];
    $items[] = ['url' => '/plans', 'label' => t('nav.plans'), 'icon' => 'package', 'match' => 'prefix'];
    $items[] = ['url' => '/settings', 'label' => t('nav.settings'), 'icon' => 'settings',
        'match' => 'prefix', 'except' => '/settings/system', 'also' => '/import/plesk'];
    $items[] = ['url' => '/settings/system', 'label' => t('nav.system'), 'icon' => 'shield', 'match' => 'exact'];

    // Die Servershell steht bewusst in der Verwaltung und nicht beim Hosting:
    // sie gehört keiner Webseite und läuft ohne Jail.
    if (\Sernuvio\Core\Terminal::available() || \Sernuvio\Core\Terminal::adminAccount() === '') {
        $items[] = ['url' => '/terminal', 'label' => t('nav.terminal'), 'icon' => 'ssh', 'match' => 'prefix'];
    }
}
if (!Auth::isAdmin() && ($account = Auth::user()) !== null
    && (FeatureAccess::allows($account, 'games') || (new GameServerRepository())->hasOwned((int) $account['id']))) {
    $items[] = ['url' => '/games', 'label' => t('nav.games'), 'icon' => 'stack', 'match' => 'prefix'];
}

$items = \Sernuvio\Core\Plugins::filter('menu', [...$items, ...\Sernuvio\Core\Plugins::menu()]);

$isActive = static function (array $item) use ($currentPath): bool {
    return $item['match'] === 'exact'
        ? $currentPath === $item['url']
        : (str_starts_with($currentPath, $item['url']) && $currentPath !== ($item['except'] ?? null))
            || (isset($item['also']) && str_starts_with($currentPath, $item['also']));
};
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
    <li class="sv-nav-label"><?= e(t('nav.group_hosting')) ?></li>
    <?php foreach ($items as $item): ?>
        <?php $site = $item['url'] === '/websites' ? $siteNav : null; ?>
        <li>
            <a class="sv-nav-link<?= $isActive($item) && $site === null ? ' active' : '' ?><?= $site !== null ? ' sv-nav-parent' : '' ?>"
               href="<?= e($item['url']) ?>">
                <?= icon($item['icon']) ?>
                <span><?= e($item['label']) ?></span>
            </a>
            <?php if ($site !== null): ?>
                <?php
                // Die geöffnete Webseite mit ihren Bereichen. Auf der Detailseite
                // schalten die Reiter ohne Neuladen um (live); im ausfahrbaren Menü
                // und auf Unterseiten sind es gewöhnliche Verweise.
                $umschalten = $site['live'] && !$offcanvas;
                $erste = true;
                ?>
                <div class="sv-subnav">
                    <a class="sv-subnav-site" href="/websites/<?= (int) $site['id'] ?>" title="<?= e($site['name']) ?>">
                        <?= e($site['name']) ?>
                    </a>
                    <ul class="nav flex-column"<?= $umschalten ? ' role="tablist"' : '' ?> aria-label="<?= e(t('website.nav_label')) ?>">
                        <?php foreach ($site['groups'] as $eintraege): ?>
                            <?php if ($eintraege === []) { continue; } ?>
                            <?php if (!$erste): ?><li class="sv-subnav-divider" role="presentation"></li><?php endif; ?>
                            <?php $erste = false; ?>
                            <?php foreach ($eintraege as $eintrag): ?>
                                <?php
                                $ziel = $umschalten ? ($eintrag['target'] ?? null) : null;
                                $adresse = $eintrag['href'] ?? null;
                                if (($eintrag['locked'] ?? null) === null && $ziel === null && $adresse === null) {
                                    continue;
                                }
                                ?>
                                <li role="presentation">
                                    <?php if (($eintrag['locked'] ?? null) !== null): ?>
                                        <span class="sv-nav-link sv-subnav-link disabled" aria-disabled="true" title="<?= e((string) $eintrag['locked']) ?>">
                                            <?= icon((string) $eintrag['icon']) ?><span class="flex-grow-1"><?= e((string) $eintrag['label']) ?></span><?= icon('protected', 'sv-subnav-lock') ?>
                                        </span>
                                    <?php else: ?>
                                        <a class="sv-nav-link sv-subnav-link<?= !empty($eintrag['active']) ? ' active' : '' ?>"
                                           href="<?= e($adresse ?? '#' . $ziel) ?>"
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
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
</ul>

<div class="sv-sidebar-footer">
    <?= \Sernuvio\Core\Plugins::slot('footer') ?>
    <?= e(App::config('name', 'Sernuvio')) ?> <?= e(App::config('version', '')) ?>
    <br><a class="link-secondary" href="<?= e(\Sernuvio\Core\License::source()) ?>" target="_blank" rel="noopener"><?= e(t('license.source')) ?></a> · AGPL-3.0
</div>
