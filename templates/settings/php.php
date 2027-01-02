<?php
use Sernuvio\Core\PhpManager;

$jobBadge = [
    PhpManager::JOB_PENDING => ['secondary', 'settings.job_pending'],
    PhpManager::JOB_RUNNING => ['info', 'settings.job_running'],
    PhpManager::JOB_DONE => ['success', 'settings.job_done'],
    PhpManager::JOB_FAILED => ['danger', 'settings.job_failed'],
];

$unfinished = false;
foreach ($jobs as $job) {
    if (in_array($job['status'], [PhpManager::JOB_PENDING, PhpManager::JOB_RUNNING], true)) {
        $unfinished = true;
    }
}
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('settings.php_title')) ?></h1>
        <p class="text-secondary mb-0">
            <?= e(t('settings.profile', ['label' => (string) $profile['label']])) ?>
            · <code class="sv-mono"><?= e($profile['package_manager']) ?></code>
        </p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/settings/php?refresh=1">
        <?= icon('clock') ?><span><?= e(t('settings.refresh')) ?></span>
    </a>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e($error) ?></div>
    </div>
<?php endif; ?>

<div class="alert alert-info d-flex align-items-start gap-2" role="alert">
    <?= icon('info', 'mt-1 flex-shrink-0') ?>
    <div>
        <?= e($discovered ? t('settings.discovery_hint') : t('settings.allowlist_hint')) ?>
        <?php if ($autoInstall): ?>
            <div class="mt-1 small"><?= e(t('settings.auto_install_hint')) ?></div>
        <?php endif; ?>
    </div>
</div>

<?php if ($sourceMissing): ?>
    <section class="card mb-3">
        <div class="card-body d-flex flex-wrap align-items-start justify-content-between gap-3">
            <div class="flex-grow-1" style="flex-basis: 24rem">
                <h2 class="h6 mb-1"><?= e(t('phpsource.title')) ?></h2>
                <p class="mb-1"><?= e(t('phpsource.text')) ?></p>
                <p class="small text-secondary mb-0"><?= e(t('phpsource.hint')) ?></p>
            </div>
            <form method="post" action="/settings/php/source" data-sv-confirm="<?= e(t('phpsource.confirm')) ?>"><?= csrf_field() ?>
                <button type="submit" class="btn btn-primary"<?= $unfinished ? ' disabled' : '' ?>><?= e(t('phpsource.button')) ?></button>
            </form>
        </div>
    </section>
<?php endif; ?>

<!-- Übersicht der Versionen -->
<div class="card mb-3">
    <div class="card-header bg-transparent fw-medium"><?= e(t('settings.versions')) ?></div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead>
                <tr>
                    <th scope="col"><?= e(t('settings.version')) ?></th>
                    <th scope="col"><?= e(t('settings.state')) ?></th>
                    <th scope="col"><?= e(t('settings.support')) ?></th>
                    <th scope="col">FPM</th>
                    <th scope="col"><?= e(t('settings.extensions')) ?></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($overview as $row): ?>
                <tr>
                    <td class="fw-medium">PHP <?= e($row['version']) ?>
                        <?php if ((string) $row['version'] === $defaultVersion): ?><a class="badge text-bg-primary-subtle text-primary-emphasis text-decoration-none ms-1" href="/settings/options"><?= e(t('phpsource.default')) ?></a><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($row['installed']): ?>
                            <span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('settings.installed')) ?></span>
                        <?php else: ?>
                            <span class="badge bg-body-tertiary border text-secondary"><?= e(t('settings.not_installed')) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php $phase = $support[(string) $row['version']] ?? null; ?>
                        <?php if ($phase === null): ?>
                            <span class="text-secondary">–</span>
                        <?php else: ?>
                            <span class="badge text-bg-<?= e($phase['tone']) ?>-subtle text-<?= e($phase['tone']) ?>-emphasis">
                                <?= e(t('settings.support_' . $phase['phase'])) ?>
                            </span>
                            <?php if ($phase['until'] !== ''): ?>
                                <div class="small text-secondary"><?= e(t('settings.support_until', ['date' => $phase['until']])) ?></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?= $row['fpm'] ? icon('ok', 'text-success') : '<span class="text-secondary">–</span>' ?>
                    </td>
                    <td>
                        <?php if ($row['extensions'] === []): ?>
                            <span class="text-secondary">–</span>
                        <?php else: ?>
                            <a class="small text-decoration-none" data-bs-toggle="collapse"
                               href="#sv-ext-<?= e(str_replace('.', '-', (string) $row['version'])) ?>" role="button">
                                <?= e(t('settings.extension_count', ['count' => count($row['extensions'])])) ?>
                            </a>
                            <div class="collapse mt-2" id="sv-ext-<?= e(str_replace('.', '-', (string) $row['version'])) ?>">
                                <div class="d-flex flex-wrap gap-1">
                                    <?php foreach ($row['extensions'] as $extension): ?>
                                        <span class="badge text-bg-light border sv-mono"><?= e($extension) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Installieren -->
<div class="card mb-3">
    <div class="card-header bg-transparent fw-medium"><?= e(t('settings.install')) ?></div>
    <div class="card-body">
        <?php if ($offeredVersions === []): ?>
            <p class="text-secondary mb-0"><?= e(t('settings.nothing_offered')) ?></p>
        <?php else: ?>
        <form method="post" action="/settings/php/install">
            <?= csrf_field() ?>
            <div class="row g-3 mb-3">
                <div class="col-12 col-md-4">
                    <label for="version" class="form-label"><?= e(t('settings.version')) ?></label>
                    <select class="form-select" id="version" name="version" data-sv-php-select>
                        <?php foreach ($offeredVersions as $version): ?>
                            <option value="<?= e($version) ?>"<?= $version === $selectedVersion ? ' selected' : '' ?>>
                                PHP <?= e($version) ?><?= ($installedByVersion[$version] ?? []) !== [] ? ' — ' . e(t('settings.installed')) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-8 d-flex align-items-center">
                    <div class="form-check form-switch mt-md-4">
                        <input class="form-check-input" type="checkbox" role="switch" id="with_fpm" name="with_fpm" value="1">
                        <label class="form-check-label" for="with_fpm"><?= e(t('settings.with_fpm')) ?></label>
                    </div>
                </div>
            </div>

            <?php foreach ($offeredVersions as $version): ?>
                <?php $installed = $installedByVersion[$version] ?? []; ?>
                <div data-sv-php-group="<?= e($version) ?>" class="mb-3">
                    <span class="form-label d-block"><?= e(t('settings.choose_extensions')) ?></span>
                    <div class="row g-2">
                        <?php foreach ($offeredExtensions as $extension): ?>
                            <?php
                            $isInstalled = in_array($extension, $installed, true);
                            $id = 'ext-' . str_replace('.', '-', $version) . '-' . $extension;
                            ?>
                            <div class="col-6 col-sm-4 col-lg-3">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox"
                                           id="<?= e($id) ?>" name="extensions[]" value="<?= e($extension) ?>"
                                           <?= $isInstalled ? 'checked disabled' : '' ?>>
                                    <label class="form-check-label sv-mono<?= $isInstalled ? ' text-secondary' : '' ?>"
                                           for="<?= e($id) ?>">
                                        <?= e($extension) ?>
                                        <?php if ($isInstalled): ?>
                                            <span class="small">(<?= e(t('settings.already')) ?>)</span>
                                        <?php endif; ?>
                                    </label>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                <?= icon('add') ?><span><?= e(t('settings.install_start')) ?></span>
            </button>
            <span class="small text-secondary ms-2"><?= e(t('settings.install_note')) ?></span>
        </form>
        <?php endif; ?>
    </div>
</div>

<!-- Aufträge -->
<div class="card"<?= $unfinished ? ' data-sv-poll="5"' : '' ?>>
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between">
        <span class="fw-medium"><?= e(t('settings.jobs')) ?></span>
        <?php if ($unfinished): ?>
            <span class="small text-secondary"><?= e(t('settings.auto_refresh')) ?></span>
        <?php endif; ?>
    </div>
    <?php if ($jobs === []): ?>
        <div class="sv-empty">
            <?= icon('clock', 'mb-2') ?>
            <p class="mb-0"><?= e(t('settings.no_jobs')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($jobs as $job): ?>
                <?php [$tone, $label] = $jobBadge[$job['status']] ?? $jobBadge[PhpManager::JOB_PENDING]; ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                        <span class="fw-medium"><?= e(($job['source'] ?? false) === true ? t('phpsource.job') : 'PHP ' . ($job['version'] ?? '?')) ?></span>
                        <span class="small text-secondary sv-mono">
                            <?= e(implode(', ', (array) ($job['extensions'] ?? []))) ?>
                            <?= !empty($job['fpm']) ? ' + fpm' : '' ?>
                        </span>
                        <span class="small text-secondary ms-auto"><?= e($job['created_at'] ?? '') ?></span>
                        <?php if (($job['log'] ?? '') !== ''): ?>
                            <a class="small text-decoration-none" data-bs-toggle="collapse"
                               href="#sv-job-<?= e((string) $job['id']) ?>" role="button"><?= e(t('settings.show_log')) ?></a>
                        <?php endif; ?>
                    </div>
                    <?php if (($job['log'] ?? '') !== ''): ?>
                        <div class="collapse mt-2" id="sv-job-<?= e((string) $job['id']) ?>">
                            <pre class="sv-output mb-0"><?= e($job['log']) ?></pre>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
