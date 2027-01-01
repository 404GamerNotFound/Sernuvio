<?php
/** @var array<string, mixed> $values @var string $preset */
use Sernuvio\Core\Containers;
use Sernuvio\Core\View;
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('ct.new')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('ct.new_intro')) ?></p>
</div>

<h2 class="h6 text-secondary mb-2"><?= e(t('ct.presets')) ?></h2>
<div class="d-flex flex-wrap gap-2 mb-4">
    <a class="btn btn-sm <?= $preset === '' ? 'btn-primary' : 'sv-chip' ?>" href="/containers/new"><?= e(t('ct.preset_none')) ?></a>
    <?php foreach (Containers::PRESETS as $kennung => $x): ?>
        <a class="btn btn-sm <?= $preset === $kennung ? 'btn-primary' : 'sv-chip' ?>" href="/containers/new?preset=<?= e($kennung) ?>"<?= $preset === $kennung ? ' aria-current="true"' : '' ?>><?= e($x['name']) ?></a>
    <?php endforeach; ?>
</div>

<form class="card mb-4" method="post" action="/containers">
    <?= csrf_field() ?>
    <div class="card-body">
        <?= View::partial('containers/fields', ['v' => $values]) ?>
        <div class="alert alert-warning small mt-3" role="note"><?= e(t('ct.trust')) ?></div>
        <button class="btn btn-primary" type="submit"><?= e(t('ct.create')) ?></button>
        <a class="btn sv-chip" href="/containers"><?= e(t('common.cancel')) ?></a>
    </div>
</form>
