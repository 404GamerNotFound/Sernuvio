<?php
use Sernuvio\Core\App;
use Sernuvio\Core\ClusterLogin;
use Sernuvio\Core\PasswordReset;
?>
<div class="text-center mb-4">
    <span class="sv-brand-mark mx-auto mb-3" style="width: 48px; height: 48px; flex-basis: 48px">
        <?= icon('stack') ?>
    </span>
    <h1 class="h4 mb-1"><?= e(App::config('name', 'Sernuvio')) ?></h1>
    <p class="text-secondary small mb-0"><?= e(t('auth.subtitle')) ?></p>
</div>

<div class="card">
    <div class="card-body p-4">
        <?php if ($error !== null): ?>
            <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                <div><?= e($error) ?></div>
            </div>
        <?php endif; ?>

        <form method="post" action="/login" novalidate>
            <?= csrf_field() ?>
            <div class="mb-3">
                <label for="email" class="form-label"><?= e(t('auth.login')) ?></label>
                <input type="text" class="form-control" id="email" name="email" maxlength="190" autocapitalize="none" spellcheck="false"
                       value="<?= e($email) ?>" required autofocus autocomplete="username">
            </div>
            <div class="mb-4">
                <label for="password" class="form-label"><?= e(t('auth.password')) ?></label>
                <input type="password" class="form-control" id="password" name="password"
                       required autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-primary w-100"><?= e(t('auth.submit')) ?></button>
        </form>
        <?php if (PasswordReset::available()): ?>
            <div class="text-center mt-3">
                <a href="/password/forgot" class="small"><?= e(t('auth.forgot_link')) ?></a>
            </div>
        <?php endif; ?>
        <?php if (ClusterLogin::canReceive()): ?>
            <form method="post" action="/cluster-login/start" class="mt-3">
                <?= csrf_field() ?>
                <button type="submit" class="btn sv-chip w-100"><?= e(t('cluster_login.sign_in')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>
<?= \Sernuvio\Core\Plugins::slot('login') ?>
