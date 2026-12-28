<?php
/** Konto sperren oder freigeben. @var array<string, mixed> $user */
$gesperrt = $user['suspended_at'] !== null;
?>
<form method="post" action="/customers/<?= (int) $user['id'] ?>/suspend" class="d-grid gap-2" style="max-width: 32rem">
    <?= csrf_field() ?>
    <?php if ($gesperrt): ?>
        <div><?= e(t('customers.suspended_since', ['date' => substr((string) $user['suspended_at'], 0, 10)])) ?><?php if ((string) $user['suspend_reason'] !== ''): ?> · <?= e((string) $user['suspend_reason']) ?><?php endif; ?></div>
        <button type="submit" class="btn btn-primary"><?= e(t('customers.unsuspend')) ?></button>
    <?php else: ?>
        <div class="form-text mt-0"><?= e(t('customers.suspend_hint')) ?></div>
        <input class="form-control" name="reason" maxlength="250" placeholder="<?= e(t('customers.reason')) ?>" aria-label="<?= e(t('customers.reason')) ?>">
        <button type="submit" class="btn btn-outline-danger"><?= e(t('customers.suspend')) ?></button>
    <?php endif; ?>
</form>
