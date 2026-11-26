<?php
/** @var list<array{type: string, message: string}> $messages */
$styles = [
    'success' => ['success', 'ok'],
    'error' => ['danger', 'warn'],
    'info' => ['info', 'info'],
    'output' => ['secondary', 'info'],
];
?>
<?php foreach ($messages as $message): ?>
    <?php [$variant, $symbol] = $styles[$message['type']] ?? $styles['info']; ?>
    <?php if ($message['type'] === 'output'): ?>
        <div class="alert alert-secondary" role="alert">
            <div class="small text-secondary mb-1"><?= e(t('common.output')) ?></div>
            <pre class="mb-0 small sv-output"><?= e($message['message']) ?></pre>
        </div>
    <?php else: ?>
        <div class="alert alert-<?= e($variant) ?> alert-dismissible d-flex align-items-start gap-2" role="alert">
            <?= icon($symbol, 'mt-1 flex-shrink-0') ?>
            <div><?= e($message['message']) ?></div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="<?= e(t('common.close')) ?>"></button>
        </div>
    <?php endif; ?>
<?php endforeach; ?>
