<?php
/** Hochladen der ISO-Datei (public/assets/vms.js). @var bool $busy die letzte Datei wird noch vorbereitet */
use Sernuvio\Core\Csrf;
?>
<div data-sv-iso data-sv-iso-csrf="<?= e(Csrf::token()) ?>" data-sv-iso-failed="<?= e(t('vms.windows_upload_failed')) ?>" data-sv-iso-retry="<?= e(t('vms.windows_retry')) ?>" data-sv-iso-done="<?= e(t('vms.windows_uploaded')) ?>">
    <label class="form-label" for="vm-iso"><?= e(t('vms.windows_file')) ?></label>
    <div class="d-flex flex-wrap gap-2">
        <input class="form-control flex-grow-1 w-auto" type="file" id="vm-iso" accept=".iso"<?= $busy ? ' disabled' : '' ?>>
        <button class="btn btn-primary" type="button" data-sv-iso-start disabled><?= e(t('vms.windows_upload')) ?></button>
        <button class="btn sv-chip d-none" type="button" data-sv-iso-stop><?= e(t('vms.windows_pause')) ?></button>
    </div>
    <div class="form-text"><?= e(t('vms.windows_file_hint')) ?></div>
    <div class="d-none mt-2" data-sv-iso-progress>
        <div class="progress" style="height: .5rem" role="progressbar" aria-label="<?= e(t('vms.windows_upload')) ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width: 0"></div></div>
    </div>
    <div class="small mt-1" role="status" data-sv-iso-text></div>
</div>
