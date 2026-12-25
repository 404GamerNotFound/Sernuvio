<?php
declare(strict_types=1);

/** @var bool $error */
?>
<h1 class="h4"><?= e(t('setup.code_title')) ?></h1>
<p class="text-secondary"><?= e(t('setup.code_intro')) ?></p>
<form method="post" action="/code" data-setup-code>
    <div class="mb-3">
        <label class="form-label" for="code"><?= e(t('setup.code')) ?></label>
        <input class="form-control form-control-lg sv-mono<?= $error ? ' is-invalid' : '' ?>" id="code" name="code" maxlength="40"
               placeholder="XXXX-XXXX-XXXX-XXXX" autocomplete="off" autocapitalize="characters" spellcheck="false" required autofocus>
        <?php if ($error): ?><div class="invalid-feedback"><?= e(t('setup.code_wrong')) ?></div><?php endif; ?>
    </div>
    <button class="btn btn-primary" type="submit"><?= e(t('setup.next')) ?></button>
</form>
