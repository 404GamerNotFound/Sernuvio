<?php
/**
 * Systemprüfung: ist der Server für Sernuvio eingerichtet?
 *
 * @var list<array{id: string, label: string, state: string, detail: string, hint: string, action: ?array{url: string, label: string}}> $checks
 * @var array{ok: int, warn: int, fail: int} $summary
 * @var bool $installed
 * @var ?string $installedAt
 */
use Sernuvio\Core\SystemCheck;

$ton = [
    SystemCheck::OK => ['success', 'ok', 'settings.state_ok'],
    SystemCheck::WARN => ['warning', 'warn', 'settings.state_warn'],
    SystemCheck::FAIL => ['danger', 'close', 'settings.state_fail'],
];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('settings.system_title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('settings.system_subtitle')) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/update">
            <?= icon('refresh') ?> <?= e(t('update.title')) ?>
        </a>
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/system/sync">
            <?= icon('stack') ?> <?= e(t('website_sync.server_setup')) ?>
        </a>
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/system/cluster">
            <?= icon('stack') ?> <?= e(t('cluster_setup.title')) ?>
        </a>
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/system/analytics">
            <?= icon('activity') ?> <?= e(t('analytics.title')) ?>
        </a>
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/system/security">
            <?= icon('security') ?> <?= e(t('security.title')) ?>
        </a>
        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2" href="/settings/system/notifications">
            <?= icon('shield') ?> <?= e(t('notifications.title')) ?>
        </a>
        <span class="badge text-bg-success-subtle text-success-emphasis">
            <?= (int) $summary[SystemCheck::OK] ?> <?= e(t('settings.state_ok')) ?>
        </span>
        <?php if ($summary[SystemCheck::WARN] > 0): ?>
            <span class="badge text-bg-warning-subtle text-warning-emphasis">
                <?= (int) $summary[SystemCheck::WARN] ?> <?= e(t('settings.state_warn')) ?>
            </span>
        <?php endif; ?>
        <?php if ($summary[SystemCheck::FAIL] > 0): ?>
            <span class="badge text-bg-danger-subtle text-danger-emphasis">
                <?= (int) $summary[SystemCheck::FAIL] ?> <?= e(t('settings.state_fail')) ?>
            </span>
        <?php endif; ?>
    </div>
</div>

<?php if (!$installed): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div class="min-w-0">
            <div class="fw-medium"><?= e(t('settings.not_installed')) ?></div>
            <div class="small"><?= e(t('settings.not_installed_hint')) ?></div>
            <div class="d-flex align-items-start gap-2 mt-2">
                <pre class="sv-output flex-grow-1 mb-0">sudo ./install.sh</pre>
                <button type="button" class="btn btn-sm sv-chip flex-shrink-0"
                        data-sv-copy="sudo ./install.sh"
                        data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
            </div>
        </div>
    </div>
<?php elseif ($installedAt !== null): ?>
    <p class="small text-secondary"><?= e(explode("\n", $installedAt)[0]) ?></p>
<?php endif; ?>

<div class="card">
    <div class="list-group list-group-flush">
        <?php foreach ($checks as $check): ?>
            <?php [$farbe, $symbol, $label] = $ton[$check['state']] ?? $ton[SystemCheck::WARN]; ?>
            <div class="list-group-item d-flex flex-wrap align-items-start gap-3">
                <span class="badge text-bg-<?= e($farbe) ?> d-inline-flex align-items-center gap-1 flex-shrink-0">
                    <?= icon($symbol) ?><span><?= e(t($label)) ?></span>
                </span>

                <div class="min-w-0 flex-grow-1">
                    <div class="fw-medium"><?= e($check['label']) ?></div>
                    <div class="small text-secondary sv-mono text-break"><?= e($check['detail']) ?></div>
                    <?php if ($check['hint'] !== '' && $check['state'] !== SystemCheck::OK): ?>
                        <div class="small mt-1"><?= e($check['hint']) ?></div>
                    <?php endif; ?>
                </div>

                <?php if (($check['action'] ?? null) !== null && $check['state'] !== SystemCheck::OK): ?>
                    <form method="post" action="<?= e($check['action']['url']) ?>" class="flex-shrink-0">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-outline-primary">
                            <?= e($check['action']['label']) ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<p class="small text-secondary mt-3 d-flex align-items-start gap-2">
    <?= icon('info', 'mt-1 flex-shrink-0') ?>
    <span><?= e(t('settings.system_cli')) ?> <code class="sv-mono">php bin/doctor.php</code></span>
</p>
