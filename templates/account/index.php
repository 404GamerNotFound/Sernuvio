<?php
/**
 * Das eigene Konto.
 *
 * @var array<string, mixed> $user
 * @var int $minLength
 */
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('account.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('account.subtitle')) ?></p>
</div>

<?php if (!isset($user['id'])): ?>
    <div class="card">
        <div class="card-body">
            <div class="fw-semibold"><?= e($user['name']) ?></div>
            <div class="text-body-secondary mb-2"><?= e($user['email']) ?></div>
            <p class="mb-0"><?= e(t('cluster_login.account_managed')) ?></p>
        </div>
    </div>
    <?php return; ?>
<?php endif; ?>

<div class="row g-4">
    <div class="col-12 col-xl-6">
        <div class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('user', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('account.profile')) ?></span>
            </div>
            <div class="card-body">
                <form method="post" action="/account/profile" class="row g-3">
                    <?= csrf_field() ?>

                    <div class="col-12">
                        <label class="form-label" for="sv-account-email"><?= e(t('users.email')) ?></label>
                        <input type="email" class="form-control sv-mono" id="sv-account-email"
                               value="<?= e((string) $user['email']) ?>" disabled>
                        <div class="form-text"><?= e(t('account.email_fixed')) ?></div>
                    </div>

                    <div class="col-12">
                        <label class="form-label" for="sv-account-name"><?= e(t('users.name')) ?></label>
                        <input type="text" class="form-control" id="sv-account-name" name="name"
                               required maxlength="80" value="<?= e((string) $user['name']) ?>">
                    </div>

                    <div class="col-12">
                        <span class="badge text-bg-light border">
                            <?= e(t('role.' . (string) $user['role'])) ?>
                        </span>
                    </div>

                    <div class="col-12">
                        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                            <?= icon('check') ?><span><?= e(t('common.save')) ?></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-12 col-xl-6">
        <div class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('key', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('account.password')) ?></span>
            </div>
            <div class="card-body">
                <form method="post" action="/account/password" class="row g-3">
                    <?= csrf_field() ?>

                    <div class="col-12">
                        <label class="form-label" for="sv-account-current"><?= e(t('account.current_password')) ?></label>
                        <input type="password" class="form-control" id="sv-account-current"
                               name="current_password" required autocomplete="current-password">
                    </div>

                    <div class="col-12">
                        <label class="form-label" for="sv-account-new"><?= e(t('account.new_password')) ?></label>
                        <input type="password" class="form-control" id="sv-account-new"
                               name="new_password" required autocomplete="new-password"
                               minlength="<?= (int) $minLength ?>">
                        <div class="form-text"><?= e(t('account.password_hint', ['count' => $minLength])) ?></div>
                    </div>

                    <div class="col-12">
                        <label class="form-label" for="sv-account-repeat"><?= e(t('account.repeat_password')) ?></label>
                        <input type="password" class="form-control" id="sv-account-repeat"
                               name="new_password_confirm" required autocomplete="new-password"
                               minlength="<?= (int) $minLength ?>">
                    </div>

                    <div class="col-12">
                        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                            <?= icon('key') ?><span><?= e(t('account.change_password')) ?></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mt-1">
    <div class="col-12 col-xl-6">
        <div class="card h-100" id="sv-2fa">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('shield', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('account.twofa_card')) ?></span>
            </div>
            <div class="card-body">
                <?php if ($twoFactorEnabled): ?>
                    <p><span class="badge text-bg-success"><?= e(t('account.twofa_active')) ?></span></p>
                    <?php if ($recoveryCodes !== []): ?>
                        <div class="alert alert-warning">
                            <div class="fw-semibold mb-1"><?= e(t('account.twofa_codes_title')) ?></div>
                            <p class="small mb-2"><?= e(t('account.twofa_codes_hint')) ?></p>
                            <div class="sv-mono small row row-cols-2 g-1">
                                <?php foreach ($recoveryCodes as $code): ?>
                                    <div class="col"><?= e($code) ?></div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <form method="post" action="/account/2fa/disable" class="row g-3">
                        <?= csrf_field() ?>
                        <div class="col-12">
                            <label class="form-label" for="sv-2fa-password"><?= e(t('account.current_password')) ?></label>
                            <input type="password" class="form-control" id="sv-2fa-password" name="current_password"
                                   required autocomplete="current-password">
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-outline-danger"><?= e(t('account.twofa_disable_button')) ?></button>
                        </div>
                    </form>
                <?php elseif ($totpSetup !== null): ?>
                    <p class="small text-secondary mb-2"><?= e(t('account.twofa_secret_hint')) ?></p>
                    <p class="sv-mono fw-semibold mb-3"><?= e($totpSetup) ?></p>
                    <form method="post" action="/account/2fa/enable" class="row g-3">
                        <?= csrf_field() ?>
                        <div class="col-12">
                            <label class="form-label" for="sv-2fa-code"><?= e(t('account.twofa_code')) ?></label>
                            <input type="text" class="form-control sv-mono" id="sv-2fa-code" name="code"
                                   inputmode="numeric" pattern="[0-9 ]{6,8}" autocomplete="one-time-code" required>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary"><?= e(t('account.twofa_enable_button')) ?></button>
                        </div>
                    </form>
                <?php else: ?>
                    <p class="small text-secondary mb-3"><?= e(t('account.twofa_hint')) ?></p>
                    <form method="post" action="/account/2fa/start">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-primary"><?= e(t('account.twofa_setup_button')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mt-1">
    <div class="col-12 col-xl-6">
        <div class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('edit', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('account.email_card')) ?></span>
            </div>
            <div class="card-body">
                <form method="post" action="/account/email" class="row g-3">
                    <?= csrf_field() ?>
                    <div class="col-12">
                        <label class="form-label" for="sv-email-current"><?= e(t('account.email_current')) ?></label>
                        <input type="email" class="form-control sv-mono" id="sv-email-current" value="<?= e((string) $user['email']) ?>" disabled>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="sv-email-new"><?= e(t('account.email_new')) ?></label>
                        <input type="email" class="form-control sv-mono" id="sv-email-new" name="email"
                               required maxlength="190" autocomplete="email">
                        <div class="form-text"><?= e(t('account.email_hint')) ?></div>
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="sv-email-password"><?= e(t('account.current_password')) ?></label>
                        <input type="password" class="form-control" id="sv-email-password" name="current_password"
                               required autocomplete="current-password">
                    </div>
                    <div class="col-12">
                        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                            <?= icon('check') ?><span><?= e(t('account.email_save')) ?></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row g-4 mt-1">
    <div class="col-12">
        <div class="card">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('security', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('account.sessions')) ?></span>
            </div>
            <div class="card-body">
                <p class="text-secondary small"><?= e(t('account.sessions_hint')) ?></p>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-3">
                        <thead>
                            <tr>
                                <th><?= e(t('account.session_device')) ?></th>
                                <th><?= e(t('account.session_ip')) ?></th>
                                <th><?= e(t('account.session_started')) ?></th>
                                <th><?= e(t('account.session_last_seen')) ?></th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sessions as $session): ?>
                                <?php $isCurrent = $currentHash !== null && hash_equals($currentHash, (string) $session['id']); ?>
                                <tr>
                                    <td class="small text-break"><?= e(mb_strimwidth((string) $session['user_agent'], 0, 120, '…')) ?></td>
                                    <td class="sv-mono small"><?= e((string) $session['ip']) ?></td>
                                    <td class="small"><?= e((string) $session['created_at']) ?></td>
                                    <td class="small"><?= e((string) $session['last_seen_at']) ?></td>
                                    <td class="text-end">
                                        <?php if ($isCurrent): ?>
                                            <span class="badge text-bg-success"><?= e(t('account.session_current')) ?></span>
                                        <?php else: ?>
                                            <form method="post" action="/account/sessions/<?= e((string) $session['id']) ?>/revoke" class="d-inline">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('account.session_end')) ?></button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if (count($sessions) > 1): ?>
                    <form method="post" action="/account/sessions/revoke-others">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-outline-danger btn-sm d-inline-flex align-items-center gap-2">
                            <?= icon('logout') ?><span><?= e(t('account.sessions_revoke_others')) ?></span>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
