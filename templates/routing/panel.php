<?php
/**
 * Weiterleitungen und Hotlink-Schutz einer Webseite. Nur für Administratoren.
 *
 * @var array<string, mixed> $website
 * @var array{managed: bool, redirects: list<array<string, mixed>>, hotlink: array{enabled: bool, hosts: string}, limit: int} $routing
 */
$id = (int) $website['id'];
// Für Webseiten auf einem Hosting-Knoten /websites/{id}/hosting/routing (HostedRulesController)
$base ??= '/websites/' . $id . '/routing';
$codes = [301, 302, 307, 308];
?>
<div class="card mb-3" id="sv-routing">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('stack', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('routing.title')) ?></span>
            <span class="badge text-bg-secondary"><?= count($routing['redirects']) ?></span>
        </span>
        <span class="small text-secondary"><?= e(t('routing.hint')) ?></span>
    </div>

    <div class="card-body">
        <?php if (!$routing['managed']): ?>
            <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                <?= icon('info', 'mt-1 flex-shrink-0') ?>
                <div><?= e(t('routing.unmanaged_hint')) ?></div>
            </div>
        <?php endif; ?>

        <h3 class="h6"><?= e(t('routing.redirects_title')) ?></h3>

        <?php if ($routing['redirects'] === []): ?>
            <p class="text-secondary"><?= e(t('routing.empty')) ?></p>
        <?php else: ?>
            <div class="table-responsive mb-3">
                <table class="table table-sm align-middle">
                    <thead>
                        <tr>
                            <th><?= e(t('routing.path')) ?></th>
                            <th><?= e(t('routing.target')) ?></th>
                            <th><?= e(t('routing.code')) ?></th>
                            <th class="text-end"><?= e(t('common.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($routing['redirects'] as $zeile): ?>
                            <tr>
                                <td class="sv-mono"><?= e((string) $zeile['source_path']) ?></td>
                                <td class="sv-mono text-break"><?= e((string) $zeile['target_url']) ?></td>
                                <td><span class="badge text-bg-light border"><?= (int) $zeile['status_code'] ?></span></td>
                                <td class="text-end">
                                    <form method="post" action="<?= e($base . '/redirects/' . (int) $zeile['id'] . '/delete') ?>"
                                          data-sv-confirm="<?= e(t('routing.remove_confirm')) ?>">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-2">
                                            <?= icon('delete') ?><?= e(t('routing.remove')) ?>
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= e($base . '/redirects') ?>" class="row g-2 align-items-end mb-4">
            <?= csrf_field() ?>
            <div class="col-12 col-md-3">
                <label class="form-label" for="sv-redirect-path"><?= e(t('routing.path')) ?></label>
                <input type="text" class="form-control sv-mono" id="sv-redirect-path" name="source_path"
                       placeholder="<?= e(t('routing.path_placeholder')) ?>" maxlength="200" required>
                <div class="form-text"><?= e(t('routing.path_hint')) ?></div>
            </div>
            <div class="col-12 col-md-5">
                <label class="form-label" for="sv-redirect-target"><?= e(t('routing.target')) ?></label>
                <input type="url" class="form-control sv-mono" id="sv-redirect-target" name="target_url"
                       placeholder="<?= e(t('routing.target_placeholder')) ?>" maxlength="500" required>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="sv-redirect-code"><?= e(t('routing.code')) ?></label>
                <select class="form-select" id="sv-redirect-code" name="status_code">
                    <?php foreach ($codes as $code): ?>
                        <option value="<?= $code ?>"<?= $code === 301 ? ' selected' : '' ?>><?= $code ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md-2">
                <button type="submit" class="btn sv-chip w-100 d-inline-flex align-items-center justify-content-center gap-2">
                    <?= icon('add') ?><?= e(t('routing.add')) ?>
                </button>
            </div>
        </form>

        <h3 class="h6"><?= e(t('routing.hotlink_title')) ?></h3>
        <form method="post" action="<?= e($base . '/hotlink') ?>" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <div class="col-12">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch" id="sv-hotlink-enabled"
                           name="enabled" value="1"<?= $routing['hotlink']['enabled'] ? ' checked' : '' ?>>
                    <label class="form-check-label" for="sv-hotlink-enabled"><?= e(t('routing.hotlink_enabled')) ?></label>
                </div>
            </div>
            <div class="col-12 col-md-8">
                <label class="form-label" for="sv-hotlink-hosts"><?= e(t('routing.hotlink_hosts')) ?></label>
                <textarea class="form-control sv-mono" id="sv-hotlink-hosts" name="allowed_hosts" rows="2"
                          placeholder="<?= e(t('routing.hosts_placeholder')) ?>"><?= e($routing['hotlink']['hosts']) ?></textarea>
                <div class="form-text"><?= e(t('routing.hotlink_hint')) ?></div>
            </div>
            <div class="col-12 col-md-4">
                <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('check') ?><?= e(t('common.save')) ?>
                </button>
            </div>
        </form>

        <h3 class="h6 mt-4"><?= e(t('routing.error_pages_title')) ?></h3>
        <p class="small text-secondary"><?= e(t('routing.error_pages_hint')) ?></p>
        <?php foreach ($routing['errorPages'] as $code => $html): ?>
            <div class="border rounded p-3 mb-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                    <span class="fw-medium"><?= e(t('routing.error_page_for', ['code' => $code])) ?></span>
                    <?php if ($html !== null): ?>
                        <form method="post" action="<?= e($base . '/error-pages/' . $code . '/delete') ?>"
                              data-sv-confirm="<?= e(t('routing.error_remove_confirm')) ?>">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-sm sv-chip text-danger d-inline-flex align-items-center gap-2">
                                <?= icon('delete') ?><?= e(t('routing.remove')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= e($base . '/error-pages/' . $code) ?>">
                    <?= csrf_field() ?>
                    <label class="form-label visually-hidden" for="sv-error-<?= $code ?>"><?= e(t('routing.error_page_for', ['code' => $code])) ?></label>
                    <textarea class="form-control sv-mono mb-2" id="sv-error-<?= $code ?>" name="html" rows="6"
                              maxlength="<?= (int) \Sernuvio\Core\ErrorPageManager::MAX_BYTES ?>"
                              placeholder="<?= e(t('routing.error_page_placeholder')) ?>"><?= e((string) ($html ?? '')) ?></textarea>
                    <div class="form-text mb-2"><?= e(t('routing.error_page_hint')) ?></div>
                    <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2">
                        <?= icon('check') ?><?= e(t('common.save')) ?>
                    </button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
</div>
    </div>
</div>
