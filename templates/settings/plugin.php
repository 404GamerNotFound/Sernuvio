<?php
declare(strict_types=1);

/** Einstellungen eines Plugins. @var \Sernuvio\Plugin\Plugin $plugin */
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e($plugin->name()) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('plugins.settings')) ?></p>
</div>
<form class="card" method="post" action="/settings/system/plugins/<?= e($plugin->key()) ?>" autocomplete="off">
    <?= csrf_field() ?>
    <div class="card-body">
        <?php foreach ($plugin->fields() as $name => $f): ?>
            <?php
            $art = $f['type'] ?? 'text';
            $wert = $plugin->setting($name);
            $id = 'plugin-' . $name;
            $label = $plugin->label((string) ($f['label'] ?? $name));
            $hinweis = $plugin->label((string) ($f['hint'] ?? ''));
            ?>
            <div class="mb-3">
                <?php if ($art === 'bool'): ?>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="<?= e($id) ?>" name="s[<?= e($name) ?>]" value="1" <?= $wert ? 'checked' : '' ?>>
                        <label class="form-check-label" for="<?= e($id) ?>"><?= e($label) ?></label>
                    </div>
                <?php else: ?>
                    <label class="form-label" for="<?= e($id) ?>"><?= e($label) ?></label>
                    <?php if ($art === 'select'): ?>
                        <select class="form-select" id="<?= e($id) ?>" name="s[<?= e($name) ?>]">
                            <?php foreach ($f['options'] ?? [] as $k => $text): ?>
                                <option value="<?= e($k) ?>" <?= (string) $k === $wert ? 'selected' : '' ?>><?= e($plugin->label((string) $text)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php elseif ($art === 'textarea'): ?>
                        <textarea class="form-control" rows="4" id="<?= e($id) ?>" name="s[<?= e($name) ?>]"><?= e($wert) ?></textarea>
                    <?php elseif ($art === 'password'): ?>
                        <input class="form-control" type="password" id="<?= e($id) ?>" name="s[<?= e($name) ?>]" autocomplete="new-password"
                               placeholder="<?= $wert === '' ? '' : e(t('plugins.password_kept')) ?>">
                    <?php else: ?>
                        <input class="form-control" type="<?= $art === 'number' ? 'number' : 'text' ?>" id="<?= e($id) ?>" name="s[<?= e($name) ?>]" value="<?= e($wert) ?>"
                               <?= isset($f['min']) ? 'min="' . (int) $f['min'] . '"' : '' ?> <?= isset($f['max']) ? 'max="' . (int) $f['max'] . '"' : '' ?>>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ($hinweis !== ''): ?><div class="form-text"><?= e($hinweis) ?></div><?php endif; ?>
            </div>
        <?php endforeach; ?>
        <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
    </div>
</form>
