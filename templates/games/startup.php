<?php
$variables = $data['startup']['data'] ?? [];
?>
<section class="card">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.startup')) ?></h2></div>
    <div class="card-body">
        <?php if ($variables === []): ?>
            <p class="mb-0 text-secondary"><?= e(t('games.startup_empty')) ?></p>
        <?php endif; ?>
        <div class="row g-3">
            <?php foreach ($variables as $index => $item): ?>
                <?php $variable = $item['attributes']; ?>
                <div class="col-md-6">
                    <form method="post" action="<?= e($base) ?>/variable" class="border rounded p-3 h-100">
                        <?= csrf_field() ?>
                        <input type="hidden" name="key" value="<?= e($variable['env_variable']) ?>">
                        <label for="game-variable-<?= (int) $index ?>" class="form-label fw-semibold"><?= e($variable['name']) ?></label>
                        <div class="input-group">
                            <input id="game-variable-<?= (int) $index ?>" class="form-control font-monospace" name="value" maxlength="16384"
                                   value="<?= e($variable['server_value'] ?? $variable['default_value'] ?? '') ?>" <?= empty($variable['is_editable']) ? 'readonly' : '' ?>>
                            <?php if (!empty($variable['is_editable'])): ?>
                                <button class="btn sv-chip"><?= e(t('games.save')) ?></button>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($variable['description'])): ?>
                            <p class="form-text mb-0"><?= e($variable['description']) ?></p>
                        <?php endif; ?>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
