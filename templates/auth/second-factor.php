<?php
/** @var ?string $error */
?>
<div class="text-center mb-4">
    <span class="sv-brand-mark mx-auto mb-3" style="width: 48px; height: 48px; flex-basis: 48px">
        <?= icon('shield') ?>
    </span>
    <h1 class="h4 mb-1"><?= e(t('login.twofa_title')) ?></h1>
</div>

<div class="card">
    <div class="card-body p-4">
        <?php if (isset($error) && $error !== null): ?>
            <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                <div><?= e($error) ?></div>
            </div>
        <?php endif; ?>
        <p class="text-secondary small"><?= e(t('login.twofa_hint')) ?></p>
        <form method="post" action="/login/2fa" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <input type="text" class="form-control form-control-lg sv-mono text-center" id="code" name="code"
                       inputmode="text" autocomplete="one-time-code" required autofocus>
            </div>
            <button type="submit" class="btn btn-primary w-100"><?= e(t('login.twofa_submit')) ?></button>
        </form>
        <p class="text-secondary small mt-3 mb-0"><?= e(t('login.twofa_recovery')) ?></p>
    </div>
</div>
<div class="text-center mt-3">
    <a href="/login" class="small"><?= e(t('reset.back_to_login')) ?></a>
</div>
