<?php
/**
 * SSH-Zugang des Servers.
 *
 * @var ?array<string, mixed> $state siehe SshGuard::normalize()
 * @var string $error
 * @var ?array<string, mixed> $keyList siehe SshGuard::normalizeKeys()
 * @var list<string> $affected andere SSH-Konten aus dem Panel
 */
use Sernuvio\Core\SshGuard;

$laeuft = $state !== null && $state['probe'] !== '';
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('ssh.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('ssh.intro')) ?></p>
</div>

<?php if ($state === null): ?>
    <div class="alert alert-warning"><?= e($error) ?></div>
<?php else: ?>
    <?php if ($laeuft): ?>
        <section class="card border-warning mb-4" data-sv-poll="10">
            <div class="card-body">
                <h2 class="h5 d-flex align-items-center gap-2"><?= icon('clock', 'text-warning') ?><?= e(t('ssh.probe_title_' . $state['probe'])) ?></h2>
                <p class="mb-2"><?= e(t('ssh.probe_remaining', ['minutes' => (int) ceil($state['remaining'] / 60)])) ?></p>
                <ol class="mb-3">
                    <li><?= e(t('ssh.probe_step1_' . $state['probe'])) ?></li>
                    <li><?= e(t('ssh.probe_step2')) ?></li>
                    <li><?= e(t('ssh.probe_step3')) ?></li>
                </ol>
                <?php if ($state['logins'] === []): ?>
                    <p class="text-secondary"><?= e(t('ssh.probe_waiting')) ?></p>
                <?php else: ?>
                    <div class="alert alert-success">
                        <?= e(t('ssh.probe_found')) ?>
                        <?php foreach ($state['logins'] as $login): ?>
                            <div class="sv-mono"><?= e($login['user'] . ' · ' . $login['from']) ?></div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-2">
                    <form method="post" action="/settings/system/ssh">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="confirm">
                        <button type="submit" class="btn btn-primary" <?= $state['logins'] === [] ? 'disabled' : '' ?>><?= e(t('ssh.confirm')) ?></button>
                    </form>
                    <form method="post" action="/settings/system/ssh">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="undo">
                        <button type="submit" class="btn sv-chip"><?= e(t('ssh.undo')) ?></button>
                    </form>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <div class="row g-4">
        <?php foreach (['keys' => ['keys_only', 'keys-only', 'keys-off', 'key'], 'vpn' => ['closed', 'close', 'open', 'shield']] as $art => [$feld, $an, $aus, $symbol]): ?>
            <?php $aktiv = $state[$feld]; $hindernisse = SshGuard::obstacles($state, $art); ?>
            <div class="col-12 col-xl-6">
                <section class="card h-100">
                    <div class="card-header bg-transparent d-flex align-items-center gap-2">
                        <?= icon($symbol, 'text-secondary') ?>
                        <h2 class="h6 mb-0"><?= e(t('ssh.' . $art . '_title')) ?></h2>
                        <span class="badge ms-auto text-bg-<?= $aktiv ? 'success' : 'secondary' ?>"><?= e(t($aktiv ? 'ssh.on' : 'ssh.off')) ?></span>
                    </div>
                    <div class="card-body">
                        <p><?= e(t('ssh.' . $art . '_text')) ?></p>
                        <?php if ($art === 'vpn'): ?>
                            <p class="small text-secondary mb-2"><?= e(t('ssh.port')) ?> <span class="sv-mono"><?= e($state['ports']) ?></span></p>
                            <?php foreach ($state['vpn'] as $vpn): ?>
                                <p class="small text-secondary mb-2"><span class="sv-mono"><?= e($vpn['name']) ?></span>
                                    · <?= e(t($vpn['autostart'] ? 'ssh.vpn_autostart' : 'ssh.vpn_no_autostart')) ?></p>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if ($laeuft): ?>
                            <p class="small text-secondary mb-0"><?= e(t('ssh.probe_first')) ?></p>
                        <?php elseif ($aktiv && $art === 'keys' && !$state['keys_managed']): ?>
                            <p class="small text-secondary mb-0"><?= e(t('ssh.keys_external')) ?></p>
                        <?php elseif ($aktiv): ?>
                            <?php if ($art === 'vpn'): ?>
                                <?php if ($state['mode'] === 'sftp'): ?>
                                    <p class="small text-success"><?= e(t('ssh.sftp_open')) ?></p>
                                <?php elseif ($state['sftp']): ?>
                                    <form method="post" action="/settings/system/ssh" class="alert alert-warning small">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="allow-sftp">
                                        <p class="mb-2"><?= e(t('ssh.sftp_blocked')) ?></p>
                                        <button type="submit" class="btn btn-sm btn-primary"><?= e(t('ssh.sftp_allow')) ?></button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                            <form method="post" action="/settings/system/ssh" class="row g-2 align-items-end">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= e($aus) ?>">
                                <div class="col-sm-7">
                                    <label class="form-label" for="sv-ssh-pw-<?= e($art) ?>"><?= e(t('ssh.password')) ?></label>
                                    <input type="password" class="form-control" id="sv-ssh-pw-<?= e($art) ?>" name="current_password"
                                           autocomplete="current-password" required>
                                </div>
                                <div class="col-sm-5"><button type="submit" class="btn btn-outline-danger"><?= e(t('ssh.' . $art . '_disable')) ?></button></div>
                            </form>
                        <?php else: ?>
                            <?php foreach ($hindernisse as $code): ?>
                                <div class="alert alert-warning small mb-2"><?= e(t('ssh.error.' . $code)) ?></div>
                            <?php endforeach; ?>
                            <?php if ($affected !== []): ?>
                                <div class="alert alert-warning small mb-2">
                                    <?= e(t('ssh.affected_' . $art)) ?>
                                    <div class="sv-mono mt-1"><?= e(implode(', ', array_slice($affected, 0, 10)) . (count($affected) > 10 ? ' +' . (count($affected) - 10) : '')) ?></div>
                                </div>
                            <?php endif; ?>
                            <form method="post" action="/settings/system/ssh">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="<?= e($an) ?>">
                                <?php if ($art === 'vpn' && $state['sftp']): ?>
                                    <p class="small text-success mb-2"><?= e(t('ssh.sftp_stays')) ?></p>
                                    <div class="form-check mb-3">
                                        <input class="form-check-input" type="checkbox" id="sv-ssh-sftp" name="include_sftp" value="1">
                                        <label class="form-check-label" for="sv-ssh-sftp"><?= e(t('ssh.sftp_close_too')) ?></label>
                                    </div>
                                <?php endif; ?>
                                <button type="submit" class="btn btn-primary" <?= $hindernisse === [] ? '' : 'disabled' ?>><?= e(t('ssh.' . $art . '_enable')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </section>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($keyList !== null): ?>
        <form method="post" action="/settings/system/ssh/keys" class="card mt-4" data-sv-confirm="<?= e(t('ssh.key_confirm')) ?>">
            <?= csrf_field() ?>
            <div class="card-header bg-transparent"><h2 class="h6 mb-0"><?= e(t('ssh.keylist_title')) ?></h2></div>
            <div class="card-body">
                <p class="mb-2"><?= e(t('ssh.keylist_intro')) ?></p>
                <p class="small text-secondary mb-0"><?= e(t('ssh.accounts')) ?>
                    <?php foreach ($keyList['accounts'] as $i => $konto): ?><?= $i > 0 ? ', ' : '' ?><span class="sv-mono"><?= e($konto['name']) ?></span><?php
                        $merkmale = array_filter([$konto['admin'] ? t('ssh.account_admin') : '', $konto['password'] ? t('ssh.account_password') : '']);
                        ?><?= $merkmale !== [] ? e(' (' . implode(', ', $merkmale) . ')') : '' ?><?php endforeach; ?></p>
            </div>
            <?php if ($keyList['keys'] === []): ?>
                <div class="sv-empty"><p class="mb-0"><?= e(t('ssh.keylist_empty')) ?></p></div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($keyList['keys'] as $i => $k): ?>
                        <li class="list-group-item d-flex gap-3">
                            <input class="form-check-input flex-shrink-0 mt-1" type="radio" name="key" required id="sv-ssh-key-<?= $i ?>"
                                   value="<?= e($k['user'] . ':' . $k['id']) ?>" <?= $k['removable'] ? '' : 'disabled' ?>>
                            <label class="flex-grow-1" for="sv-ssh-key-<?= $i ?>" style="min-width: 0">
                                <span class="d-block fw-medium text-break"><?= e($k['comment'] !== '' ? $k['comment'] : t('ssh.key_unnamed')) ?></span>
                                <span class="d-block small sv-mono text-secondary text-break"><?= e($k['user'] . ' · ' . $k['fingerprint']) ?></span>
                                <span class="d-block small <?= $k['last'] > 0 ? 'text-success' : 'text-secondary' ?>"><?= e($k['last'] > 0
                                    ? t('ssh.key_last', ['time' => date('d.m.Y H:i', $k['last']), 'from' => $k['from']]) : t('ssh.key_never')) ?></span>
                                <?php if ($k['restricted']): ?><span class="d-block small text-secondary"><?= e(t('ssh.key_restricted')) ?></span><?php endif; ?>
                                <?php if (!$k['removable']): ?><span class="d-block small text-secondary"><?= e(t('ssh.key_stays')) ?></span><?php endif; ?>
                            </label>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php if (in_array(true, array_column($keyList['keys'], 'removable'), true)): ?>
                    <div class="card-body border-top row g-2 align-items-end">
                        <div class="col-sm-5">
                            <label class="form-label" for="sv-ssh-key-pw"><?= e(t('ssh.password')) ?></label>
                            <input type="password" class="form-control" id="sv-ssh-key-pw" name="current_password" autocomplete="current-password" required>
                        </div>
                        <div class="col-sm-7"><button type="submit" class="btn btn-outline-danger"><?= e(t('ssh.key_remove')) ?></button></div>
                    </div>
                <?php endif; ?>
                <?php if ($keyList['since'] > 0): ?>
                    <div class="card-footer bg-transparent small text-secondary"><?= e(t('ssh.log_since', ['date' => date('d.m.Y', $keyList['since'])])) ?></div>
                <?php endif; ?>
            <?php endif; ?>
        </form>
    <?php endif; ?>

    <p class="small text-secondary mt-4 mb-0"><?= e(t('ssh.safety')) ?> <span class="sv-mono">sudo sernuvio-ssh --open</span></p>
<?php endif; ?>
