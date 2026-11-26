<?php
/**
 * Composer an einer Webseite.
 *
 * Drei Teile: was das Projekt verlangt, was installiert ist, und das
 * Protokoll des letzten Laufs. Die Knöpfe stehen oben, weil man sie häufiger
 * braucht als die Paketliste darunter.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var array<string, mixed> $info
 * @var array<string, mixed>|null $job
 * @var string $log
 * @var int $offset
 * @var string $error
 */
$id = (int) $website['id'];
$laeuft = in_array((string) ($job['state'] ?? ''), ['queued', 'running', 'delegated'], true);
$pakete = (array) ($info['packages'] ?? []);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('composer.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= $id ?>">
        <?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span>
    </a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif (!$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('composer.not_installed')) ?></div>
<?php else: ?>

<section class="card mb-3" data-sv-job data-sv-job-url="/websites/<?= $id ?>/composer/status"
         data-sv-job-running="<?= $laeuft ? '1' : '0' ?>"
         data-sv-job-offset="<?= $offset ?>"
         data-sv-text-done="<?= e(t('composer.done')) ?>"
         data-sv-text-failed="<?= e(t('composer.failed')) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('composer', 'text-secondary') ?>
            <span class="fw-medium">
                <?= e(($info['name'] ?? '') !== '' ? (string) $info['name'] : t('composer.no_project')) ?>
            </span>
        </span>
        <span class="small" data-sv-job-status>
            <?php if ($laeuft): ?>
                <span class="text-secondary"><?= e(t('composer.running', ['action' => (string) ($job['action'] ?? '')])) ?></span>
            <?php elseif (($job['state'] ?? '') === 'done'): ?>
                <span class="text-success"><?= e(t('composer.done')) ?></span>
            <?php elseif (($job['state'] ?? '') === 'failed'): ?>
                <span class="text-danger"><?= e(t('composer.failed')) ?></span>
            <?php endif; ?>
        </span>
    </div>

    <div class="card-body">
        <?php if (!($info['has_json'] ?? false)): ?>
            <p class="small text-secondary"><?= e(t('composer.no_json')) ?></p>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2 mb-3">
            <?php foreach (['install', 'update', 'dump-autoload'] as $aktion): ?>
                <form method="post" action="/websites/<?= $id ?>/composer/run">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= e($aktion) ?>">
                    <button type="submit" class="btn btn-sm <?= $aktion === 'install' ? 'btn-primary' : 'sv-chip' ?>"
                            <?= $laeuft ? 'disabled' : '' ?>>
                        <?= e(t('composer.action_' . $aktion)) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>

        <form method="post" action="/websites/<?= $id ?>/composer/run" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <div class="col-12 col-md-6">
                <label class="form-label small" for="sv-composer-packages"><?= e(t('composer.packages')) ?></label>
                <input type="text" class="form-control form-control-sm" id="sv-composer-packages"
                       name="packages" placeholder="monolog/monolog:^3.0" <?= $laeuft ? 'disabled' : '' ?>>
            </div>
            <div class="col-auto">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" name="dev" id="sv-composer-dev"
                           <?= $laeuft ? 'disabled' : '' ?>>
                    <label class="form-check-label small" for="sv-composer-dev"><?= e(t('composer.dev')) ?></label>
                </div>
            </div>
            <div class="col-auto d-flex gap-2">
                <button type="submit" name="action" value="require" class="btn btn-sm btn-primary"
                        <?= $laeuft ? 'disabled' : '' ?>><?= e(t('composer.action_require')) ?></button>
                <button type="submit" name="action" value="remove" class="btn btn-sm sv-chip"
                        <?= $laeuft ? 'disabled' : '' ?>><?= e(t('composer.action_remove')) ?></button>
            </div>
            <div class="col-12">
                <div class="form-text mt-0"><?= e(t('composer.packages_hint')) ?></div>
            </div>
        </form>
    </div>

    <?php if ($log !== '' || $laeuft): ?>
        <div class="card-body border-top">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="small text-secondary"><?= e(t('composer.log')) ?></span>
                <?php if (!$laeuft): ?>
                    <form method="post" action="/websites/<?= $id ?>/composer/forget">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('composer.clear')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
            <pre class="sv-job-log" data-sv-job-log><?= e($log) ?></pre>
        </div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('package', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('composer.installed')) ?></span>
        <span class="badge border bg-secondary-subtle text-secondary-emphasis border-secondary-subtle">
            <?= count($pakete) ?>
        </span>
    </div>
    <?php if ($pakete === []): ?>
        <div class="sv-empty">
            <?= icon('package', 'mb-2') ?>
            <p class="mb-0"><?= e(($info['has_lock'] ?? false) ? t('composer.no_packages') : t('composer.no_lock')) ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th><?= e(t('composer.package')) ?></th>
                        <th><?= e(t('composer.version')) ?></th>
                        <th class="d-none d-md-table-cell"><?= e(t('composer.description')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pakete as $paket): ?>
                        <tr>
                            <td class="sv-mono small">
                                <?= e((string) $paket['name']) ?>
                                <?php if (($paket['direct'] ?? false) === true): ?>
                                    <span class="badge border bg-primary-subtle text-primary-emphasis border-primary-subtle">
                                        <?= e(t('composer.direct')) ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td class="sv-mono small text-secondary"><?= e((string) $paket['version']) ?></td>
                            <td class="small text-secondary d-none d-md-table-cell"><?= e((string) $paket['description']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<?php endif; ?>
