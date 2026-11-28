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

$items = [
    ['url' => '/', 'label' => t('nav.dashboard'), 'icon' => 'dashboard', 'match' => 'exact'],
    ['url' => '/websites', 'label' => t('nav.websites'), 'icon' => 'websites', 'match' => 'prefix'],
    ['url' => '/credentials', 'label' => t('nav.credentials'), 'icon' => 'credentials', 'match' => 'prefix'],
    ['url' => '/cron', 'label' => t('nav.cron'), 'icon' => 'cron', 'match' => 'prefix'],
];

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
    $items[] = ['url' => '/monitor', 'label' => t('nav.monitor'), 'icon' => 'activity', 'match' => 'prefix'];
    $items[] = ['url' => '/games', 'label' => t('nav.games'), 'icon' => 'stack', 'match' => 'prefix'];
    $items[] = ['url' => '/users', 'label' => t('nav.users'), 'icon' => 'users', 'match' => 'prefix'];
    $items[] = ['url' => '/ereignisse', 'label' => t('nav.audit'), 'icon' => 'clock', 'match' => 'prefix'];
    $items[] = ['url' => '/plans', 'label' => t('nav.plans'), 'icon' => 'package', 'match' => 'prefix'];
    $items[] = ['url' => '/settings/php', 'label' => t('nav.settings'), 'icon' => 'settings',
        'match' => 'prefix', 'prefix' => '/settings/php'];
    $items[] = ['url' => '/settings/system', 'label' => t('nav.system'), 'icon' => 'shield',
        'match' => 'prefix', 'prefix' => '/settings/system'];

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

$isActive = static function (array $item) use ($currentPath): bool {
    return $item['match'] === 'exact'
        ? $currentPath === $item['url']
        : str_starts_with($currentPath, $item['prefix'] ?? $item['url']);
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
        <li>
            <a class="sv-nav-link<?= $isActive($item) ? ' active' : '' ?>" href="<?= e($item['url']) ?>">
                <?= icon($item['icon']) ?>
                <span><?= e($item['label']) ?></span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<div class="sv-sidebar-footer">
    <?= e(App::config('name', 'Sernuvio')) ?> <?= e(App::config('version', '')) ?>
</div>
