<?php
/** @var string $liste leer: Link ungültig @var string $adresse @var string $ziel @var bool $fertig */
?>
<div class="card">
    <div class="card-body p-4 text-center">
        <h1 class="h4 mb-3"><?= e(t('mail_list.leave_title')) ?></h1>
        <?php if ($liste === ''): ?>
            <p class="mb-0"><?= e(t('mail_list.leave_invalid')) ?></p>
        <?php elseif ($fertig): ?>
            <p class="mb-0"><?= e(t('mail_list.leave_done', ['address' => $adresse, 'list' => $liste])) ?></p>
        <?php else: ?>
            <p><?= e(t('mail_list.leave_ask', ['address' => $adresse, 'list' => $liste])) ?></p>
            <form method="post" action="<?= e($ziel) ?>"><button type="submit" class="btn btn-primary"><?= e(t('mail_list.leave_button')) ?></button></form>
        <?php endif; ?>
    </div>
</div>
