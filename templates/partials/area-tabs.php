<?php
/** Reiter des Bereichs, siehe MainNav. @var string $currentPath */
use Sernuvio\Core\MainNav;

$reiter = MainNav::tabs(MainNav::pages(), $currentPath);
if ($reiter === []) {
    return;
}
?>
<nav class="sv-area-tabs nav nav-underline mb-4" aria-label="<?= e(t('nav.area_tabs')) ?>">
    <?php foreach ($reiter as $seite): ?>
        <a class="nav-link<?= $seite['active'] ? ' active' : '' ?>" href="<?= e($seite['url']) ?>"<?= $seite['active'] ? ' aria-current="page"' : '' ?>><?= e($seite['label']) ?></a>
    <?php endforeach; ?>
</nav>
