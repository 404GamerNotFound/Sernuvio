<?php
/**
 * Terminal einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $account
 */
use Sernuvio\Core\View;
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('terminal.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= (int) $website['id'] ?>">
        <?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span>
    </a>
</div>

<section class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('ssh', 'text-secondary') ?>
        <span class="fw-medium sv-mono"><?= e($account) ?></span>
    </div>
    <div class="card-body">
        <?= View::partial('partials/terminal', [
            'openUrl' => '/websites/' . (int) $website['id'] . '/terminal/open',
            'hint' => t('terminal.jail_hint'),
            'ready' => $ready,
            'notReady' => t('terminal.not_installed'),
        ]) ?>
    </div>
</section>
