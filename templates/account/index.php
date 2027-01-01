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
                        <label class="form-label" for="sv-account-username"><?= e(t('account.username')) ?></label>
                        <input type="text" class="form-control" id="sv-account-username" name="username" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9._\-]{2,31}"
                               autocapitalize="none" spellcheck="false" autocomplete="username" value="<?= e((string) ($user['username'] ?? '')) ?>">
                        <div class="form-text"><?= e(t('account.username_hint')) ?></div>
                    </div>

                    <?php if (!\Sernuvio\Core\Role::isAdmin((string) $user['role'])): ?>
                        <div class="col-12">
                            <input type="hidden" name="notices_form" value="1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" id="sv-account-notices" name="notices" value="1"<?= (int) ($user['notices'] ?? 1) === 1 ? ' checked' : '' ?>>
                                <label class="form-check-label" for="sv-account-notices"><?= e(t('notices.account')) ?></label>
                            </div>
                            <div class="form-text"><?= e(t('notices.account_hint')) ?></div>
                        </div>
                    <?php endif; ?>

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
        <div class="card h-100" id="sv-password">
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
                    <p class="mb-2"><?= e(t('account.twofa_scan')) ?></p>
                    <div class="mb-3" style="width: 200px; max-width: 100%"><?= \Sernuvio\Core\QrCode::svg($totpUri, t('account.twofa_qr')) ?></div>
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
        <div class="card" id="sv-sessions">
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

<?php
/**
 * API-Schlüssel. Sie handeln als dieses Konto; ein neuer Schlüssel steht genau
 * einmal da ($apiTokenNew), danach nur noch Name, Kennung und Nutzung.
 *
 * @var list<array<string, mixed>> $apiTokens
 * @var ?array{name: string, token: string} $apiTokenNew
 * @var string $apiBase
 */
$apiTokens ??= [];
$apiTokenNew ??= null;
$apiBase ??= '';
?>
<div class="row g-4 mt-1">
    <div class="col-12">
        <div class="card" id="sv-api">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('key', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('api.title')) ?></span>
            </div>
            <div class="card-body">
                <p class="text-secondary small mb-2"><?= e(t('api.hint')) ?></p>
                <p class="small mb-3"><?= e(t('api.base')) ?> <code class="sv-mono"><?= e($apiBase) ?></code></p>

                <?php if ($apiTokenNew !== null): ?>
                    <div class="alert alert-success" role="alert">
                        <div class="fw-medium mb-1"><?= e(t('api.token_created', ['name' => $apiTokenNew['name']])) ?></div>
                        <div class="d-flex align-items-start gap-2">
                            <pre class="sv-output flex-grow-1 mb-0 text-break"><?= e($apiTokenNew['token']) ?></pre>
                            <button type="button" class="btn btn-sm sv-chip flex-shrink-0"
                                    data-sv-copy="<?= e($apiTokenNew['token']) ?>"
                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                        </div>
                        <div class="small mt-2"><?= e(t('api.token_once')) ?></div>
                    </div>
                <?php endif; ?>

                <?php if ($apiTokens !== []): ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-3">
                            <thead>
                                <tr>
                                    <th><?= e(t('api.token_name')) ?></th>
                                    <th><?= e(t('api.token_id')) ?></th>
                                    <th><?= e(t('api.token_scope')) ?></th>
                                    <th><?= e(t('api.token_expires')) ?></th>
                                    <th><?= e(t('api.token_last_used')) ?></th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($apiTokens as $token): ?>
                                    <tr>
                                        <td class="text-break"><?= e((string) $token['name']) ?><?php if (($token['kind'] ?? 'manual') === 'app'): ?> <span class="badge text-bg-primary"><?= e(t('api.kind_app')) ?></span><?php endif; ?></td>
                                        <td class="sv-mono small">svt_<?= e((string) $token['lookup']) ?>_…</td>
                                        <td><span class="badge <?= $token['scope'] === 'write' ? 'text-bg-warning' : 'text-bg-light border' ?>"><?= e(t('api.scope_' . (string) $token['scope'])) ?></span></td>
                                        <td class="small"><?= e($token['expires_at'] === null ? t('api.never') : (string) $token['expires_at']) ?></td>
                                        <td class="small"><?= e($token['last_used_at'] === null ? t('api.unused')
                                            : (string) $token['last_used_at'] . ' · ' . (string) $token['last_used_ip']) ?></td>
                                        <td class="text-end">
                                            <?php if (($token['kind'] ?? '') === 'app' && $token['scope'] === 'write'): ?>
                                                <?php $frei = (int) ($token['terminal'] ?? 0) === 1; ?>
                                                <details class="d-inline-block text-start me-1">
                                                    <summary class="btn btn-sm sv-chip"><?= e(t('api.terminal')) ?>:
                                                        <?= e(t($frei ? 'api.terminal_state_on' : 'api.terminal_state_off')) ?></summary>
                                                    <form method="post" action="/account/api-tokens/<?= (int) $token['id'] ?>/terminal" class="mt-2">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="allow" value="<?= $frei ? '0' : '1' ?>">
                                                        <?php if (!$frei): ?>
                                                            <p class="small text-secondary mb-2"><?= e(t('api.terminal_hint')) ?></p>
                                                            <input type="password" class="form-control form-control-sm mb-2" name="current_password" required
                                                                   autocomplete="current-password" aria-label="<?= e(t('api.terminal_password')) ?>"
                                                                   placeholder="<?= e(t('api.terminal_password')) ?>">
                                                        <?php endif; ?>
                                                        <button type="submit" class="btn btn-sm <?= $frei ? 'btn-outline-danger' : 'btn-primary' ?>"><?= e(t($frei ? 'api.terminal_deny' : 'api.terminal_allow')) ?></button>
                                                    </form>
                                                </details>
                                            <?php endif; ?>
                                            <form method="post" action="/account/api-tokens/<?= (int) $token['id'] ?>/delete" class="d-inline"
                                                  data-sv-confirm="<?= e(t('api.token_delete_confirm')) ?>">
                                                <?= csrf_field() ?>
                                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('common.delete')) ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <form method="post" action="/account/api-tokens" class="row g-2 align-items-end">
                    <?= csrf_field() ?>
                    <div class="col-md-4">
                        <label class="form-label" for="sv-api-name"><?= e(t('api.token_name')) ?></label>
                        <input type="text" class="form-control" id="sv-api-name" name="name" maxlength="80" required
                               placeholder="<?= e(t('api.token_name_placeholder')) ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="sv-api-scope"><?= e(t('api.token_scope')) ?></label>
                        <select class="form-select" id="sv-api-scope" name="scope">
                            <option value="read"><?= e(t('api.scope_read')) ?></option>
                            <option value="write"><?= e(t('api.scope_write')) ?></option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label" for="sv-api-days"><?= e(t('api.token_expires')) ?></label>
                        <select class="form-select" id="sv-api-days" name="days">
                            <option value="90"><?= e(t('api.days', ['days' => 90])) ?></option>
                            <option value="30"><?= e(t('api.days', ['days' => 30])) ?></option>
                            <option value="365"><?= e(t('api.days', ['days' => 365])) ?></option>
                            <option value="0"><?= e(t('api.never')) ?></option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary w-100"><?= e(t('api.token_create')) ?></button>
                    </div>
                </form>
                <p class="small text-secondary mt-3 mb-0"><?= e(t('api.mcp_hint')) ?></p>
                <p class="small text-secondary mt-2 mb-0"><?= e(t('api.app_hint')) ?></p>
            </div>
        </div>
    </div>
</div>
<?= \Sernuvio\Core\Plugins::slot('account') ?>
