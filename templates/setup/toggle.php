<?php
declare(strict_types=1);

/**
 * Ein Schalter der Web-Einrichtung.
 *
 * @var string $name
 * @var bool $on
 * @var string $label Schlüssel
 * @var string $hint Schlüssel
 * @var string $parent Schalter, ohne den es diesen nicht gibt, sonst leer
 */
$parent ??= '';
?>
<div class="form-check form-switch sv-setup-toggle<?= $parent !== '' ? ' ms-4' : '' ?>"<?= $parent !== '' ? ' data-setup-needs="' . e($parent) . '"' : '' ?>>
    <input class="form-check-input" type="checkbox" role="switch" id="<?= e($name) ?>" name="<?= e($name) ?>" value="1"<?= $on ? ' checked' : '' ?>
           aria-describedby="<?= e($name) ?>-text">
    <label class="form-check-label fw-medium" for="<?= e($name) ?>"><?= e(t($label)) ?></label>
    <div class="small text-secondary" id="<?= e($name) ?>-text"><?= e(t($hint)) ?></div>
</div>
