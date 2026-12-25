<?php
/**
 * Laravel an einer Webseite: Webstamm, Veröffentlichen und artisan (mit
 * laufendem Protokoll), Queue-Worker und Planer, Journal.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $reason
 * @var array<string, mixed> $info
 * @var array<string, mixed>|null $job
 * @var string $log
 * @var int $offset
 * @var string $error
 * @var array<string, mixed>|null $status
 * @var string $statusError
 * @var int $memoryMax
 * @var string|null $journal
 */
$id = (int) $website['id'];
$base = '/websites/' . $id . '/phpapp';
$laeuft = in_array((string) ($job['state'] ?? ''), ['queued', 'running', 'delegated'], true);
$werte = (array) ($info['settings'] ?? []);
$webDir = (string) ($info['web_dir'] ?? '');
$dienst = static function (?array $stand): array {
    $aktiv = (string) ($stand['active'] ?? '');

    return match (true) {
        $stand === null || !($stand['loaded'] ?? false) => ['secondary', t('phpapp.state_off')],
        $aktiv === 'active' => ['success', t('phpapp.state_running')],
        $aktiv === 'failed' => ['danger', t('phpapp.state_failed')],
        default => ['warning', $aktiv !== '' ? $aktiv : t('phpapp.state_off')],
    };
};
[$workerTon, $workerText] = $dienst(is_array($status['worker'] ?? null) ? $status['worker'] : null);
[$planerTon, $planerText] = $dienst(is_array($status['scheduler'] ?? null) ? $status['scheduler'] : null);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('phpapp.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= $id ?>">
        <?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span>
    </a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif (!$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e($reason) ?></div>
<?php elseif (!($info['detected'] ?? false)): ?>
    <div class="alert alert-info" role="alert"><?= e(t('phpapp.not_detected')) ?></div>
<?php else: ?>

<div class="row g-3">
    <div class="col-12 col-xl-7">
        <section class="card mb-3" data-sv-job data-sv-job-url="<?= e($base) ?>/status"
                 data-sv-job-running="<?= $laeuft ? '1' : '0' ?>"
                 data-sv-job-offset="<?= (int) $offset ?>"
                 data-sv-text-done="<?= e(t('phpapp.done')) ?>"
                 data-sv-text-failed="<?= e(t('phpapp.failed')) ?>">
            <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span class="d-flex align-items-center gap-2"><?= icon('upload', 'text-secondary') ?><span class="fw-medium"><?= e(t('phpapp.deploy_title')) ?></span></span>
                <span class="small" data-sv-job-status><?= $laeuft ? e(t('phpapp.running')) : '' ?></span>
            </div>
            <div class="card-body">
                <p class="small text-secondary"><?= e(t('phpapp.deploy_intro')) ?></p>
                <div class="d-flex flex-wrap gap-2 align-items-end">
                    <form method="post" action="<?= e($base) ?>/run">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="deploy">
                        <button type="submit" class="btn btn-primary btn-sm" <?= $laeuft ? 'disabled' : '' ?>><?= e(t('phpapp.deploy')) ?></button>
                    </form>
                    <form method="post" action="<?= e($base) ?>/run" class="d-flex gap-2 align-items-end ms-md-auto">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="artisan">
                        <div>
                            <label class="form-label small mb-1" for="sv-artisan">artisan</label>
                            <select class="form-select form-select-sm sv-mono" id="sv-artisan" name="command">
                                <?php foreach (\Sernuvio\Core\PhpApp::ARTISAN as $befehl): ?>
                                    <option value="<?= e($befehl) ?>"><?= e($befehl) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-sm sv-chip" <?= $laeuft ? 'disabled' : '' ?>><?= e(t('phpapp.run_artisan')) ?></button>
                    </form>
                </div>
            </div>
            <?php if ($log !== '' || $laeuft): ?>
                <div class="card-body border-top">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="small text-secondary"><?= e(t('phpapp.log')) ?></span>
                        <?php if (!$laeuft): ?>
                            <form method="post" action="<?= e($base) ?>/forget">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('wordpress.clear')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                    <pre class="sv-job-log" data-sv-job-log><?= e($log) ?></pre>
                </div>
            <?php endif; ?>
        </section>

        <section class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('logs', 'text-secondary') ?><span class="fw-medium"><?= e(t('phpapp.journal')) ?></span>
                <?php if ($journal === null): ?>
                    <a class="btn btn-sm sv-chip ms-auto" href="<?= e($base) ?>?journal=1#sv-phpapp-journal"><?= e(t('phpapp.journal_show')) ?></a>
                <?php endif; ?>
            </div>
            <?php if ($journal !== null): ?>
                <pre class="sv-job-log mb-0" id="sv-phpapp-journal"><?= e($journal !== '' ? $journal : t('phpapp.journal_empty')) ?></pre>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-12 col-xl-5">
        <section class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('files', 'text-secondary') ?><span class="fw-medium"><?= e(t('phpapp.webroot_title')) ?></span>
                <span class="badge ms-auto text-bg-<?= $webDir === 'public' ? 'success' : 'warning' ?> sv-mono"><?= e($webDir === '' ? '/' : '/' . $webDir) ?></span>
            </div>
            <form class="card-body small" method="post" action="<?= e($base) ?>/webroot">
                <?= csrf_field() ?>
                <p class="text-secondary mb-2"><?= e(t($webDir === 'public' ? 'phpapp.webroot_ok' : 'phpapp.webroot_warn')) ?></p>
                <input type="hidden" name="web_dir" value="<?= $webDir === 'public' ? '' : 'public' ?>">
                <button type="submit" class="btn btn-sm <?= $webDir === 'public' ? 'sv-chip' : 'btn-primary' ?>"
                        <?= $webDir !== 'public' && !($info['has_public'] ?? false) ? 'disabled' : '' ?>>
                    <?= e(t($webDir === 'public' ? 'phpapp.webroot_reset' : 'phpapp.webroot_public')) ?>
                </button>
            </form>
        </section>

        <section class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('activity', 'text-secondary') ?><span class="fw-medium"><?= e(t('phpapp.services_title')) ?></span>
            </div>
            <form class="card-body small" method="post" action="<?= e($base) ?>/settings">
                <?= csrf_field() ?>
                <?php if ($statusError !== ''): ?><div class="alert alert-warning py-2"><?= e($statusError) ?></div><?php endif; ?>
                <div class="form-check form-switch mb-1">
                    <input class="form-check-input" type="checkbox" role="switch" id="sv-pa-worker" name="worker" value="1" <?= ($werte['worker'] ?? false) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-pa-worker"><?= e(t('phpapp.worker')) ?></label>
                    <span class="badge text-bg-<?= e($workerTon) ?> ms-1"><?= e($workerText) ?></span>
                </div>
                <div class="row g-2 mb-2 ps-4">
                    <div class="col-7">
                        <label class="form-label mb-1" for="sv-pa-queues"><?= e(t('phpapp.queues')) ?></label>
                        <input type="text" class="form-control form-control-sm sv-mono" id="sv-pa-queues" name="queues"
                               value="<?= e((string) ($werte['queues'] ?? '')) ?>" placeholder="default">
                    </div>
                    <div class="col-5">
                        <label class="form-label mb-1" for="sv-pa-memory"><?= e(t('phpapp.memory')) ?></label>
                        <input type="number" class="form-control form-control-sm" id="sv-pa-memory" name="memory" min="64" max="<?= (int) $memoryMax ?>"
                               value="<?= (int) ($werte['memory'] ?? 256) ?>">
                    </div>
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="sv-pa-scheduler" name="scheduler" value="1" <?= ($werte['scheduler'] ?? false) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-pa-scheduler"><?= e(t('phpapp.scheduler')) ?></label>
                    <span class="badge text-bg-<?= e($planerTon) ?> ms-1"><?= e($planerText) ?></span>
                </div>
                <div class="form-check mb-1">
                    <input class="form-check-input" type="checkbox" id="sv-pa-migrate" name="migrate_on_deploy" value="1" <?= ($werte['migrate_on_deploy'] ?? true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-pa-migrate"><?= e(t('phpapp.migrate_on_deploy')) ?></label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="sv-pa-git" name="deploy_after_git" value="1" <?= ($werte['deploy_after_git'] ?? true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="sv-pa-git"><?= e(t('phpapp.deploy_after_git')) ?></label>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t('phpapp.save')) ?></button>
                    <?php if ($werte['worker'] ?? false): ?>
                        <button type="submit" class="btn btn-sm sv-chip" formaction="<?= e($base) ?>/restart"><?= e(t('phpapp.restart')) ?></button>
                    <?php endif; ?>
                </div>
                <div class="form-text"><?= e(t('phpapp.services_hint')) ?></div>
            </form>
        </section>
    </div>
</div>

<?php endif; ?>
