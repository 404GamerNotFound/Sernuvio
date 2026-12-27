<?php
/** Kontingent an Spieleservern oder virtuellen Maschinen, am Paket und am Konto. @var class-string $class @var string $text @var string $kind */
use Sernuvio\Core\GameQuota;
use Sernuvio\Core\QuotaManager;

$class ??= GameQuota::class;
$text ??= 'games';
$kind ??= 'game';

$forUser = isset($user);
$inherited = $forUser ? $class::limit([], $plan) : [];
?>
<section class="card mb-3" id="<?= e($kind) ?>-limits">
    <div class="card-header bg-transparent fw-medium"><?= e(t($text . '.quota_heading')) ?></div>
    <?php if ($forUser): ?>
        <form method="post" action="/users/<?= (int) $user['id'] ?>/<?= e($kind) ?>-limits">
            <?= csrf_field() ?>
    <?php endif; ?>
    <div class="card-body row g-3">
        <?php foreach ($class::LIMITS as $field): ?>
            <div class="col-12 col-sm-6 col-xl-3">
                <label class="form-label" for="<?= e($kind) ?>-quota-<?= e($field) ?>"><?= e(t($text . '.quota_' . $field)) ?></label>
                <input type="number" class="form-control" id="<?= e($kind) ?>-quota-<?= e($field) ?>" name="<?= e($field) ?>" min="0" max="<?= QuotaManager::clampLimit(PHP_INT_MAX) ?>"
                       value="<?= e($forUser ? ($user[$field] ?? '') : ($plan[$field] ?? 0)) ?>"
                       <?= $forUser ? 'placeholder="' . e($inherited[$field]) . '"' : '' ?>>
                <?php if ($forUser): ?>
                    <div class="form-text"><?= e(t('games.quota_used', ['used' => $state[$field]['used']])) ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="col-12 small text-secondary"><?= e(t($text . ($forUser ? '.quota_override_hint' : '.quota_plan_hint'))) ?></div>
        <?php if ($forUser): ?>
            <div class="col-12"><button class="btn sv-chip" type="submit"><?= e(t('common.save')) ?></button></div>
        <?php endif; ?>
    </div>
    <?php if ($forUser): ?></form><?php endif; ?>
</section>
