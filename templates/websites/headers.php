<?php
/**
 * Sicherheits-Header einer Webseite (Core\SecurityHeaders).
 *
 * @var array<string, mixed> $website
 * @var array{preset: string, hsts: bool} $headers
 */
use Sernuvio\Core\SecurityHeaders;

$id = (int) $website['id'];
$https = (bool) $website['ssl_enabled'];
$vorschau = SecurityHeaders::lines($headers['preset'], $headers['hsts'], $https);
?>
<section class="card mb-3" id="sv-headers">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('shield', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('headers.title')) ?></span>
        <span class="badge ms-auto text-bg-<?= $headers['preset'] === 'off' ? 'secondary' : 'success-subtle text-success-emphasis' ?>">
            <?= e(t('headers.preset_' . $headers['preset'])) ?></span>
    </div>
    <form class="card-body small" method="post" action="/websites/<?= $id ?>/headers">
        <?= csrf_field() ?>
        <p class="text-secondary"><?= e(t('headers.intro')) ?></p>
        <?php foreach (SecurityHeaders::PRESETS as $preset): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="preset" value="<?= e($preset) ?>" id="sv-hdr-<?= e($preset) ?>"
                       <?= $headers['preset'] === $preset ? 'checked' : '' ?>>
                <label class="form-check-label" for="sv-hdr-<?= e($preset) ?>">
                    <span class="fw-medium"><?= e(t('headers.preset_' . $preset)) ?></span>
                    <span class="text-secondary">— <?= e(t('headers.preset_' . $preset . '_hint')) ?></span>
                </label>
            </div>
        <?php endforeach; ?>
        <div class="form-check form-switch mt-2">
            <input class="form-check-input" type="checkbox" role="switch" name="hsts" value="1" id="sv-hdr-hsts"
                   <?= $headers['hsts'] ? 'checked' : '' ?> <?= $https ? '' : 'disabled' ?>>
            <label class="form-check-label" for="sv-hdr-hsts"><?= e(t('headers.hsts')) ?></label>
        </div>
        <div class="form-text mb-2"><?= e(t($https ? 'headers.hsts_hint' : 'headers.hsts_needs_https')) ?></div>
        <?php if ($vorschau !== []): ?>
            <pre class="sv-job-log small mb-2"><?php foreach ($vorschau as $kopf): ?><?= e($kopf[0] . ': ' . $kopf[1]) . "\n" ?><?php endforeach; ?></pre>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary btn-sm"><?= e(t('headers.save')) ?></button>
        <div class="form-text"><?= e(t('headers.app_hint')) ?></div>
    </form>
</section>
