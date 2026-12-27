<?php
/**
 * Was dieser Server kann. Steht ganz oben, bevor jemand etwas ausfüllt.
 *
 * @var array{level: string, reason: string} $support
 */
use Sernuvio\Core\VmSupport;

if ($support['level'] === VmSupport::FULL) {
    return;
}
$nichts = $support['level'] === VmSupport::NONE;
?>
<div class="alert <?= $nichts ? 'alert-danger' : 'alert-warning' ?> d-flex gap-3" role="alert">
    <?= icon('warn', 'flex-shrink-0 mt-1') ?>
    <div>
        <p class="fw-medium mb-1"><?= e(t($nichts ? 'vms.support_none' : 'vms.support_container')) ?></p>
        <p class="mb-<?= $nichts ? '0' : '1' ?>"><?= e(t('vms.support_' . $support['reason'])) ?></p>
        <?php if (!$nichts): ?><p class="mb-0"><?= e(t('vms.support_container_hint')) ?></p><?php endif; ?>
    </div>
</div>
