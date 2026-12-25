<?php
declare(strict_types=1);

/**
 * @var string $panelUrl
 * @var bool $ran
 */
?>
<h1 class="h4"><?= e(t('setup.closed_title')) ?></h1>
<p class="text-secondary"><?= e(t('setup.closed_intro')) ?></p>
<?php if ($ran): ?><a class="btn btn-primary" href="<?= e($panelUrl) ?>"><?= e(t('setup.open_panel')) ?></a><?php endif; ?>
