<?php
/**
 * Der Anmeldedienst einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var array<string, mixed>|null $client
 * @var list<int> $members
 * @var list<array{id: int, name: string, email: string, is_admin: bool}> $users
 * @var int $sessions
 * @var string $secret    nur direkt nach dem Ausstellen gefüllt
 * @var string $issuer
 * @var string $discovery
 * @var bool $can_issue
 * @var bool $ownOnly    true beim Kunden: nur sein eigenes Konto darf sich anmelden
 */
$id = (int) $website['id'];
$base = '/websites/' . $id . '/login-server';
$access = $client === null ? 'admins' : (string) $client['access'];
$enabled = $client !== null && (int) $client['enabled'] === 1;
$adressen = $client === null ? '' : (string) $client['redirect_uris'];
$auswahl = ['admins' => 'login_server.access_admins', 'all' => 'login_server.access_all', 'list' => 'login_server.access_list'];
$ownOnly = $ownOnly ?? false;
?>
<div class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('key', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('login_server.title')) ?></span>
            <?php if ($client !== null): ?>
                <span class="badge text-bg-<?= $enabled ? 'success' : 'secondary' ?>">
                    <?= e(t($enabled ? 'login_server.on' : 'login_server.off')) ?>
                </span>
            <?php endif; ?>
        </span>
        <span class="small text-secondary"><?= e(t('login_server.hint')) ?></span>
    </div>

    <div class="card-body">
        <?php if (!$can_issue): ?>
            <div class="alert alert-warning d-flex align-items-start gap-2">
                <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                <div><?= e(t('login_server.needs_tls')) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($client === null): ?>
            <p class="text-secondary"><?= e(t('login_server.empty')) ?></p>
        <?php else: ?>
            <?php if ($secret !== ''): ?>
                <div class="alert alert-success">
                    <div class="d-flex align-items-start gap-2 mb-2">
                        <?= icon('key', 'mt-1 flex-shrink-0') ?>
                        <div><?= e(t('login_server.secret_once')) ?></div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <code class="sv-mono user-select-all"><?= e($secret) ?></code>
                        <button type="button" class="btn btn-sm sv-chip"
                                data-sv-copy="<?= e($secret) ?>"
                                data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                    </div>
                </div>
            <?php endif; ?>

            <?php
            $zeilen = [
                'login_server.discovery' => $discovery,
                'login_server.client_id' => (string) $client['client_id'],
                'login_server.issuer' => $issuer,
                'login_server.authorize_url' => $issuer . '/oauth/authorize',
                'login_server.token_url' => $issuer . '/oauth/token',
                'login_server.userinfo_url' => $issuer . '/oauth/userinfo',
            ];
            ?>
            <div class="mb-3">
                <?php foreach ($zeilen as $schluessel => $wert): ?>
                    <div class="row align-items-center g-2 py-2 border-bottom">
                        <div class="col-12 col-sm-3 text-secondary small"><?= e(t($schluessel)) ?></div>
                        <div class="col-12 col-sm-7"><code class="sv-mono user-select-all"><?= e($wert) ?></code></div>
                        <div class="col-12 col-sm-2 text-sm-end">
                            <button type="button" class="btn btn-sm sv-chip"
                                    data-sv-copy="<?= e($wert) ?>"
                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                <span class="badge text-bg-light border">
                    <?= e(t('login_server.sessions', ['count' => $sessions])) ?>
                </span>
                <form method="post" action="<?= e($base . '/revoke') ?>"
                      data-sv-confirm="<?= e(t('login_server.revoke_confirm')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                        <?= icon('refresh') ?><?= e(t('login_server.revoke')) ?>
                    </button>
                </form>
                <form method="post" action="<?= e($base . '/secret') ?>"
                      data-sv-confirm="<?= e(t('login_server.secret_confirm')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                        <?= icon('key') ?><?= e(t('login_server.new_secret')) ?>
                    </button>
                </form>
                <form method="post" action="<?= e($base . '/delete') ?>" class="ms-auto"
                      data-sv-confirm="<?= e(t('login_server.delete_confirm')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-2">
                        <?= icon('delete') ?><?= e(t('login_server.delete')) ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e($client === null ? $base : $base . '/update') ?>">
            <?= csrf_field() ?>

            <div class="mb-3">
                <label class="form-label" for="sv-login-redirects"><?= e(t('login_server.redirect_uris')) ?></label>
                <textarea class="form-control sv-mono" id="sv-login-redirects" name="redirect_uris"
                          rows="3" spellcheck="false"><?= e($adressen) ?></textarea>
                <div class="form-text"><?= e(t('login_server.redirect_hint')) ?></div>
            </div>

            <?php if ($ownOnly): ?>
                <?php // Der Kunde richtet den Dienst für sein eigenes Konto
                      // ein. Wer sich sonst noch anmelden dürfte, wäre eine
                      // Entscheidung über fremde Leute; der Controller setzt
                      // sie darum fest, und hier steht, woran man ist. ?>
                <div class="mb-3">
                    <label class="form-label"><?= e(t('login_server.access')) ?></label>
                    <div class="form-control-plaintext"><?= e(t('login_server.access_own')) ?></div>
                    <div class="form-text"><?= e(t('login_server.access_own_hint')) ?></div>
                </div>
            <?php else: ?>
            <div class="mb-3">
                <label class="form-label" for="sv-login-access"><?= e(t('login_server.access')) ?></label>
                <select class="form-select" id="sv-login-access" name="access">
                    <?php foreach ($auswahl as $wert => $schluessel): ?>
                        <option value="<?= e($wert) ?>"<?= $access === $wert ? ' selected' : '' ?>>
                            <?= e(t($schluessel)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text"><?= e(t('login_server.access_hint')) ?></div>
            </div>
            <?php endif; ?>

            <?php // Wer die Webseite nur ansehen darf, bekommt die Kontenliste
                  // des Panels nicht zu sehen: das sind fremde Konten, und sie
                  // gehen den Besitzer der Webseite nichts an. Der Controller
                  // liefert ihm darum eine leere Liste. ?>
            <?php if ($users !== []): ?>
            <fieldset class="mb-3">
                <legend class="form-label"><?= e(t('login_server.members')) ?></legend>
                <div class="border rounded p-3 bg-body-tertiary">
                    <?php foreach ($users as $konto): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="members[]"
                                   value="<?= $konto['id'] ?>" id="sv-login-user-<?= $konto['id'] ?>"
                                   <?= in_array($konto['id'], $members, true) ? ' checked' : '' ?>>
                            <label class="form-check-label" for="sv-login-user-<?= $konto['id'] ?>">
                                <?= e($konto['name']) ?>
                                <span class="text-secondary small"><?= e($konto['email']) ?></span>
                                <?php if ($konto['is_admin']): ?>
                                    <span class="badge text-bg-light border"><?= e(t('login_server.is_admin')) ?></span>
                                <?php endif; ?>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-text"><?= e(t('login_server.members_hint')) ?></div>
            </fieldset>
            <?php endif; ?>

            <?php if ($client !== null): ?>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="sv-login-enabled" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
                    <label class="form-check-label" for="sv-login-enabled"><?= e(t('login_server.enabled')) ?></label>
                </div>
            <?php endif; ?>

            <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                <?= icon($client === null ? 'add' : 'check') ?>
                <?= e(t($client === null ? 'login_server.create' : 'common.save')) ?>
            </button>
        </form>
    </div>
</div>
