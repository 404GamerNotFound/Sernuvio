<?php
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\Auth;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\View;
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('websites.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('websites.subtitle', ['count' => count($websites)])) ?></p>
    </div>
    <?php if ($canCreate): ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if (Auth::isAdmin() && $discoveryEnabled): ?>
                <a href="/websites/discover" class="btn sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('search') ?>
                    <span><?= e(t('discovery.button')) ?></span>
                </a>
            <?php endif; ?>
            <button type="button" class="btn btn-primary d-inline-flex align-items-center gap-2"
                    data-bs-toggle="modal" data-bs-target="#svNewWebsite">
                <?= icon('add') ?>
                <span><?= e(t('websites.add')) ?></span>
            </button>
        </div>
    <?php endif; ?>
</div>

<?php if ($websites === [] && $mirrors === []): ?>
    <div class="card">
        <div class="sv-empty">
            <?= icon('websites', 'mb-2') ?>
            <p class="mb-1"><?= e(t('websites.empty')) ?></p>
            <p class="small mb-0"><?= e(Auth::isAdmin() ? t('websites.empty_hint_admin') : t('websites.empty_hint_user')) ?></p>
        </div>
    </div>
<?php elseif ($websites !== []): ?>
    <div class="row g-3">
        <?php foreach ($websites as $website): ?>
            <div class="col-12 col-md-6 col-xxl-4">
                <div class="card sv-site-card">
                    <?php if ($screenshotsEnabled): ?>
                        <?= View::partial('partials/screenshot', [
                            'website' => $website,
                            'exists' => (bool) ($website['has_screenshot'] ?? false),
                            'running' => (bool) ($website['screenshot_running'] ?? false),
                            'link' => true,
                            'klein' => true,
                        ]) ?>
                    <?php endif; ?>
                    <div class="card-body">
                        <div class="d-flex align-items-start gap-3 mb-3">
                            <span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('websites') ?></span>
                            <div class="min-w-0 flex-grow-1">
                                <a class="sv-site-domain d-block" href="/websites/<?= (int) $website['id'] ?>">
                                    <?= e($website['name']) ?>
                                </a>
                                <span class="small text-secondary d-block text-truncate"><?= e($website['domain']) ?></span>
                                <?php if (($website['parent_domain'] ?? '') !== ''): ?>
                                    <span class="small text-secondary d-block text-truncate">↳ <?= e(t('subdomain.of', ['domain' => (string) $website['parent_domain']])) ?></span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            <?php if (isset($editableMirrors[$website['id']])): ?>
                                <span class="badge text-bg-primary-subtle text-primary-emphasis"><?= e(t('website_sync.editable_mirror')) ?></span>
                            <?php endif; ?>
                            <?php if ((string) $website['status'] === 'suspended'): ?>
                                <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                            <?php else: ?>
                                <span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('website.status_active')) ?></span>
                            <?php endif; ?>

                            <?php if ((bool) $website['ssl_enabled']): ?>
                                <span class="badge text-bg-light border d-inline-flex align-items-center gap-1">
                                    <?= icon('ssl') ?> SSL
                                </span>
                            <?php endif; ?>

                            <?php if ((string) $website['php_version'] !== ''): ?>
                                <span class="badge text-bg-light border">PHP <?= e($website['php_version']) ?></span>
                            <?php endif; ?>

                            <span class="badge text-bg-light border">
                                <?= (int) $website['credential_count'] ?> <?= e(t('nav.credentials')) ?>
                            </span>
                        </div>

                        <?php if ($quotasEnabled && isset($website['disk_bytes'])): ?>
                            <div class="mb-3">
                                <div class="d-flex justify-content-between small text-secondary">
                                    <span><?= e(t('quota.disk')) ?></span>
                                    <span>
                                        <?= e(bytes_text((int) $website['disk_bytes'])) ?>
                                        <?php if ($website['disk_percent'] !== null): ?>
                                            / <?= e(bytes_text((int) $website['disk_limit'])) ?>
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <?php if ($website['disk_percent'] !== null): ?>
                                    <div class="sv-quota mt-1">
                                        <div class="sv-quota-fill<?= $website['disk_percent'] >= 100 ? ' is-over' : ($website['disk_percent'] >= 80 ? ' is-warn' : '') ?>"
                                             style="width: <?= e((string) max(1, (int) round($website['disk_percent']))) ?>%"></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php $angezeigterPfad = SiteIsolation::displayRoot($website); ?>
                        <div class="sv-mono text-secondary text-truncate" title="<?= e($angezeigterPfad) ?>">
                            <?= icon('files', 'me-1') ?><?= e($angezeigterPfad) ?>
                        </div>
                    </div>
                    <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1"
                           href="/websites/<?= (int) $website['id'] ?>">
                            <?= icon('settings') ?><span><?= e(t('websites.manage')) ?></span>
                        </a>
                        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                           href="<?= e(Hosting::websiteUrl($website)) ?>" target="_blank" rel="noopener noreferrer">
                            <?= icon('external') ?><span><?= e(t('websites.open')) ?></span>
                        </a>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($mirrors !== []): ?>
    <section class="mt-4" aria-labelledby="received-mirrors">
        <h2 id="received-mirrors" class="h5 mb-3"><?= e(t('website_sync.mirrors')) ?></h2>
        <div class="row g-3">
            <?php foreach ($mirrors as $mirror): ?>
                <?php $state = $mirrorStates[$mirror['id'] ?? 0] ?? null; ?>
                <div class="col-12 col-md-6 col-xxl-4">
                    <div class="card">
                        <div class="card-body d-flex align-items-start gap-3">
                            <span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('stack') ?></span>
                            <div class="min-w-0">
                                <h3 class="h6 text-break mb-1"><?= e($mirror['domain']) ?></h3>
                                <p class="small mb-1"><?= e(t('website_sync.mirror_archive')) ?> · <?= e(bytes_text($mirror['size'])) ?></p>
                                <p class="small text-secondary mb-0">
                                    <?= e(t('website_sync.mirror_received', ['time' => date('Y-m-d H:i', $mirror['received_at'])])) ?>
                                </p>
                                <?php if (($state['status'] ?? '') === 'repair'): ?>
                                    <p class="small text-danger mt-2 mb-0"><?= e(t('website_sync.mirror_repair')) ?></p>
                                <?php elseif (($state['status'] ?? '') === 'failed'): ?>
                                    <p class="small text-danger mt-2 mb-0"><?= e(t('website_sync.mirror_failed')) ?></p>
                                <?php elseif (($state['status'] ?? '') === 'conflict'): ?>
                                    <p class="small text-warning-emphasis mt-2 mb-0"><?= e(t('website_sync.mirror_conflict')) ?></p>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php if (($state['website_id'] ?? null) !== null): ?>
                            <div class="card-footer bg-transparent">
                                <a class="btn btn-sm btn-outline-primary" href="/websites/<?= (int) $state['website_id'] ?>">
                                    <?= e(t('websites.manage')) ?>
                                </a>
                            </div>
                        <?php elseif (isset($mirror['id'])): ?>
                            <form class="card-footer bg-transparent" method="post" action="/websites/mirrors/<?= (int) $mirror['id'] ?>/sync">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-primary"><?= e(t('website_sync.editable_import')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($canCreate): ?>
<div class="modal fade" id="svNewWebsite" tabindex="-1" aria-labelledby="svNewWebsiteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/websites">
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="svNewWebsiteTitle"><?= e(t('websites.add')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <fieldset class="mb-3">
                    <legend class="form-label fs-6"><?= e(t('cms.starter')) ?></legend>
                    <div class="row row-cols-1 row-cols-sm-3 g-2">
                        <?php $starters = \Sernuvio\Core\CmsCatalog::entries();
                        if (!Auth::isAdmin()) {
                            $starters = array_intersect_key($starters, ['wordpress' => true]);
                        } ?>
                        <?php foreach (['empty' => ['name' => t('cms.empty')]] + $starters as $key => $starter): ?>
                            <div class="col">
                                <input type="radio" class="btn-check" name="starter" id="cms-<?= e($key) ?>"
                                       value="<?= e($key) ?>" <?= $key === 'empty' ? 'checked' : (in_array($key, $cmsAvailable, true) ? '' : 'disabled') ?>>
                                <label class="btn btn-outline-primary w-100 h-100" for="cms-<?= e($key) ?>">
                                    <?= e($starter['name']) ?>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php if (array_diff(array_keys($starters), $cmsAvailable) !== []): ?>
                        <div class="form-text"><?= e(t('cms.unavailable')) ?></div>
                    <?php endif; ?>
                </fieldset>
                <div class="mb-3">
                    <label for="website-name" class="form-label"><?= e(t('websites.name')) ?></label>
                    <input type="text" class="form-control" id="website-name" name="name" required>
                </div>
                <div class="mb-3">
                    <label for="website-domain" class="form-label"><?= e(t('websites.domain')) ?></label>
                    <input type="text" class="form-control" id="website-domain" name="domain"
                           placeholder="example.com" required autocomplete="off"
                           data-sv-docroot-source
                           data-sv-base="<?= e($vhostRoot) ?>" data-sv-suffix="<?= e($docrootSuffix) ?>">
                </div>

                <?php if ($accounts !== []): ?>
                    <div class="mb-3">
                        <label for="website-owner" class="form-label"><?= e(t('website.owner')) ?></label>
                        <select class="form-select" id="website-owner" name="owner_id">
                            <option value="0"><?= e(t('website.owner_none')) ?></option>
                            <?php foreach ($accounts as $konto): ?>
                                <option value="<?= (int) $konto['id'] ?>"><?= e($konto['name']) ?> — <?= e($konto['email']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text"><?= e(t('websites.owner_hint_new')) ?></div>
                    </div>
                <?php endif; ?>

                <?php if (Auth::isAdmin()): ?>
                <div class="mb-3">
                    <span class="form-label d-block mb-1"><?= e(t('websites.document_root')) ?></span>
                    <div class="sv-card px-3 py-2">
                        <code class="sv-mono text-secondary" data-sv-docroot-preview><?= e($vhostRoot) ?>/&lt;domain&gt;<?= $docrootSuffix === '' ? '' : '/' . e($docrootSuffix) ?></code>
                    </div>
                    <div class="form-text"><?= e(t('websites.document_root_derived')) ?></div>
                </div>

                <?php endif; ?>
                <?php if ($cmsAvailable !== []): ?>
                    <fieldset class="border-top pt-3 mb-3" data-sv-cms-account hidden disabled>
                        <legend class="fs-6 fw-semibold mb-1"><?= e(t('cms.account')) ?></legend>
                        <p class="form-text mt-0"><?= e(t('cms.note')) ?></p>
                        <?= \Sernuvio\Core\View::partial('websites/cms-account') ?>
                    </fieldset>
                <?php endif; ?>

                <?php if (Auth::isAdmin() && \Sernuvio\Core\SiteIsolation::available()): ?>
                    <div class="form-check form-switch mb-3">
                        <input type="hidden" name="isolation" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" name="isolation" value="1" id="website-isolation" checked>
                        <label class="form-check-label" for="website-isolation"><?= e(t('websites.isolation_new')) ?></label>
                        <div class="form-text mt-0"><?= e(t('websites.isolation_new_hint')) ?></div>
                    </div>
                <?php endif; ?>
<?php if ($allowCustomDocroot): ?>
                <fieldset data-sv-custom-root>
                    <a class="small" data-bs-toggle="collapse" href="#svCustomRoot" role="button"
                       aria-expanded="false" aria-controls="svCustomRoot"><?= e(t('websites.advanced')) ?></a>
                    <div class="collapse mt-2" id="svCustomRoot">
                        <label for="website-root" class="form-label"><?= e(t('websites.document_root_custom')) ?></label>
                        <input type="text" class="form-control sv-mono" id="website-root" name="document_root"
                               placeholder="<?= e($vhostRoot) ?>/example.com/<?= e($docrootSuffix) ?>">
                        <div class="form-text"><?= e(t('websites.document_root_custom_hint')) ?></div>
                    </div>
                </fieldset>
<?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                <button type="submit" class="btn btn-primary"><?= e(t('websites.add')) ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
