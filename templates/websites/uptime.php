<?php
/**
 * Erreichbarkeits-Wächter einer Webseite (Core\UptimeMonitor).
 *
 * @var array<string, mixed> $website
 * @var array<string, mixed> $uptime
 */
$id = (int) $website['id'];
$prozent = static fn (?float $wert): string => $wert === null ? '–' : number_format($wert, $wert >= 99.995 ? 0 : 2, ',', '.') . ' %';
[$ton, $text] = match (true) {
    !$uptime['enabled'] => ['secondary', t('uptime.state_off')],
    $uptime['state'] === 'up' => ['success', t('uptime.state_up')],
    $uptime['state'] === 'down' => ['danger', t('uptime.state_down')],
    default => ['secondary', t('uptime.state_unknown')],
};
?>
<section class="card mb-3" id="sv-uptime">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('activity', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('uptime.title')) ?></span>
        <span class="badge ms-auto text-bg-<?= e($ton) ?>"><?= e($text) ?></span>
    </div>
    <div class="card-body small">
        <p class="text-secondary"><?= e(t('uptime.intro', ['url' => (string) $uptime['url']])) ?></p>
        <?php if ($uptime['enabled'] && $uptime['last_check'] !== ''): ?>
            <div class="row g-2 mb-3 text-center">
                <?php foreach (['day' => 'uptime.last_day', 'week' => 'uptime.last_week', 'month' => 'uptime.last_month'] as $feld => $schluessel): ?>
                    <div class="col">
                        <div class="fw-semibold fs-6"><?= e($prozent($uptime[$feld] ?? null)) ?></div>
                        <div class="text-secondary"><?= e(t($schluessel)) ?></div>
                    </div>
                <?php endforeach; ?>
                <div class="col">
                    <div class="fw-semibold fs-6"><?= ($uptime['avg_ms'] ?? null) === null ? '–' : (int) $uptime['avg_ms'] . ' ms' ?></div>
                    <div class="text-secondary"><?= e(t('uptime.avg_ms')) ?></div>
                </div>
            </div>
            <p class="mb-2">
                <?= e(t('uptime.last_check', ['time' => date('d.m.Y H:i', (int) strtotime($uptime['last_check'] . ' UTC'))])) ?>
                <?php if ($uptime['last_error'] !== ''): ?>
                    — <span class="text-danger"><?= e((string) $uptime['last_error']) ?></span>
                <?php elseif ($uptime['last_status'] > 0): ?>
                    — HTTP <?= (int) $uptime['last_status'] ?>, <?= (int) $uptime['last_ms'] ?> ms
                <?php endif; ?>
            </p>
            <?php if ($uptime['state'] === 'down' && $uptime['down_since'] !== ''): ?>
                <p class="text-danger mb-2"><?= e(t('uptime.down_since', ['time' => date('d.m.Y H:i', (int) strtotime($uptime['down_since'] . ' UTC'))])) ?></p>
            <?php endif; ?>
        <?php elseif ($uptime['enabled']): ?>
            <p class="text-secondary mb-2"><?= e(t('uptime.no_data')) ?></p>
        <?php endif; ?>
        <form method="post" action="/websites/<?= $id ?>/uptime">
            <?= csrf_field() ?>
            <input type="hidden" name="enabled" value="<?= $uptime['enabled'] ? '0' : '1' ?>">
            <button type="submit" class="btn btn-sm sv-chip"><?= e(t($uptime['enabled'] ? 'uptime.disable' : 'uptime.enable')) ?></button>
        </form>
        <div class="form-text"><?= e(t('uptime.hint')) ?></div>
    </div>
</section>
