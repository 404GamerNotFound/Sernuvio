<?php
/** Reiter des Bereichs, siehe MainNav. @var string $currentPath */
use Sernuvio\Core\MainNav;

$reiter = MainNav::tabs(MainNav::pages(), $currentPath);
if ($reiter === []) {
    return;
}
?>
<nav class="sv-area-tabs nav nav-underline mb-4" aria-label="<?= e(t('nav.area_tabs')) ?>">
    <?php $technik = false; ?>
    <?php foreach ($reiter as $seite): ?>
        <?php $erster = !$technik && !empty($seite['setup']); $technik = $technik || $erster; ?>
        <a class="nav-link<?= $seite['active'] ? ' active' : '' ?><?= $erster ? ' sv-area-tabs-setup' : '' ?>" href="<?= e($seite['url']) ?>"<?= $seite['active'] ? ' aria-current="page"' : '' ?>><?= e($seite['label']) ?></a>
    <?php endforeach; ?>
</nav>
