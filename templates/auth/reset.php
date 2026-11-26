<?php
/** @var string $token @var string $error @var bool $valid @var bool $done @var int $minLength */
?>
<div class="text-center mb-4">
    <span class="sv-brand-mark mx-auto mb-3" style="width: 48px; height: 48px; flex-basis: 48px">
        <?= icon('stack') ?>
    </span>
    <h1 class="h4 mb-1"><?= e(t('reset.title')) ?></h1>
</div>

<div class="card">
    <div class="card-body p-4">
        <?php if ($done): ?>
            <div class="alert alert-success" role="status"><?= e(t('reset.done')) ?></div>
        <?php elseif (!$valid): ?>
            <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                <div><?= e(t('reset.invalid')) ?></div>
            </div>
        <?php else: ?>
            <?php if ($error !== ''): ?>
                <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e($error) ?></div>
                </div>
            <?php endif; ?>
            <p class="text-secondary small"><?= e(t('reset.set_hint', ['minutes' => \Sernuvio\Repositories\PasswordResetRepository::LIFETIME_MINUTES])) ?></p>
            <form method="post" action="/password/reset" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <div class="mb-3">
                    <label for="new_password" class="form-label"><?= e(t('account.new_password')) ?></label>
                    <input type="password" class="form-control" id="new_password" name="new_password"
                           required autocomplete="new-password" minlength="<?= (int) $minLength ?>" autofocus>
                    <div class="form-text"><?= e(t('account.password_hint', ['count' => $minLength])) ?></div>
                </div>
                <div class="mb-4">
                    <label for="new_password_confirm" class="form-label"><?= e(t('account.repeat_password')) ?></label>
                    <input type="password" class="form-control" id="new_password_confirm" name="new_password_confirm"
                           required autocomplete="new-password" minlength="<?= (int) $minLength ?>">
                </div>
                <button type="submit" class="btn btn-primary w-100"><?= e(t('reset.submit')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>
<div class="text-center mt-3">
    <a href="/login" class="small"><?= e(t('reset.back_to_login')) ?></a>
</div>
