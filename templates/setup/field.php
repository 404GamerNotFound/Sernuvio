<?php
declare(strict_types=1);

/**
 * Ein Eingabefeld der Web-Einrichtung mit Beschriftung, Hinweis und Fehler.
 *
 * @var string $name
 * @var string $label Schlüssel
 * @var string $value
 * @var array<string, string> $errors
 */
$type ??= 'text';
$hint ??= '';
$required ??= true;
$attributes ??= '';
$fehler = $errors[$name] ?? null;
?>
<div class="mb-3">
    <label class="form-label" for="<?= e($name) ?>"><?= e(t($label)) ?></label>
    <input class="form-control<?= $fehler !== null ? ' is-invalid' : '' ?>" type="<?= e($type) ?>" id="<?= e($name) ?>" name="<?= e($name) ?>"
           value="<?= e($value) ?>"<?= $required ? ' required' : '' ?><?= $fehler !== null || $hint !== '' ? ' aria-describedby="' . e($name) . '-text"' : '' ?> <?= $attributes ?>>
    <?php if ($fehler !== null || $hint !== ''): ?>
        <div id="<?= e($name) ?>-text">
            <?php if ($fehler !== null): ?><div class="invalid-feedback d-block"><?= e(t($fehler, ['name' => $value, 'ip' => $ip ?? ''])) ?></div><?php endif; ?>
            <?php if ($hint !== ''): ?><div class="form-text"><?= e(t($hint)) ?></div><?php endif; ?>
        </div>
    <?php endif; ?>
</div>
