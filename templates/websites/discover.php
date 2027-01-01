<?php
/**
 * Gefundene Webseiten des Servers.
 *
 * @var bool $ok
 * @var string $error
 * @var int $found
 * @var list<array<string, mixed>> $sites
 * @var list<array{name: string, root: string, reason: string}> $skipped
 * @var bool $helper
 */
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <div>
        <h1 class="h4 mb-1"><?= e(t('discovery.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('discovery.intro')) ?></p>
    </div>
    <a href="/websites" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
        <?= icon('websites') ?><?= e(t('discovery.back')) ?>
    </a>
</div>

<?php if (!$helper): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e(t('discovery.helper_missing')) ?></div>
            <div class="small"><?= e(t('discovery.helper_missing_hint')) ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if (!$ok): ?>
    <div class="alert alert-danger" role="alert">
        <div class="fw-medium"><?= e(t('discovery.failed')) ?></div>
        <pre class="sv-output mt-2 mb-0"><?= e($error) ?></pre>
    </div>
<?php elseif ($sites === []): ?>
    <div class="card">
        <div class="card-body">
            <p class="mb-0 text-secondary">
                <?= e($found === 0 ? t('discovery.none_found') : t('discovery.all_known', ['count' => $found])) ?>
            </p>
        </div>
    </div>
<?php else: ?>
    <form method="post" action="/websites/discover">
        <?= csrf_field() ?>
        <div class="card">
            <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
                <span class="d-flex align-items-center gap-2">
                    <?= icon('search', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('discovery.new_title')) ?></span>
                    <span class="badge text-bg-secondary"><?= count($sites) ?></span>
                </span>
                <span class="small text-secondary">
                    <?= e(t('discovery.found_total', ['count' => $found])) ?>
                </span>
            </div>

            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead>
                        <tr>
                            <th style="width: 2.5rem">
                                <input class="form-check-input" type="checkbox" id="sv-all"
                                       data-sv-toggle-all="import" checked
                                       aria-label="<?= e(t('discovery.select_all')) ?>">
                            </th>
                            <th><?= e(t('discovery.domain')) ?></th>
                            <th><?= e(t('discovery.document_root')) ?></th>
                            <th><?= e(t('discovery.manage_vhost')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($sites as $site): ?>
                            <?php $key = e((string) $site['domain']); ?>
                            <tr>
                                <td>
                                    <input class="form-check-input" type="checkbox" checked
                                           name="import[<?= $key ?>]" value="1"
                                           id="sv-imp-<?= $key ?>"
                                           aria-label="<?= $key ?>">
                                </td>
                                <td>
                                    <label class="fw-medium mb-0" for="sv-imp-<?= $key ?>">
                                        <?= $key ?>
                                    </label>
                                    <div class="d-flex flex-wrap gap-1 mt-1">
                                        <?php if ($site['ssl']): ?>
                                            <span class="badge text-bg-light border"><?= e(t('dashboard.ssl_active')) ?></span>
                                        <?php endif; ?>
                                        <?php if ((string) $site['php_version'] !== ''): ?>
                                            <span class="badge text-bg-light border">
                                                PHP <?= e((string) $site['php_version']) ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php foreach ($site['aliases'] as $alias): ?>
                                            <span class="badge text-bg-light border sv-mono"><?= e((string) $alias) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td>
                                    <code class="sv-mono text-break"><?= e((string) $site['document_root']) ?></code>
                                    <?php if (!$site['root_exists']): ?>
                                        <span class="d-block small text-warning-emphasis">
                                            <?= e(t('discovery.root_missing')) ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="form-check form-switch mb-0">
                                        <input class="form-check-input" type="checkbox" role="switch"
                                               name="manage[<?= $key ?>]" value="1"
                                               id="sv-man-<?= $key ?>">
                                        <label class="form-check-label small" for="sv-man-<?= $key ?>">
                                            <?= e(t('discovery.manage_switch')) ?>
                                        </label>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <div class="card-body border-top">
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
                        <?= icon('add') ?><?= e(t('discovery.import')) ?>
                    </button>
                    <span class="small text-secondary"><?= e(t('discovery.manage_hint')) ?></span>
                </div>
            </div>
        </div>
    </form>
<?php endif; ?>

<?php if ($skipped !== []): ?>
    <section class="card mt-3">
        <div class="card-header bg-transparent">
            <h2 class="h6 mb-1"><?= e(t('discovery.skipped_title')) ?></h2>
            <p class="small text-secondary mb-0"><?= e(t('discovery.skipped_intro')) ?></p>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($skipped as $s): ?>
                <li class="list-group-item">
                    <div class="fw-medium text-break"><?= e($s['name'] !== '' ? $s['name'] : t('discovery.skipped_default')) ?></div>
                    <?php if ($s['root'] !== ''): ?><code class="sv-mono small text-break"><?= e($s['root']) ?></code><?php endif; ?>
                    <div class="small text-secondary"><?= e(t('discovery.skip_' . $s['reason'])) ?></div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<p class="small text-secondary mt-3 mb-0"><?= e(t('discovery.source_hint')) ?></p>
