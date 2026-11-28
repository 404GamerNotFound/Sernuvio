<?php
/**
 * Mail-Kontingent: im Paketformular (nur Felder) oder auf der Benutzerseite (eigenes Formular
 * mit Belegung; leere Felder übernehmen den Wert aus dem Paket).
 *
 * @var array<string, mixed>|null $plan
 * @var array<string, mixed> $user  nur auf der Benutzerseite
 * @var array<string, array{used: int, limit: int}> $state  nur auf der Benutzerseite
 */
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\QuotaManager;

$forUser = isset($user);
$plan ??= null;
$geerbt = $forUser ? MailQuota::limit([], $plan) : [];
?>
<section class="card mb-3" id="mail-limits">
    <div class="card-header bg-transparent fw-medium"><?= e(t('mail.quota_heading')) ?></div>
    <?php if ($forUser): ?>
        <form method="post" action="/users/<?= (int) $user['id'] ?>/mail-limits">
            <?= csrf_field() ?>
    <?php endif; ?>
    <div class="card-body row g-3">
        <?php foreach (MailQuota::LIMITS as $feld): ?>
            <div class="col-12 col-sm-6 col-xl-4">
                <label class="form-label" for="mail-quota-<?= e($feld) ?>"><?= e(t('mail.quota_' . $feld)) ?></label>
                <div class="input-group">
                    <input type="number" class="form-control" id="mail-quota-<?= e($feld) ?>" name="<?= e($feld) ?>" min="0"
                           max="<?= QuotaManager::clampLimit(PHP_INT_MAX) ?>"
                           value="<?= e((string) ($forUser ? ($user[$feld] ?? '') : ($plan[$feld] ?? 0))) ?>"
                           <?= $forUser ? 'placeholder="' . e((string) $geerbt[$feld]) . '"' : '' ?>>
                    <?php if (str_ends_with($feld, '_mb')): ?>
                        <span class="input-group-text">MB</span>
                    <?php endif; ?>
                </div>
                <?php if ($forUser && isset($state[$feld])): ?>
                    <div class="form-text"><?= e(t('mail.quota_used', ['used' => $state[$feld]['used']])) ?></div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
        <div class="col-12 small text-secondary"><?= e(t($forUser ? 'mail.quota_override_hint' : 'mail.quota_plan_hint')) ?></div>
        <?php if ($forUser): ?>
            <div class="col-12"><button class="btn sv-chip" type="submit"><?= e(t('common.save')) ?></button></div>
        <?php endif; ?>
    </div>
    <?php if ($forUser): ?></form><?php endif; ?>
</section>
