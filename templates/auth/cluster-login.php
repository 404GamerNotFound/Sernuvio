<?php
declare(strict_types=1);

use Sernuvio\Core\Security;
?>
<section class="card">
    <div class="card-body p-4">
        <h1 class="h5 mb-3"><?= e(t('cluster_login.title')) ?></h1>
        <?php if ($step === 'confirm'): ?>
            <p><?= e(t('cluster_login.confirm', ['target' => $target])) ?></p>
            <form method="post" action="/cluster-login/authorize">
                <?= csrf_field() ?>
                <input type="hidden" name="target" value="<?= e($target) ?>">
                <input type="hidden" name="challenge" value="<?= e($challenge) ?>">
                <button class="btn btn-primary" type="submit"><?= e(t('cluster_login.approve')) ?></button>
                <a class="btn sv-chip" href="/"><?= e(t('common.cancel')) ?></a>
            </form>
        <?php elseif ($step === 'handoff'): ?>
            <a class="btn btn-primary" id="cluster-login-destination" href="<?= e($destination) ?>" rel="noreferrer">
                <?= e(t('cluster_login.sign_in')) ?>
            </a>
            <script nonce="<?= e(Security::nonce()) ?>">
                location.replace(document.getElementById('cluster-login-destination').href);
            </script>
        <?php elseif ($step === 'complete'): ?>
            <p><?= e(t('cluster_login.completing')) ?></p>
            <form id="cluster-login-complete" method="post" action="/cluster-login/complete" hidden>
                <?= csrf_field() ?>
                <input type="hidden" name="assertion">
            </form>
            <a class="btn sv-chip" href="/login"><?= e(t('cluster_login.restart')) ?></a>
            <script nonce="<?= e(Security::nonce()) ?>">
                (() => {
                    const assertion = location.hash.slice(1);
                    history.replaceState(null, '', location.pathname);
                    if (!/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/.test(assertion) || assertion.length > 2048) return;
                    const form = document.getElementById('cluster-login-complete');
                    form.elements.assertion.value = assertion;
                    form.requestSubmit();
                })();
            </script>
        <?php else: ?>
            <p class="text-body-secondary"><?= e(t($step === 'role' ? 'cluster_login.role_required' : 'cluster_login.invalid')) ?></p>
            <?php if ($step === 'role'): ?>
                <form method="post" action="/logout">
                    <?= csrf_field() ?>
                    <button class="btn sv-chip" type="submit"><?= e(t('nav.logout')) ?></button>
                </form>
            <?php else: ?>
                <a class="btn sv-chip" href="/login"><?= e(t('cluster_login.restart')) ?></a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
