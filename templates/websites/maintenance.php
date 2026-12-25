<?php
/**
 * Wartungsmodus einer Webseite (Core\MaintenanceMode). Eingeschaltet sehen
 * alle Besucher eine 503-Seite — außer den hier gelisteten Adressen. Bedienen
 * dürfen Administratoren und Besitzer mit der Funktion »robots«.
 *
 * @var array{enabled: bool, ips: list<string>} $maintenance
 * @var bool $canEdit
 * @var bool $managed
 * @var string $url
 */
$maintenance ??= ['enabled' => false, 'ips' => []];
$canEdit ??= false;
$managed ??= true;
?>
<section class="card mb-3" id="sv-maintenance">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('pause', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('maintenance.title')) ?></span>
        <span class="badge <?= $maintenance['enabled'] ? 'text-bg-warning' : 'text-bg-secondary' ?> ms-auto">
            <?= e($maintenance['enabled'] ? t('maintenance.active') : t('maintenance.inactive')) ?>
        </span>
    </div>
    <form method="post" action="<?= e($url) ?>/maintenance" class="card-body">
        <?= csrf_field() ?>
        <p class="small text-secondary"><?= e(t('maintenance.intro')) ?></p>
        <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" id="sv-maint-enabled"
                   name="enabled" value="1" <?= $maintenance['enabled'] ? 'checked' : '' ?> <?= $canEdit ? '' : 'disabled' ?>>
            <label class="form-check-label" for="sv-maint-enabled">
                <span class="fw-medium"><?= e(t('maintenance.toggle')) ?></span>
                <span class="d-block small text-secondary"><?= e(t('maintenance.toggle_hint')) ?></span>
            </label>
        </div>
        <label for="sv-maint-ips" class="form-label mt-2"><?= e(t('maintenance.ips')) ?></label>
        <textarea class="form-control form-control-sm sv-mono" id="sv-maint-ips" name="ips" rows="3" spellcheck="false"
                  placeholder="203.0.113.7&#10;198.51.100.0/24" <?= $canEdit ? '' : 'disabled' ?>><?= e(implode("\n", $maintenance['ips'])) ?></textarea>
        <div class="form-text"><?= e(t('maintenance.ips_hint', ['max' => \Sernuvio\Core\MaintenanceMode::MAX_IPS])) ?></div>
        <?php if ($canEdit): ?>
            <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                <span class="small text-secondary"><?= e($managed ? t('maintenance.applies') : t('maintenance.not_managed')) ?></span>
            </div>
        <?php else: ?>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('maintenance.read_only')) ?></p>
        <?php endif; ?>
    </form>
</section>
