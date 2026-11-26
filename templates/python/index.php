<?php
/**
 * Python an einer Webseite.
 *
 * Drei Teile wie bei Composer: was das Projekt verlangt (requirements.txt),
 * was installiert ist, und das Protokoll des letzten Laufs.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $reason
 * @var array<string, mixed> $info
 * @var array<string, mixed>|null $job
 * @var string $log
 * @var int $offset
 * @var string $error
 */
$id = (int) $website['id'];
$laeuft = in_array((string) ($job['state'] ?? ''), ['queued', 'running', 'delegated'], true);
$pakete = (array) ($info['packages'] ?? []);
$verlangt = (array) ($info['required'] ?? []);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('python.title')) ?></h1>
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
<?php else: ?>

<section class="card mb-3" data-sv-job data-sv-job-url="/websites/<?= $id ?>/python/status"
         data-sv-job-running="<?= $laeuft ? '1' : '0' ?>"
         data-sv-job-offset="<?= $offset ?>"
         data-sv-text-done="<?= e(t('python.done')) ?>"
         data-sv-text-failed="<?= e(t('python.failed')) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('python', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('python.environment')) ?></span>
        </span>
        <span class="small" data-sv-job-status>
            <?php if ($laeuft): ?>
                <span class="text-secondary"><?= e(t('python.running', ['action' => (string) ($job['action'] ?? '')])) ?></span>
            <?php elseif (($job['state'] ?? '') === 'done'): ?>
                <span class="text-success"><?= e(t('python.done')) ?></span>
            <?php elseif (($job['state'] ?? '') === 'failed'): ?>
                <span class="text-danger"><?= e(t('python.failed')) ?></span>
            <?php endif; ?>
        </span>
    </div>

    <div class="card-body">
        <?php if (!($info['has_requirements'] ?? false)): ?>
            <p class="small text-secondary"><?= e(t('python.no_requirements')) ?></p>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php foreach (['install', 'update', 'check', 'freeze', 'recreate'] as $aktion): ?>
                <form method="post" action="/websites/<?= $id ?>/python/run">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= e($aktion) ?>">
                    <button type="submit" class="btn btn-sm <?= $aktion === 'install' ? 'btn-primary' : 'sv-chip' ?>"
                            <?= $laeuft ? 'disabled' : '' ?>>
                        <?= e(t('python.action_' . $aktion)) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>

        <form method="post" action="/websites/<?= $id ?>/python/run" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <div class="col-12 col-md-6">
                <label class="form-label small" for="sv-python-packages"><?= e(t('python.packages')) ?></label>
                <input type="text" class="form-control form-control-sm" id="sv-python-packages"
                       name="packages" placeholder="requests==2.32.3" <?= $laeuft ? 'disabled' : '' ?>>
            </div>
            <div class="col-auto d-flex gap-2">
                <button type="submit" name="action" value="add" class="btn btn-sm btn-primary"
                        <?= $laeuft ? 'disabled' : '' ?>><?= e(t('python.action_add')) ?></button>
                <button type="submit" name="action" value="remove" class="btn btn-sm sv-chip"
                        <?= $laeuft ? 'disabled' : '' ?>><?= e(t('python.action_remove')) ?></button>
            </div>
            <div class="col-12">
                <div class="form-text mt-0"><?= e(t('python.packages_hint')) ?></div>
            </div>
        </form>
    </div>

    <?php if ($log !== '' || $laeuft): ?>
        <div class="card-body border-top">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="small text-secondary"><?= e(t('python.log')) ?></span>
                <?php if (!$laeuft): ?>
                    <form method="post" action="/websites/<?= $id ?>/python/forget">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('python.clear')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
            <pre class="sv-job-log" data-sv-job-log><?= e($log) ?></pre>
        </div>
    <?php endif; ?>
</section>

<div class="row g-3">
    <div class="col-12 col-lg-6">
        <section class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('files', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('python.required')) ?></span>
                <span class="badge border bg-secondary-subtle text-secondary-emphasis border-secondary-subtle">
                    <?= count($verlangt) ?>
                </span>
            </div>
            <?php if ($verlangt === []): ?>
                <div class="sv-empty">
                    <?= icon('files', 'mb-2') ?>
                    <p class="mb-0"><?= e(($info['readable'] ?? true)
                        ? t('python.no_requirements') : t('python.requirements_unreadable')) ?></p>
                </div>
            <?php else: ?>
                <ul class="list-group list-group-flush">
                    <?php foreach ($verlangt as $zeile): ?>
                        <li class="list-group-item sv-mono small"><?= e((string) $zeile) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-12 col-lg-6">
        <section class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('package', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('python.installed')) ?></span>
                <span class="badge border bg-secondary-subtle text-secondary-emphasis border-secondary-subtle">
                    <?= count($pakete) ?>
                </span>
            </div>
            <?php if ($pakete === []): ?>
                <div class="sv-empty">
                    <?= icon('package', 'mb-2') ?>
                    <p class="mb-0"><?= e(t('python.no_packages')) ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th><?= e(t('python.package')) ?></th>
                                <th><?= e(t('python.version')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pakete as $paket): ?>
                                <tr>
                                    <td class="sv-mono small"><?= e((string) $paket['name']) ?></td>
                                    <td class="sv-mono small text-secondary"><?= e((string) $paket['version']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php endif; ?>
