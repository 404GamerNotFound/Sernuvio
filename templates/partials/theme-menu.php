<div class="dropdown">
    <button class="btn btn-sm sv-chip d-inline-flex align-items-center" type="button"
            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?= e(t('nav.theme')) ?>">
        <?= icon('theme-dark') ?>
    </button>
    <ul class="dropdown-menu dropdown-menu-end">
        <?php foreach (['light' => 'nav.theme_light', 'dark' => 'nav.theme_dark', 'auto' => 'nav.theme_auto'] as $value => $key): ?>
            <li>
                <button type="button" class="dropdown-item d-flex align-items-center gap-2" data-sv-theme-value="<?= e($value) ?>">
                    <?= icon($value === 'dark' ? 'theme-dark' : ($value === 'light' ? 'theme-light' : 'settings')) ?>
                    <span><?= e(t($key)) ?></span>
                </button>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
