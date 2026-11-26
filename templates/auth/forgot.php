<?php
/** @var ?string $message */
?>
<div class="text-center mb-4">
    <span class="sv-brand-mark mx-auto mb-3" style="width: 48px; height: 48px; flex-basis: 48px">
        <?= icon('stack') ?>
    </span>
    <h1 class="h4 mb-1"><?= e(t('reset.title')) ?></h1>
</div>

<div class="card">
    <div class="card-body p-4">
        <?php if (isset($message) && $message !== null): ?>
            <div class="alert alert-success" role="status"><?= e($message) ?></div>
        <?php else: ?>
            <p class="text-secondary small"><?= e(t('reset.forgot_hint')) ?></p>
            <form method="post" action="/password/forgot" novalidate>
                <?= csrf_field() ?>
                <div class="mb-4">
                    <label for="email" class="form-label"><?= e(t('auth.email')) ?></label>
                    <input type="email" class="form-control" id="email" name="email" required autofocus autocomplete="username">
                </div>
                <button type="submit" class="btn btn-primary w-100"><?= e(t('reset.send_link')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>
<div class="text-center mt-3">
    <a href="/login" class="small"><?= e(t('reset.back_to_login')) ?></a>
</div>
