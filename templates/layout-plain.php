<?php
use Sernuvio\Core\Flash;
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;
?>
<!doctype html>
<html lang="<?= e(Translator::locale()) ?>">
<head>
    <?= View::partial('partials/head', ['title' => $title ?? '']) ?>
</head>
<body>
<div class="sv-auth">
    <div class="sv-auth-card">
        <?= View::partial('partials/flash', ['messages' => Flash::pull()]) ?>
        <?= $content ?>
        <div class="d-flex justify-content-center gap-2 mt-3">
            <?= View::partial('partials/theme-menu') ?>
            <?= View::partial('partials/language-menu', ['alignment' => 'dropdown-menu-start']) ?>
        </div>
        <p class="small text-center text-secondary mt-3 mb-0"><a class="link-secondary" href="<?= e(\Sernuvio\Core\License::source()) ?>" target="_blank" rel="noopener"><?= e(t('license.source')) ?></a> · AGPL-3.0 · <?= e(\Sernuvio\Core\License::COPYRIGHT) ?></p>
    </div>
</div>
<script src="<?= e(asset('/assets/vendor/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('/assets/app.js')) ?>"></script>
</body>
</html>
