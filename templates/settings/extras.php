<?php
/**
 * Hosting-Erweiterungen: Vorschau ohne DNS, Seiten-Cache.
 *
 * @var array{domain: string, cert: string, key: string} $preview
 * @var bool $cacheReady
 * @var string $webserver
 * @var array{fetched: int, records: int, entries: int, error: string, running: bool, configured: bool} $vulndb
 */
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('extras.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('extras.intro')) ?></p>
</div>

<div class="row g-4">
    <div class="col-12 col-xl-7">
        <section class="card mb-4" id="sv-extras-preview">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('link', 'text-secondary') ?><span class="fw-medium"><?= e(t('extras.preview_title')) ?></span>
                <?php if ($preview['domain'] !== ''): ?>
                    <span class="badge text-bg-success-subtle text-success-emphasis ms-auto"><?= e($preview['cert'] !== '' ? 'https' : 'http') ?></span>
                <?php endif; ?>
            </div>
            <form class="card-body" method="post" action="/settings/system/extras/preview">
                <?= csrf_field() ?>
                <p class="small text-secondary"><?= e(t('extras.preview_intro')) ?></p>
                <label class="form-label" for="sv-preview-domain"><?= e(t('extras.preview_domain')) ?></label>
                <input type="text" class="form-control sv-mono mb-1" id="sv-preview-domain" name="domain"
                       value="<?= e($preview['domain']) ?>" placeholder="preview.manage.example.de" autocomplete="off" spellcheck="false">
                <div class="form-text mb-3"><?= e(t('extras.preview_domain_hint')) ?></div>
                <div class="row g-2 mb-1">
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-preview-cert"><?= e(t('extras.preview_cert')) ?></label>
                        <input type="text" class="form-control form-control-sm sv-mono" id="sv-preview-cert" name="cert"
                               value="<?= e($preview['cert']) ?>" placeholder="/etc/letsencrypt/live/preview.example.de/fullchain.pem">
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-preview-key"><?= e(t('extras.preview_key')) ?></label>
                        <input type="text" class="form-control form-control-sm sv-mono" id="sv-preview-key" name="key"
                               value="<?= e($preview['key']) ?>" placeholder="/etc/letsencrypt/live/preview.example.de/privkey.pem">
                    </div>
                </div>
                <div class="form-text mb-3"><?= e(t('extras.preview_cert_hint')) ?></div>
                <button type="submit" class="btn btn-primary btn-sm"><?= e(t('extras.preview_save')) ?></button>
            </form>
        </section>
    </div>
    <div class="col-12 col-xl-5">
        <section class="card mb-4" id="sv-extras-vulndb"<?= $vulndb['running'] ? ' data-sv-poll="10"' : '' ?>>
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('security', 'text-secondary') ?><span class="fw-medium"><?= e(t('vulndb.title')) ?></span>
                <span class="badge ms-auto text-bg-<?= $vulndb['configured'] ? 'success-subtle text-success-emphasis' : 'secondary' ?>"><?= e(t($vulndb['configured'] ? 'extras.ready' : 'extras.not_ready')) ?></span>
            </div>
            <form class="card-body small" method="post" action="/settings/system/extras/vulndb">
                <?= csrf_field() ?>
                <p class="text-secondary mb-2"><?= e(t('vulndb.intro')) ?></p>
                <label class="form-label" for="sv-vulndb-key"><?= e(t('vulndb.api_key')) ?></label>
                <input type="password" class="form-control form-control-sm sv-mono mb-1" id="sv-vulndb-key" name="api_key"
                       autocomplete="off" placeholder="<?= e($vulndb['configured'] ? t('vulndb.key_kept') : '') ?>">
                <div class="form-text mb-2"><?= e(t('vulndb.key_hint')) ?></div>
                <?php if ($vulndb['running']): ?>
                    <p class="mb-2"><?= e(t('vulndb.running')) ?></p>
                <?php elseif ($vulndb['fetched'] > 0): ?>
                    <p class="mb-2"><?= e(t('vulndb.state', ['date' => date('d.m.Y H:i', $vulndb['fetched']),
                        'records' => (string) $vulndb['records'], 'entries' => (string) $vulndb['entries']])) ?></p>
                <?php endif; ?>
                <?php if ($vulndb['error'] !== ''): ?>
                    <p class="text-danger mb-2"><?= e($vulndb['error']) ?></p>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t($vulndb['configured'] ? 'vulndb.save_refresh' : 'vulndb.save')) ?></button>
                    <?php if ($vulndb['configured']): ?>
                        <button type="submit" class="btn btn-sm sv-chip" name="remove" value="1"><?= e(t('vulndb.remove')) ?></button>
                    <?php endif; ?>
                </div>
            </form>
        </section>
        <section class="card mb-4">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('activity', 'text-secondary') ?><span class="fw-medium"><?= e(t('extras.cache_title')) ?></span>
                <span class="badge ms-auto text-bg-<?= $cacheReady ? 'success-subtle text-success-emphasis' : 'secondary' ?>"><?= e(t($cacheReady ? 'extras.ready' : 'extras.not_ready')) ?></span>
            </div>
            <div class="card-body small">
                <p class="text-secondary mb-2"><?= e(t('extras.cache_intro')) ?></p>
                <?php if (!$cacheReady): ?>
                    <p class="mb-0"><?= e(t($webserver === 'nginx' ? 'extras.cache_missing' : 'extras.cache_apache')) ?></p>
                <?php endif; ?>
            </div>
        </section>
    </div>
</div>
