<?php
/**
 * Angaben nur für Windows, beim Anlegen und beim Neuaufsetzen. Sichtbar, sobald Windows gewählt ist (vms.js).
 *
 * @var string $id Vorsilbe der Felder @var array<string, array<string, mixed>> $isos @var string $from
 */
?>
<div class="col-12 col-md-6 d-none" data-sv-os="windows">
    <label class="form-label" for="<?= e($id) ?>-edition"><?= e(t('vms.windows_edition')) ?></label>
    <select class="form-select" id="<?= e($id) ?>-edition" name="edition" required>
        <?php foreach ($isos as $iso => $i): foreach ($i['editions'] as $nr => $name): ?><option value="<?= (int) $nr ?>" data-sv-image="<?= e($iso) ?>"<?= $nr === $i['default'] ? ' data-sv-default' : '' ?>><?= e($name) ?></option><?php endforeach; endforeach; ?>
    </select>
    <div class="form-text"><?= e(t('vms.windows_edition_hint')) ?></div>
</div>
<div class="col-12 col-md-6 d-none" data-sv-os="windows">
    <label class="form-label" for="<?= e($id) ?>-key"><?= e(t('vms.windows_key')) ?></label>
    <input class="form-control font-monospace" id="<?= e($id) ?>-key" name="product_key" maxlength="29" pattern="[A-Za-z0-9]{5}(-[A-Za-z0-9]{5}){4}" placeholder="XXXXX-XXXXX-XXXXX-XXXXX-XXXXX" autocomplete="off" spellcheck="false">
    <div class="form-text"><?= e(t('vms.windows_key_hint')) ?></div>
</div>
<div class="col-12 col-md-6 d-none" data-sv-os="windows">
    <label class="form-label" for="<?= e($id) ?>-from"><?= e(t('vms.desktop_from')) ?></label>
    <input class="form-control font-monospace" id="<?= e($id) ?>-from" name="rdp_from" value="<?= e($from) ?>" placeholder="198.51.100.7" autocapitalize="none" spellcheck="false">
    <div class="form-text"><?= e(t('vms.desktop_from_hint')) ?></div>
</div>
