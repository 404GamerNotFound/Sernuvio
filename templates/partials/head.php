<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title ?? '') ?> · <?= e(Sernuvio\Core\App::config('name', 'Sernuvio')) ?></title>
<link rel="stylesheet" href="<?= e(asset('/assets/vendor/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('/assets/app.css')) ?>">
<?= \Sernuvio\Core\Themes::head() ?>
<?php foreach (\Sernuvio\Core\Plugins::assets('css') as $style): ?>
<link rel="stylesheet" href="<?= e($style) ?>">
<?php endforeach; ?>
<?php foreach (($styles ?? []) as $style): ?>
<link rel="stylesheet" href="<?= e(asset($style)) ?>">
<?php endforeach; ?>
<script nonce="<?= e(Sernuvio\Core\Security::nonce()) ?>">
    // Farbmodus sofort setzen, damit beim Laden nichts aufblitzt
    (function () {
        try {
            var saved = localStorage.getItem('sernuvio-theme') || 'auto';
            var dark = saved === 'dark'
                || (saved === 'auto' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            document.documentElement.setAttribute('data-bs-theme', dark ? 'dark' : 'light');
        } catch (error) {
            document.documentElement.setAttribute('data-bs-theme', 'light');
        }
    })();
</script>
