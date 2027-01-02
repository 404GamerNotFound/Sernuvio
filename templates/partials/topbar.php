<?php
/** @var list<array{label: string, url?: string}> $breadcrumb */
use Sernuvio\Core\Auth;
use Sernuvio\Core\View;

$user = Auth::real() ?? [];
$konten = isset($user['id']) ? (new \Sernuvio\Repositories\MemberRepository())->accountsFor((int) $user['id']) : [];
?>
<header class="sv-topbar">
    <button class="btn btn-sm sv-chip d-lg-none" type="button"
            data-bs-toggle="offcanvas" data-bs-target="#svSidebar" aria-controls="svSidebar"
            aria-label="<?= e(t('nav.menu')) ?>">
        <?= icon('menu') ?>
    </button>

    <nav aria-label="breadcrumb" class="flex-grow-1 min-w-0">
        <ol class="breadcrumb">
            <?php if ($breadcrumb === []): ?>
                <li class="breadcrumb-item active" aria-current="page"><?= e(t('nav.dashboard')) ?></li>
            <?php else: ?>
                <li class="breadcrumb-item"><a href="/"><?= e(t('nav.dashboard')) ?></a></li>
            <?php endif; ?>
            <?php foreach ($breadcrumb as $crumb): ?>
                <?php if (isset($crumb['url'])): ?>
                    <li class="breadcrumb-item"><a href="<?= e($crumb['url']) ?>"><?= e($crumb['label']) ?></a></li>
                <?php else: ?>
                    <li class="breadcrumb-item active" aria-current="page"><?= e($crumb['label']) ?></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ol>
    </nav>

    <div class="d-flex align-items-center gap-2 flex-shrink-0">
        <?= View::partial('partials/theme-menu') ?>
        <?= View::partial('partials/language-menu') ?>

        <div class="dropdown">
            <button class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2" type="button"
                    data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e(t('account.title') . ': ' . ($user['name'] ?? '')) ?>">
                <?= icon('user') ?>
                <span class="d-none d-md-inline text-truncate" style="max-width: 11rem"><?= e($user['name'] ?? '') ?></span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end">
                <li class="px-3 py-2">
                    <div class="fw-medium"><?= e($user['name'] ?? '') ?></div>
                    <div class="small text-secondary"><?= e($user['email'] ?? '') ?></div>
                    <span class="badge text-bg-secondary mt-2"><?= e(t('role.' . ($user['role'] ?? 'user'))) ?></span>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <a class="dropdown-item d-flex align-items-center gap-2" href="/account">
                        <?= icon('settings') ?>
                        <span><?= e(t('account.title')) ?></span>
                    </a>
                </li>
                <?php if (isset($user['id'])): ?>
                    <li><a class="dropdown-item d-flex align-items-center gap-2" href="/account#sv-2fa"><?= icon('shield') ?><span><?= e(t('account.twofa_card')) ?></span></a></li>
                <?php endif; ?>
                <?php if (($user['role'] ?? '') === 'user' && (int) ($user['member_only'] ?? 0) === 0 && Auth::acting() === null): ?>
                    <li><a class="dropdown-item d-flex align-items-center gap-2" href="/team"><?= icon('users') ?><span><?= e(t('team.title')) ?></span></a></li>
                <?php endif; ?>
                <?php foreach ($konten as $k): ?>
                    <li><form method="post" action="/acting/<?= (int) $k['id'] ?>/start" class="px-1"><?= csrf_field() ?>
                        <button type="submit" class="dropdown-item d-flex align-items-center gap-2"><?= icon('assign') ?><span class="text-truncate" style="max-width: 14rem"><?= e(t('acting.switch', ['name' => (string) $k['name']])) ?></span></button>
                    </form></li>
                <?php endforeach; ?>
                <li>
                    <form method="post" action="/logout" class="px-1">
                        <?= csrf_field() ?>
                        <button type="submit" class="dropdown-item d-flex align-items-center gap-2">
                            <?= icon('logout') ?>
                            <span><?= e(t('nav.logout')) ?></span>
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>
