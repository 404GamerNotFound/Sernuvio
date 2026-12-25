<?php
/**
 * Gesperrte Adressen, Sperrregeln, Sicherheitsupdates.
 *
 * @var ?array{installed: bool, running: bool, jails: list<array{name: string, failed: int, banned: int, total: int, ips: list<string>}>,
 *             bantime: string, findtime: string, maxretry: int, ignore: list<string>, ignore_base: list<string>,
 *             updates: ?bool, reboot: bool} $state
 * @var string $error
 * @var string $clientIp
 */
use Sernuvio\Core\ServerProtect;

$zeitauswahl = static function (string $name, string $stand): void { ?>
    <select class="form-select form-select-sm" id="sv-<?= e($name) ?>" name="<?= e($name) ?>">
        <?php foreach (ServerProtect::TIMES as $zeit): ?>
            <option value="<?= e($zeit) ?>" <?= $zeit === $stand ? 'selected' : '' ?>><?= e(t('protect.time.' . $zeit)) ?></option>
        <?php endforeach; ?>
    </select>
<?php };
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('protect.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('protect.intro')) ?></p>
</div>

<?php if ($state === null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
    <?php return; ?>
<?php endif; ?>

<?php if ($state['reboot']): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('update.reboot_required')) ?></div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-12 col-xl-7">
        <section class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('protect.banned_title')) ?></div>
            <?php if (!$state['running']): ?>
                <div class="card-body text-secondary"><?= e(t($state['installed'] ? 'protect.error.not_running' : 'protect.not_installed')) ?></div>
            <?php elseif ($state['jails'] === []): ?>
                <div class="card-body text-secondary"><?= e(t('protect.no_jails')) ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($state['jails'] as $jail): ?>
                        <div class="list-group-item">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <span class="fw-medium sv-mono"><?= e($jail['name']) ?></span>
                                <span class="small text-secondary"><?= e(t('protect.jail_counts', ['banned' => (string) $jail['banned'],
                                    'total' => (string) $jail['total'], 'failed' => (string) $jail['failed']])) ?></span>
                            </div>
                            <?php foreach ($jail['ips'] as $ip): ?>
                                <form method="post" action="/settings/protection/unban" class="d-flex align-items-center justify-content-between gap-2 mt-2">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="ip" value="<?= e($ip) ?>">
                                    <span class="sv-mono small text-break"><?= e($ip) ?></span>
                                    <button type="submit" class="btn btn-sm sv-chip flex-shrink-0"><?= e(t('protect.unban')) ?></button>
                                </form>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-12 col-xl-5">
        <?php if ($state['running']): ?>
            <section class="card mb-4">
                <div class="card-header bg-transparent fw-medium"><?= e(t('protect.rules_title')) ?></div>
                <form class="card-body" method="post" action="/settings/protection/fail2ban">
                    <?= csrf_field() ?>
                    <p class="small text-secondary"><?= e(t('protect.rules_intro')) ?></p>
                    <div class="row g-3 mb-3">
                        <div class="col-6">
                            <label class="form-label small" for="sv-maxretry"><?= e(t('protect.maxretry')) ?></label>
                            <input type="number" class="form-control form-control-sm" id="sv-maxretry" name="maxretry" required
                                   min="<?= ServerProtect::MIN_RETRY ?>" max="<?= ServerProtect::MAX_RETRY ?>" value="<?= (int) $state['maxretry'] ?>">
                        </div>
                        <div class="col-6">
                            <label class="form-label small" for="sv-findtime"><?= e(t('protect.findtime')) ?></label>
                            <?php $zeitauswahl('findtime', $state['findtime']); ?>
                        </div>
                        <div class="col-12">
                            <label class="form-label small" for="sv-bantime"><?= e(t('protect.bantime')) ?></label>
                            <?php $zeitauswahl('bantime', $state['bantime']); ?>
                        </div>
                        <div class="col-12">
                            <label class="form-label small" for="sv-ignore"><?= e(t('protect.ignore')) ?></label>
                            <textarea class="form-control form-control-sm sv-mono" id="sv-ignore" name="ignore" rows="3" spellcheck="false"><?= e(implode("\n", $state['ignore'])) ?></textarea>
                            <div class="form-text"><?= e(t('protect.ignore_hint', ['ip' => $clientIp, 'fixed' => implode(', ', $state['ignore_base'])])) ?></div>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t('common.save')) ?></button>
                </form>
            </section>
        <?php endif; ?>

        <section class="card">
            <div class="card-header bg-transparent d-flex justify-content-between gap-2">
                <span class="fw-medium"><?= e(t('protect.updates_title')) ?></span>
                <?php if ($state['updates'] !== null): ?>
                    <span class="badge text-bg-<?= $state['updates'] ? 'success-subtle text-success-emphasis' : 'warning-subtle text-warning-emphasis' ?>">
                        <?= e(t($state['updates'] ? 'options.on' : 'options.off')) ?>
                    </span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <p class="small text-secondary"><?= e(t('protect.updates_intro')) ?></p>
                <?php if ($state['updates'] === null): ?>
                    <p class="small mb-0"><?= e(t('protect.error.no_updates')) ?></p>
                <?php else: ?>
                    <form method="post" action="/settings/protection/updates">
                        <?= csrf_field() ?>
                        <input type="hidden" name="enabled" value="<?= $state['updates'] ? '0' : '1' ?>">
                        <?php if ($state['updates']): ?>
                            <label class="form-label small" for="sv-protect-password"><?= e(t('ssh.password')) ?></label>
                            <input type="password" class="form-control form-control-sm mb-2" id="sv-protect-password" name="current_password"
                                   autocomplete="current-password" required>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-sm <?= $state['updates'] ? 'sv-chip' : 'btn-primary' ?>">
                            <?= e(t($state['updates'] ? 'protect.updates_off' : 'protect.updates_on')) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
