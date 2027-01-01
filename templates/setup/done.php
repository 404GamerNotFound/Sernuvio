<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $report
 * @var array<string, mixed> $a
 * @var string $panelUrl
 * @var string $fingerprint
 * @var string $csrf
 * @var bool $installed
 */
$abbruch = $report['code'] !== 0;
$knopf = static function (string $ziel, string $text, string $art) use ($csrf): void { ?>
    <form method="post" action="<?= e($ziel) ?>">
        <input type="hidden" name="_token" value="<?= e($csrf) ?>">
        <button class="btn <?= e($art) ?>" type="submit"><?= e(t($text)) ?></button>
    </form>
<?php };
?>
<h1 class="h4"><?= e(t($abbruch ? 'setup.failed_title' : ($report['errors'] === [] ? 'setup.done_title' : 'setup.done_problems_title'))) ?></h1>
<p class="text-secondary"><?= e(t($abbruch ? 'setup.failed_intro' : 'setup.done_intro')) ?></p>

<?php if ($report['errors'] !== []): ?>
    <div class="alert alert-warning">
        <h2 class="h6"><?= e(t('setup.problems')) ?></h2>
        <ul class="small mb-0 ps-3">
            <?php foreach (array_slice($report['errors'], 0, 12) as $zeile): ?><li class="text-break"><?= e($zeile) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if (!$abbruch): ?>
    <dl class="sv-setup-list">
        <div><dt><?= e(t('setup.panel_address')) ?></dt><dd><a href="<?= e($panelUrl) ?>" target="_blank" rel="noopener"><?= e($panelUrl) ?></a></dd></div>
        <?php if ($a['admin_email'] !== ''): ?>
            <div><dt><?= e(t('setup.sign_in_as')) ?></dt><dd><?= e($a['admin_email'] . (($a['admin_username'] ?? '') === '' ? '' : ' / ' . $a['admin_username'])) ?></dd></div>
        <?php endif; ?>
        <?php if ($a['game_panel']): ?>
            <div><dt><?= e(t('setup.game_panel')) ?></dt><dd><?= e(t('setup.game_login')) ?></dd></div>
        <?php endif; ?>
    </dl>
    <?php if ($fingerprint !== ''): ?>
        <p class="small text-secondary"><?= e(t('setup.fingerprint_hint')) ?><br><span class="sv-mono text-break"><?= e($fingerprint) ?></span></p>
    <?php endif; ?>
    <?php if ($a['mail'] || $a['dns']): ?>
        <p class="small d-flex gap-2"><?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><span><?= e(t('setup.done_mail')) ?></span></p>
    <?php endif; ?>
<?php endif; ?>

<div class="d-flex flex-wrap gap-2 mt-4">
    <?php $knopf('/finish', 'setup.finish', $abbruch ? 'sv-chip' : 'btn-primary'); ?>
    <?php if ($installed) { $knopf('/check', 'setup.health_run', 'sv-chip'); } ?>
    <?php if ($abbruch || $report['errors'] !== []) { $knopf('/again', 'setup.again', $abbruch ? 'btn-primary' : 'sv-chip'); } ?>
</div>
<details class="mt-4"<?= $abbruch ? ' open' : '' ?>>
    <summary class="small"><?= e(t('setup.log')) ?></summary>
    <pre class="sv-output sv-setup-log mt-2 mb-0" tabindex="0"><?= e($report['log']) ?></pre>
</details>
