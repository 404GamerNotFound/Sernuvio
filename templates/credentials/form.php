<?php
/**
 * @var list<array<string, mixed>> $websites
 * @var list<string> $types
 * @var int $selectedWebsite
 * @var string $returnTo
 * @var bool $lockWebsite  Webseite ist vorgegeben und wird nur angezeigt
 */
$uid = 'c' . bin2hex(random_bytes(3));
$host = \Sernuvio\Core\Hosting::accessHost();
?>
<form method="post" action="/credentials" class="row g-3" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="return_to" value="<?= e($returnTo) ?>">

    <?php if ($lockWebsite): ?>
        <input type="hidden" name="website_id" value="<?= (int) $selectedWebsite ?>">
    <?php else: ?>
        <div class="col-12 col-md-6">
            <label for="<?= $uid ?>-website" class="form-label"><?= e(t('credentials.website')) ?></label>
            <select class="form-select" id="<?= $uid ?>-website" name="website_id" required>
                <?php foreach ($websites as $website): ?>
                    <option value="<?= (int) $website['id'] ?>"<?= $selectedWebsite === (int) $website['id'] ? ' selected' : '' ?>>
                        <?= e($website['name']) ?> — <?= e($website['domain']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    <?php endif; ?>

    <div class="col-6 col-md-3">
        <label for="<?= $uid ?>-type" class="form-label"><?= e(t('credentials.type')) ?></label>
        <select class="form-select" id="<?= $uid ?>-type" name="type">
            <?php foreach ($types as $type): ?>
                <option value="<?= e($type) ?>"><?= e(strtoupper($type)) ?></option>
            <?php endforeach; ?>
        </select>
    </div>

    <div class="col-12 col-md-3">
        <label for="<?= $uid ?>-username" class="form-label"><?= e(t('credentials.username')) ?></label>
        <input type="text" class="form-control sv-mono" id="<?= $uid ?>-username" name="username"
               required autocomplete="off">
    </div>

    <div class="col-12 col-md-3">
        <label for="<?= $uid ?>-password" class="form-label"><?= e(t('credentials.password')) ?></label>
        <input type="password" class="form-control" id="<?= $uid ?>-password" name="password"
               required autocomplete="new-password">
    </div>

    <?php if ($host === null): ?>
        <p class="col-12 small text-warning-emphasis mb-0"><?= e(t('credentials.host_unavailable')) ?></p>
    <?php endif; ?>

    <div class="col-12 d-flex align-items-center gap-3">
        <button type="submit" class="btn btn-primary" <?= $host === null ? 'disabled' : '' ?>><?= e(t('credentials.save')) ?></button>
        <span class="small text-secondary d-inline-flex align-items-center gap-1">
            <?= icon('shield') ?><?= e(t('credentials.encryption_note')) ?>
        </span>
    </div>
    <div class="col-12 small text-body-secondary"><?= e(t('credentials.server_permissions')) ?></div>
</form>
