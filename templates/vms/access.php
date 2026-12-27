<?php
/** Kennwort und SSH-Schlüssel, beim Anlegen und beim Neuaufsetzen. @var string $id Vorsilbe der Felder @var string $keys */
use Sernuvio\Core\VmManager;
?>
<div class="col-12 col-md-6">
    <label class="form-label" for="<?= e($id) ?>-password"><?= e(t('vms.root_password')) ?></label>
    <input class="form-control" type="password" id="<?= e($id) ?>-password" name="password" minlength="<?= VmManager::MIN_PASSWORD ?>" maxlength="200" autocomplete="new-password" required>
    <div class="form-text"><?= e(t('vms.root_password_hint', ['count' => VmManager::MIN_PASSWORD])) ?></div>
</div>
<div class="col-12 col-md-6">
    <label class="form-label" for="<?= e($id) ?>-keys"><?= e(t('vms.ssh_keys')) ?></label>
    <textarea class="form-control font-monospace small" id="<?= e($id) ?>-keys" name="ssh_keys" rows="2" placeholder="ssh-ed25519 AAAA…" spellcheck="false"><?= e($keys) ?></textarea>
    <div class="form-text"><?= e(t('vms.ssh_keys_hint')) ?></div>
</div>
