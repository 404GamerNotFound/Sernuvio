<?php
/** @var string $alignment */
$alignment ??= 'dropdown-menu-end';
?>
<div class="dropdown">
    <button class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2" type="button"
            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e(t('nav.language')) ?>">
        <?= icon('language') ?>
        <span class="d-none d-sm-inline"><?= e(Sernuvio\Core\Translator::SUPPORTED[Sernuvio\Core\Translator::locale()]) ?></span>
    </button>
    <ul class="dropdown-menu <?= e($alignment) ?>">
        <?php foreach (Sernuvio\Core\Translator::SUPPORTED as $code => $label): ?>
            <li>
                <a class="dropdown-item d-flex align-items-center justify-content-between gap-3<?= $code === Sernuvio\Core\Translator::locale() ? ' active' : '' ?>"
                   href="/language/<?= e($code) ?>" lang="<?= e($code) ?>">
                    <span><?= e($label) ?></span>
                    <?php if ($code === Sernuvio\Core\Translator::locale()): ?><?= icon('check') ?><?php endif; ?>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
