<?php
/**
 * Sicherheitsprüfung über den Server und alle Webseiten (Core\SecurityAudit),
 * als Ampel: rot = etwas Wichtiges ist offen, gelb = Empfehlungen, grün = nichts.
 *
 * @var array{server: list<array<string, mixed>>, sites: list<array<string, mixed>>, counts: array<string, int>} $audit
 */
$farbe = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
$ampel = ['red' => 'danger', 'yellow' => 'warning', 'green' => 'success'];
$zaehler = $audit['counts'];
$serverAmpel = \Sernuvio\Core\SecurityAudit::light($audit['server']);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('secaudit.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('secaudit.intro')) ?></p>
    </div>
    <a class="btn sv-chip" href="/security-audit"><?= icon('refresh') ?><span class="ms-1"><?= e(t('secaudit.refresh')) ?></span></a>
</div>

<div class="row g-3 mb-3">
    <?php foreach (['red', 'yellow', 'green'] as $licht): ?>
        <div class="col-4">
            <div class="card h-100"><div class="card-body d-flex align-items-center gap-3">
                <span class="sv-light sv-light-<?= $licht ?> bg-<?= $ampel[$licht] ?>" aria-hidden="true"></span>
                <div>
                    <div class="h3 mb-0"><?= (int) $zaehler[$licht] ?></div>
                    <div class="small text-secondary"><?= e(t('secaudit.sites_' . $licht)) ?></div>
                </div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <span class="sv-light bg-<?= $ampel[$serverAmpel] ?>" aria-hidden="true"></span>
        <span class="fw-medium"><?= e(t('secaudit.server')) ?></span>
        <span class="visually-hidden"><?= e(t('secaudit.light_' . $serverAmpel)) ?></span>
    </div>
    <?php if ($audit['server'] === []): ?>
        <div class="card-body d-flex gap-2"><?= icon('ok', 'text-success mt-1') ?><div><?= e(t('secaudit.server_ok')) ?></div></div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($audit['server'] as $punkt): ?>
                <li class="list-group-item d-flex flex-wrap align-items-start gap-3">
                    <span class="badge text-bg-<?= e($farbe[$punkt['level']]) ?> mt-1"><?= e(t('websec.level_' . $punkt['level'])) ?></span>
                    <div class="flex-grow-1" style="min-width: 16rem">
                        <div class="fw-medium"><?= e(t('secaudit.server_' . $punkt['key'] . '_title', $punkt['params'])) ?></div>
                        <div class="small text-secondary"><?= e(t('secaudit.server_' . $punkt['key'], $punkt['params'])) ?></div>
                    </div>
                    <?php if ($punkt['url'] !== ''): ?>
                        <a class="btn btn-sm sv-chip" href="<?= e($punkt['url']) ?>"><?= e(t('websec.fix')) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-header bg-transparent fw-medium"><?= e(t('secaudit.sites')) ?></div>
    <?php if ($audit['sites'] === []): ?>
        <div class="sv-empty"><p class="mb-0"><?= e(t('secaudit.no_sites')) ?></p></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead><tr>
                    <th style="width:2.5rem"><span class="visually-hidden"><?= e(t('secaudit.light')) ?></span></th>
                    <th><?= e(t('wordpress.site')) ?></th>
                    <th><?= e(t('secaudit.findings')) ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ($audit['sites'] as $zeile): $w = $zeile['website']; ?>
                        <tr>
                            <td><span class="sv-light bg-<?= $ampel[$zeile['light']] ?>" title="<?= e(t('secaudit.light_' . $zeile['light'])) ?>"></span>
                                <span class="visually-hidden"><?= e(t('secaudit.light_' . $zeile['light'])) ?></span></td>
                            <td>
                                <a href="/websites/<?= (int) $w['id'] ?>" class="text-decoration-none"><?= e((string) $w['name']) ?></a>
                                <div class="small text-secondary"><?= e((string) $w['domain']) ?></div>
                            </td>
                            <td>
                                <?php if ($zeile['items'] === []): ?>
                                    <span class="small text-success-emphasis"><?= e(t('secaudit.site_ok')) ?></span>
                                <?php else: ?>
                                    <div class="d-flex flex-wrap gap-1">
                                        <?php foreach ($zeile['items'] as $punkt): ?>
                                            <a class="badge text-decoration-none text-bg-<?= e($farbe[$punkt['level']]) ?>" href="<?= e($punkt['url']) ?>">
                                                <?= e(t($punkt['key'], $punkt['params'])) ?></a>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
