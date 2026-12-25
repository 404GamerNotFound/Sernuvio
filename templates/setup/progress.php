<?php
declare(strict_types=1);

/** @var array<string, mixed> $report */
$schritte = $report['steps'];
?>
<div data-setup-progress data-next="<?= (int) $report['next'] ?>">
    <h1 class="h4"><?= e(t('setup.progress_title')) ?></h1>
    <p class="text-secondary"><?= e(t('setup.progress_intro')) ?></p>
    <p class="d-flex align-items-center gap-2" role="status">
        <span class="spinner-border spinner-border-sm text-primary flex-shrink-0" aria-hidden="true"></span>
        <span class="fw-medium" data-setup-current><?= e($schritte === [] ? t('setup.progress_begin') : $schritte[array_key_last($schritte)]['title']) ?></span>
    </p>
    <p class="small text-warning-emphasis" data-setup-lost hidden><?= e(t('setup.progress_lost')) ?></p>
    <details class="mt-4" open>
        <summary class="small"><?= e(t('setup.log')) ?></summary>
        <pre class="sv-output sv-setup-log mt-2 mb-0" data-setup-log tabindex="0"><?= e($report['log']) ?></pre>
    </details>
    <noscript><meta http-equiv="refresh" content="10"></noscript>
</div>
