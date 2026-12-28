<?php
declare(strict_types=1);

/**
 * Systemprüfung auf einem schon eingerichteten Server.
 *
 * @var list<array{id: string, label: string, state: string, detail: string, hint: string}>|null $checks null: läuft noch
 * @var string $panelUrl
 * @var string $csrf
 */
use Sernuvio\Core\SystemCheck;

$offen = array_filter($checks ?? [], static fn (array $p): bool => $p['state'] !== SystemCheck::OK);
$fehlt = array_filter($offen, static fn (array $p): bool => $p['state'] === SystemCheck::FAIL);
$gut = array_filter($checks ?? [], static fn (array $p): bool => $p['state'] === SystemCheck::OK);
usort($offen, static fn (array $a, array $b): int => ($a['state'] === SystemCheck::FAIL ? 0 : 1) <=> ($b['state'] === SystemCheck::FAIL ? 0 : 1));
?>
<?php if ($checks === null): ?>
    <h1 class="h4"><?= e(t('setup.health_title')) ?></h1>
    <p class="d-flex align-items-center gap-2 mb-0" role="status" data-setup-reload>
        <span class="spinner-border spinner-border-sm text-primary flex-shrink-0" aria-hidden="true"></span>
        <span><?= e(t('setup.health_running')) ?></span>
    </p>
    <noscript><meta http-equiv="refresh" content="3"></noscript>
<?php else: ?>
    <h1 class="h4"><?= e($checks === [] ? t('setup.health_failed') : ($fehlt !== [] ? t('setup.health_bad') : ($offen !== [] ? t('setup.health_warn') : t('setup.health_good')))) ?></h1>
    <p class="text-secondary"><?= e(t($checks === [] ? 'setup.health_failed_hint' : ($offen === [] ? 'setup.health_good_hint' : 'setup.health_hint'))) ?></p>
    <?php foreach ($offen as $punkt): ?>
        <div class="d-flex align-items-start gap-3 py-3 border-bottom">
            <?php $rot = $punkt['state'] === SystemCheck::FAIL; ?>
            <span class="badge text-bg-<?= $rot ? 'danger' : 'warning' ?> flex-shrink-0"><?= e(t($rot ? 'settings.state_fail' : 'settings.state_warn')) ?></span>
            <div class="min-w-0">
                <div class="fw-medium"><?= e($punkt['label']) ?></div>
                <div class="small text-secondary text-break"><?= e($punkt['detail']) ?></div>
                <?php if ($punkt['hint'] !== ''): ?><div class="small mt-1 text-break"><?= e($punkt['hint']) ?></div><?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <?php if ($gut !== []): ?>
        <details class="mt-3"<?= $offen === [] ? ' open' : '' ?>>
            <summary class="small"><?= e(t('setup.health_ok_count', ['count' => count($gut)])) ?></summary>
            <dl class="sv-setup-list small">
                <?php foreach ($gut as $punkt): ?><div><dt><?= e($punkt['label']) ?></dt><dd><?= e($punkt['detail']) ?></dd></div><?php endforeach; ?>
            </dl>
        </details>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2 mt-4">
        <form method="post" action="/repair">
            <input type="hidden" name="_token" value="<?= e($csrf) ?>">
            <button class="btn <?= $offen === [] ? 'sv-chip' : 'btn-primary' ?>" type="submit"><?= e(t('setup.health_repair')) ?></button>
        </form>
        <form method="post" action="/step">
            <input type="hidden" name="_token" value="<?= e($csrf) ?>">
            <input type="hidden" name="step" value="check">
            <button class="btn sv-chip" type="submit"><?= e(t('setup.health_change')) ?></button>
        </form>
        <?php foreach (['/check' => 'setup.health_again', '/finish' => 'setup.health_finish'] as $ziel => $text): ?>
            <form method="post" action="<?= e($ziel) ?>">
                <input type="hidden" name="_token" value="<?= e($csrf) ?>">
                <button class="btn <?= $offen === [] && $ziel === '/finish' ? 'btn-primary' : 'sv-chip' ?>" type="submit"><?= e(t($text)) ?></button>
            </form>
        <?php endforeach; ?>
    </div>
    <p class="small text-secondary mt-3 mb-0"><?= e(t('setup.health_repair_hint')) ?></p>
<?php endif; ?>
