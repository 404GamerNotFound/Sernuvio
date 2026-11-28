<?php
/**
 * Reiter PHP, für Administratoren: welche PHP-Version die Webseite nutzt und ob sie
 * einen eigenen FPM-Pool hat. Bei isolierten Webseiten legt die Isolation beides fest.
 *
 * @var array<string, mixed> $website
 * @var array<string, bool> $phpVersions  Version => installiert
 * @var bool $phpVersionInstalled
 * @var string $effectivePhp  die tatsächlich genutzte Version, wenn keine gesetzt ist
 * @var bool $isolated
 */
$id = (int) $website['id'];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('php', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('website.php_runtime')) ?></span>
    </div>
    <div class="card-body">
        <form method="post" action="/websites/<?= $id ?>/php-runtime" class="row g-3">
            <?= csrf_field() ?>
            <div class="col-12 col-md-6">
                <label for="php_version" class="form-label"><?= e(t('website.php_version')) ?></label>
                <select class="form-select<?= $phpVersionInstalled ? '' : ' is-invalid' ?>"
                        id="php_version" name="php_version" <?= $isolated ? 'disabled' : '' ?>>
                    <option value=""<?= (string) $website['php_version'] === '' ? ' selected' : '' ?>>
                        <?= e(t('common.not_set')) ?><?= $effectivePhp !== '' ? ' — ' . e(t('tile.php_effective', ['version' => $effectivePhp])) : '' ?>
                    </option>
                    <?php foreach ($phpVersions as $version => $isInstalled): ?>
                        <option value="<?= e((string) $version) ?>"<?= (string) $website['php_version'] === (string) $version ? ' selected' : '' ?>>
                            PHP <?= e((string) $version) ?><?= $isInstalled ? '' : ' — ' . e(t('settings.not_installed')) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text">
                    <?= e(t('website.php_version_hint')) ?>
                    <a href="/settings/php"><?= e(t('website.php_manage_link')) ?></a>
                </div>
            </div>
            <div class="col-12 col-md-6 d-flex align-items-center">
                <div class="form-check form-switch mt-md-4">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="fpm_pool" name="fpm_pool" value="1"
                           <?= (int) ($website['fpm_pool'] ?? 0) === 1 ? 'checked' : '' ?>
                           <?= $isolated ? 'disabled' : '' ?>>
                    <label class="form-check-label" for="fpm_pool"><?= e(t('fpm.label')) ?></label>
                    <div class="form-text ms-1"><?= e(t('fpm.hint')) ?></div>
                </div>
            </div>
            <?php if ($isolated): ?>
                <div class="col-12 small text-secondary"><?= e(t('isolation.fixed_settings')) ?></div>
            <?php else: ?>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                </div>
            <?php endif; ?>
        </form>
    </div>
</section>
