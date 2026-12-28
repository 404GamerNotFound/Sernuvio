<?php
/** @var list<array<string, mixed>> $customers @var list<array<string, mixed>> $plans @var array<string, array<string, mixed>> $state @var int $minLength */
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('customers.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('customers.intro')) ?></p>
</div>
<section class="card card-body mb-4">
    <h2 class="h6 mb-3"><?= e(t('customers.usage')) ?></h2>
    <div class="row g-3">
        <?php foreach ($state as $was => $s): $inBytes = in_array($was, ['disk', 'traffic'], true); $zeigen = static fn (int $n): string => $inBytes ? bytes_text($n) : (string) $n; ?>
            <div class="col-6 col-md-4 col-xl-2">
                <div class="small text-secondary"><?= e(t('plan.' . $was)) ?></div>
                <div class="<?= $s['over'] ? 'text-danger' : '' ?>"><?= e($zeigen($s['used'])) ?><?php if ($s['limit'] > 0): ?> / <?= e($zeigen($s['limit'])) ?><?php endif; ?></div>
            </div>
        <?php endforeach; ?>
    </div>
</section>
<?php foreach ($customers as $k): $id = (int) $k['id']; ?>
    <section class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-2">
            <div class="min-w-0">
                <div class="fw-medium text-break"><?= e($k['name']) ?></div>
                <div class="small text-secondary text-break"><?= e($k['email']) ?> · <?= e(t('plans.site_count', ['count' => (int) $k['website_count']])) ?></div>
            </div>
            <?php if ($k['suspended_at'] !== null): ?><span class="badge text-bg-warning ms-auto"><?= e(t('customers.badge_suspended')) ?></span><?php endif; ?>
            <form method="post" action="/acting/<?= $id ?>/start"><?= csrf_field() ?><button type="submit" class="btn btn-sm btn-primary"><?= e(t('acting.start')) ?></button></form>
        </div>
        <details class="border-top">
            <summary class="px-3 py-2 small"><?= e(t('customers.manage')) ?></summary>
            <div class="px-3 pb-3 d-grid gap-3" style="max-width: 32rem">
                <form method="post" action="/customers/<?= $id ?>/plan" class="input-group">
                    <?= csrf_field() ?>
                    <select name="plan_id" class="form-select" aria-label="<?= e(t('plans.single')) ?>">
                        <?php foreach ($plans as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (int) $p['id'] === (int) $k['plan_id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn sv-chip"><?= e(t('common.save')) ?></button>
                </form>
                <form method="post" action="/customers/<?= $id ?>/password" class="input-group">
                    <?= csrf_field() ?>
                    <input type="password" name="new_password" class="form-control" required minlength="<?= $minLength ?>" autocomplete="new-password" placeholder="<?= e(t('customers.new_password')) ?>" aria-label="<?= e(t('customers.new_password')) ?>">
                    <button type="submit" class="btn sv-chip"><?= e(t('common.save')) ?></button>
                </form>
                <?= \Sernuvio\Core\View::partial('users/suspend', ['user' => $k]) ?>
                <form method="post" action="/customers/<?= $id ?>/delete" data-sv-confirm="<?= e(t('users.delete_confirm')) ?>">
                    <?= csrf_field() ?><button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('common.delete')) ?></button>
                </form>
            </div>
        </details>
    </section>
<?php endforeach; ?>
<form method="post" action="/customers" class="card card-body mt-4" style="max-width: 40rem">
    <?= csrf_field() ?>
    <h2 class="h5 mb-3"><?= e(t('customers.add')) ?></h2>
    <label class="form-label" for="c-name"><?= e(t('users.name')) ?></label>
    <input class="form-control mb-3" id="c-name" name="name" required maxlength="100">
    <label class="form-label" for="c-email"><?= e(t('users.email')) ?></label>
    <input class="form-control mb-3" type="email" id="c-email" name="email" required maxlength="190" autocomplete="off">
    <label class="form-label" for="c-password"><?= e(t('users.password')) ?></label>
    <input class="form-control mb-3" type="password" id="c-password" name="password" required minlength="<?= $minLength ?>" autocomplete="new-password">
    <label class="form-label" for="c-plan"><?= e(t('plans.single')) ?></label>
    <select class="form-select" id="c-plan" name="plan_id"><?php foreach ($plans as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
    <div class="form-text mb-3"><?= e(t('customers.plan_hint')) ?></div>
    <div><button type="submit" class="btn btn-primary"><?= e(t('customers.add')) ?></button></div>
</form>
