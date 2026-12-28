<?php
$userId = (int) $user['id'];
$isAdminUser = \Sernuvio\Core\Role::isAdmin((string) $user['role']);
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="d-flex align-items-start gap-3 min-w-0">
        <span class="sv-icon-box bg-info-subtle text-info"><?= icon('user') ?></span>
        <div class="min-w-0">
            <h1 class="h3 mb-1 text-break"><?= e($user['name']) ?></h1>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <span class="small text-secondary"><?= e($user['email']) ?></span>
                <span class="badge <?= $isAdminUser ? 'text-bg-primary' : 'text-bg-light border' ?>">
                    <?= e(t('role.' . $user['role'])) ?>
                </span>
            </div>
        </div>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if (!$isAdminUser): ?>
            <form method="post" action="/acting/<?= $userId ?>/start"><?= csrf_field() ?>
                <button type="submit" class="btn btn-primary"><?= e(t('acting.start')) ?></button>
            </form>
        <?php endif; ?>
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/users">
            <?= icon('back') ?><span><?= e(t('users.title')) ?></span>
        </a>
    </div>
</div>

<?php if ($isAdminUser): ?>
    <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
        <?= icon('info', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('users.admin_notice')) ?></div>
    </div>
<?php endif; ?>

<?php if (!$isAdminUser): ?>
    <section class="card mb-3">
        <div class="card-body">
            <form method="post" action="/users/<?= $userId ?>/hosting-server">
                <?= csrf_field() ?>
                <label for="account-hosting-server" class="form-label fw-medium"><?= e(t('hosting.placement')) ?></label>
                <div class="input-group">
                    <select class="form-select" id="account-hosting-server" name="hosting_server_id">
                        <option value="0"><?= e(t('hosting.primary')) ?></option>
                        <?php if ($user['hosting_server_id'] !== null && !isset($hostingNodes[$user['hosting_server_id']])): ?>
                            <option value="<?= (int) $user['hosting_server_id'] ?>" selected><?= e(t('hosting.unavailable')) ?></option>
                        <?php endif; ?>
                        <?php foreach ($hostingNodes as $serverId => $hostingNode): ?>
                            <option value="<?= $serverId ?>" <?= (int) $user['hosting_server_id'] === $serverId ? 'selected' : '' ?>>
                                <?= e($hostingNode['name'] . ' · ' . $hostingNode['public_ip']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-primary"><?= e(t('common.save')) ?></button>
                </div>
                <div class="form-text"><?= e(t('hosting.account_placement_hint')) ?></div>
            </form>
        </div>
    </section>
    <section class="card mb-3">
        <form method="post" action="/users/<?= $userId ?>/reseller" class="card-body">
            <?= csrf_field() ?>
            <label for="account-reseller" class="form-label fw-medium"><?= e(t('reseller.title')) ?></label>
            <div class="input-group">
                <select class="form-select" id="account-reseller" name="reseller">
                    <option value="0"><?= e(t('reseller.none')) ?></option>
                    <option value="self" <?= (int) $user['reseller'] === 1 ? 'selected' : '' ?>><?= e(t('reseller.self')) ?></option>
                    <?php foreach ($resellers as $r): if ((int) $r['id'] === $userId) { continue; } ?>
                        <option value="<?= (int) $r['id'] ?>" <?= (int) $user['reseller_id'] === (int) $r['id'] ? 'selected' : '' ?>><?= e(t('reseller.belongs', ['name' => (string) $r['name']])) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
            </div>
            <div class="form-text"><?= e(t('reseller.hint')) ?></div>
            <?php foreach (['reseller.customers' => $resellerCustomers, 'team.title' => $members] as $text => $liste): if ($liste === []) { continue; } ?>
                <div class="small mt-2"><?= e(t($text)) ?>:
                    <?php foreach ($liste as $i => $k): ?><?= $i > 0 ? ', ' : '' ?><a href="/users/<?= (int) $k['id'] ?>"><?= e($k['email']) ?></a><?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </form>
    </section>
    <?= \Sernuvio\Core\View::partial('plans/account', [
        'user' => $user,
        'plan' => $plan,
        'plans' => $plans,
        'state' => $planState,
        'ownedSites' => $ownedSites,
    ]) ?>

    <?= \Sernuvio\Core\View::partial('plans/features', [
        'user' => $user,
        'overrides' => $featureOverrides,
        'planFeatures' => $planFeatures,
        'effective' => $features,
    ]) ?>
    <?= \Sernuvio\Core\View::partial('games/quota-fields', ['user' => $user, 'plan' => $plan, 'state' => $gameState]) ?>
    <?= \Sernuvio\Core\View::partial('games/quota-fields', ['user' => $user, 'plan' => $plan, 'state' => $vmState, 'class' => \Sernuvio\Core\VmQuota::class, 'text' => 'vms', 'kind' => 'vm']) ?>
    <?= \Sernuvio\Core\View::partial('mail/quota-fields', ['user' => $user, 'plan' => $plan, 'state' => $mailState]) ?>

    <?php if ($billingEnabled): ?>
        <?= \Sernuvio\Core\View::partial('billing/account', [
            'user' => $user,
            'subscription' => $subscription,
            'plans' => $purchasablePlans,
            'invoices' => $invoices,
        ]) ?>
    <?php endif; ?>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between">
        <span class="fw-medium"><?= e(t('users.assigned_access')) ?></span>
        <span class="badge text-bg-light border"><?= count($assigned) ?></span>
    </div>
    <?php if ($assigned === []): ?>
        <div class="sv-empty">
            <?= icon('unassign', 'mb-2') ?>
            <p class="mb-0"><?= e(t('users.no_access')) ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('credentials.type')) ?></th>
                        <th scope="col"><?= e(t('credentials.website')) ?></th>
                        <th scope="col"><?= e(t('credentials.host')) ?></th>
                        <th scope="col"><?= e(t('credentials.username')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($assigned as $row): ?>
                    <?php $isSsh = (string) $row['type'] === 'ssh'; ?>
                    <tr>
                        <td>
                            <span class="badge d-inline-flex align-items-center gap-1 <?= $isSsh ? 'text-bg-dark' : 'text-bg-secondary' ?>">
                                <?= icon($isSsh ? 'ssh' : 'ftp') ?><?= e(strtoupper((string) $row['type'])) ?>
                            </span>
                        </td>
                        <td>
                            <a class="text-decoration-none" href="/websites/<?= (int) $row['website_id'] ?>">
                                <?= e($row['website_name']) ?>
                            </a>
                            <div class="small text-secondary"><?= e($row['website_domain']) ?></div>
                        </td>
                        <td class="sv-mono"><?= e($row['host']) ?>:<?= (int) $row['port'] ?></td>
                        <td class="sv-mono"><?= e($row['username']) ?></td>
                        <td class="text-end">
                            <form method="post" action="/users/<?= $userId ?>/access/<?= (int) $row['id'] ?>/revoke">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-danger d-inline-flex align-items-center gap-1">
                                    <?= icon('unassign') ?>
                                    <span class="d-none d-xl-inline"><?= e(t('users.revoke')) ?></span>
                                </button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header bg-transparent fw-medium"><?= e(t('users.reset_password')) ?></div>
    <div class="card-body">
        <form method="post" action="/users/<?= $userId ?>/password" class="row g-3 align-items-end">
            <?= csrf_field() ?>
            <div class="col-12 col-md-4">
                <label for="sv-user-pw" class="form-label"><?= e(t('account.new_password')) ?></label>
                <input type="password" class="form-control" id="sv-user-pw" name="new_password"
                       required autocomplete="new-password" minlength="<?= (int) $minLength ?>">
            </div>
            <div class="col-12 col-md-4">
                <label for="sv-user-pw2" class="form-label"><?= e(t('account.repeat_password')) ?></label>
                <input type="password" class="form-control" id="sv-user-pw2" name="new_password_confirm"
                       required autocomplete="new-password" minlength="<?= (int) $minLength ?>">
            </div>
            <div class="col-12 col-md-4">
                <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2 w-100 justify-content-center">
                    <?= icon('key') ?><span><?= e(t('users.reset_password')) ?></span>
                </button>
            </div>
            <div class="col-12">
                <div class="form-text"><?= e(t('users.reset_password_hint', ['count' => $minLength])) ?></div>
            </div>
        </form>
    </div>
</div>

<?php if (!$isAdminUser): ?>
    <div class="card mt-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('customers.suspend')) ?></div>
        <div class="card-body"><?= \Sernuvio\Core\View::partial('users/suspend', ['user' => $user]) ?></div>
    </div>
<?php endif; ?>

<div class="card mt-4">
    <div class="card-header bg-transparent fw-medium"><?= e(t('users.grant_access')) ?></div>
    <div class="card-body">
        <?php if ($available === []): ?>
            <p class="text-secondary mb-0"><?= e(t('users.nothing_to_grant')) ?></p>
        <?php else: ?>
            <form method="post" action="/users/<?= $userId ?>/access" class="row g-3 align-items-end">
                <?= csrf_field() ?>
                <div class="col-12 col-md-8">
                    <label for="credential_id" class="form-label"><?= e(t('users.select_access')) ?></label>
                    <select class="form-select" id="credential_id" name="credential_id" required>
                        <?php foreach ($available as $option): ?>
                            <option value="<?= (int) $option['id'] ?>">
                                <?= e($option['website_name']) ?> — <?= e(strtoupper((string) $option['type'])) ?>
                                — <?= e($option['username']) ?>@<?= e($option['host']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-4">
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                        <?= icon('assign') ?><span><?= e(t('users.grant')) ?></span>
                    </button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>
<?= \Sernuvio\Core\Plugins::slot('user', $user) ?>
