<?php
declare(strict_types=1);

/**
 * Der eine Schritt des Anmeldedienstes, den ein Mensch sieht: die Zustimmung.
 *
 * @var string $step
 * @var string $website
 * @var list<string> $scopes
 * @var string $support
 */
$beschreibung = [
    'openid' => 'openid.scope_openid',
    'profile' => 'openid.scope_profile',
    'email' => 'openid.scope_email',
];
?>
<section class="card">
    <div class="card-body p-4">
        <h1 class="h5 mb-3"><?= e(t('openid.title')) ?></h1>

        <?php if ($step === 'confirm'): ?>
            <p><?= e(t('openid.confirm', ['website' => $website])) ?></p>

            <ul class="list-unstyled small text-body-secondary mb-3">
                <?php foreach ($scopes as $bereich): ?>
                    <?php if (isset($beschreibung[$bereich])): ?>
                        <li class="d-flex align-items-start gap-2 mb-1">
                            <?= icon('ok', 'mt-1 flex-shrink-0') ?>
                            <span><?= e(t($beschreibung[$bereich])) ?></span>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>

            <p class="small text-body-secondary"><?= e(t('openid.once')) ?></p>

            <form method="post" action="/oauth/authorize/approve">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= e(t('openid.approve')) ?></button>
                <a class="btn sv-chip" href="/"><?= e(t('common.cancel')) ?></a>
            </form>

        <?php elseif ($step === 'denied'): ?>
            <p><?= e(t('openid.denied', ['website' => $website])) ?></p>
            <?php if ($support !== ''): ?>
                <p class="small text-body-secondary"><?= e(t('openid.support', ['contact' => $support])) ?></p>
            <?php endif; ?>
            <form method="post" action="/logout">
                <?= csrf_field() ?>
                <button class="btn sv-chip" type="submit"><?= e(t('openid.other_account')) ?></button>
            </form>

        <?php elseif ($step === 'expired'): ?>
            <p class="text-body-secondary"><?= e(t('openid.expired')) ?></p>

        <?php else: ?>
            <p class="text-body-secondary"><?= e(t('openid.invalid')) ?></p>
        <?php endif; ?>
    </div>
</section>
