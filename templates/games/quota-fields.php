<?php
use Sernuvio\Core\GameQuota;
use Sernuvio\Core\QuotaManager;

$forUser = isset($user);
$inherited = $forUser ? GameQuota::limit([], $plan) : [];
?>
<section class="card mb-3" id="game-limits">
    <div class="card-header bg-transparent fw-medium"><?= e(t('games.quota_heading')) ?></div>
    <?php if ($forUser): ?>
        <form method="post" action="/users/<?= (int) $user['id'] ?>/game-limits">
            <?= csrf_field() ?>
    <?php endif; ?>
    <div class="card-body row g-3">
        <?php foreach (GameQuota::LIMITS as $field): ?>
            <div class="col-12 col-sm-6 col-xl-3">
                <label class="form-label" for="game-quota-<?= e($field) ?>"><?= e(t('games.quota_' . $field)) ?></label>
                <input type="number" class="form-control" id="game-quota-<?= e($field) ?>" name="<?= e($field) ?>" min="0" max="<?= QuotaManager::clampLimit(PHP_INT_MAX) ?>"
                       value="<?= e($forUser ? ($user[$field] ?? '') : ($plan[$field] ?? 0)) ?>"
                       <?= $forUser ? 'placeholder="' . e($inherited[$field]) . '"' : '' ?>>
                <?php if ($forUser): ?>
                    <div class="form-text"><?= e(t('games.quota_used', ['used' => $state[$field]['used']])) ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="col-12 small text-secondary"><?= e(t($forUser ? 'games.quota_override_hint' : 'games.quota_plan_hint')) ?></div>
        <?php if ($forUser): ?>
            <div class="col-12"><button class="btn sv-chip" type="submit"><?= e(t('common.save')) ?></button></div>
        <?php endif; ?>
    </div>
    <?php if ($forUser): ?></form><?php endif; ?>
</section>
