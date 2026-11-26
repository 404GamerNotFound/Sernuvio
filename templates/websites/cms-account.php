<?php
declare(strict_types=1);

use Sernuvio\Core\Auth;
?>
<div class="row g-2">
    <div class="col-sm-5">
        <label class="form-label" for="cms-username"><?= e(t('cms.username')) ?></label>
        <input class="form-control" id="cms-username" name="cms_username" maxlength="60"
               pattern="[A-Za-z0-9][A-Za-z0-9_.\-]{2,59}" autocomplete="off" required>
    </div>
    <div class="col-sm-7">
        <label class="form-label" for="cms-email"><?= e(t('cms.email')) ?></label>
        <input class="form-control" id="cms-email" type="email" name="cms_email" maxlength="100"
               value="<?= e((string) (Auth::user()['email'] ?? '')) ?>" required>
    </div>
    <div class="col-12">
        <label class="form-label" for="cms-password"><?= e(t('cms.password')) ?></label>
        <input class="form-control" id="cms-password" type="password" name="cms_password"
               minlength="12" maxlength="64" autocomplete="new-password" aria-describedby="cms-password-help" required>
        <p class="form-text mb-0" id="cms-password-help"><?= e(t('cms.password_hint')) ?></p>
    </div>
</div>
