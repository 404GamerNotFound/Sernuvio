<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($title ?? '') ?> · <?= e(Sernuvio\Core\App::config('name', 'Sernuvio')) ?></title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='8' fill='%233b5bdb'/%3E%3Cpath d='M16 7l9 4.5-9 4.5-9-4.5zM7 16l9 4.5 9-4.5M7 20.5l9 4.5 9-4.5' fill='none' stroke='%23fff' stroke-width='2' stroke-linejoin='round'/%3E%3C/svg%3E">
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
