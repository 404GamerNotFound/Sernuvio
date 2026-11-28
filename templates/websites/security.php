<?php
/**
 * Reiter Sicherheit: Empfehlungen aus der Einrichtung dieser Webseite (Core\WebsiteSecurity).
 *
 * @var list<array{level: string, key: string, params: array<string, string>, tab: string}> $security
 * @var array<string, bool> $tabs  welche Reiter der Betrachter öffnen darf
 * @var string $url  Adresse der Webseite im Panel
 */
$farbe = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('security', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('websec.title')) ?></span>
    </div>
    <?php if ($security === []): ?>
        <div class="card-body d-flex align-items-start gap-2">
            <?= icon('ok', 'text-success mt-1') ?>
            <div><?= e(t('websec.all_good')) ?></div>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($security as $punkt): ?>
                <li class="list-group-item d-flex flex-wrap align-items-start gap-3">
                    <span class="badge text-bg-<?= e($farbe[$punkt['level']] ?? 'secondary') ?> mt-1">
                        <?= e(t('websec.level_' . $punkt['level'])) ?>
                    </span>
                    <div class="flex-grow-1" style="min-width: 16rem">
                        <div class="fw-medium"><?= e(t('websec.' . $punkt['key'] . '_title', $punkt['params'])) ?></div>
                        <div class="small text-secondary"><?= e(t('websec.' . $punkt['key'], $punkt['params'])) ?></div>
                    </div>
                    <?php if ($punkt['tab'] !== '' && ($tabs[$punkt['tab']] ?? false)): ?>
                        <a class="btn btn-sm sv-chip" href="<?= e($url . '?tab=' . $punkt['tab'] . '#sv-' . $punkt['tab']) ?>"><?= e(t('websec.fix')) ?></a>
                    <?php elseif ($punkt['key'] === 'owner_no_2fa'): ?>
                        <a class="btn btn-sm sv-chip" href="/account#sv-2fa"><?= e(t('websec.fix')) ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <div class="card-footer bg-transparent small text-secondary"><?= e(t('websec.hint')) ?></div>
</section>
