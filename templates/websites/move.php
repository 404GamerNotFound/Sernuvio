<?php
/** @var array<string, mixed> $site @var array<int, string> $targets @var ?array<string, mixed> $state @var string $current */
$url = '/websites/' . (int) $site['id'];
$status = $state['status'] ?? '';
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('move.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('move.current', ['domain' => (string) $site['domain'], 'server' => $current])) ?></p>
</div>
<?php if ($status === 'running'): ?>
    <section class="card card-body" data-sv-poll="5" role="status">
        <div class="d-flex align-items-center gap-2 fw-medium"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span><?= e(t('move.step_' . $state['step'])) ?></div>
        <p class="text-secondary mb-0 mt-2"><?= e(t('move.running_hint')) ?></p>
    </section>
<?php elseif ($status === 'done'): ?>
    <section class="card card-body">
        <h2 class="h5"><?= e(t('move.done')) ?></h2>
        <ul class="mb-3">
            <li><?= e(($state['address'] ?? '') !== '' ? t('move.todo_dns_ip', ['ip' => (string) $state['address']]) : t('move.todo_dns')) ?></li>
            <li><?= e(t('move.todo_ssl')) ?></li>
            <li><?= e(t('move.todo_rest')) ?></li>
            <?php foreach ($state['notes'] as $n): ?><li><?= e((string) $n) ?></li><?php endforeach; ?>
        </ul>
        <p class="text-secondary"><?= e(t('move.old_hint')) ?></p>
        <form method="post" action="<?= e($url) ?>/move/clean" data-sv-confirm="<?= e(t('move.clean_confirm')) ?>">
            <?= csrf_field() ?><button type="submit" class="btn btn-outline-danger"><?= e(t('move.clean')) ?></button>
        </form>
    </section>
<?php else: ?>
    <?php if ($status === 'failed'): ?>
        <div class="alert alert-danger" role="alert"><strong><?= e(t('move.failed')) ?></strong><br><?= nl2br(e((string) $state['message'])) ?></div>
    <?php endif; ?>
    <?php if ($targets === []): ?>
        <div class="card card-body text-secondary"><?= e(t('move.no_target')) ?></div>
    <?php else: ?>
        <form method="post" action="<?= e($url) ?>/move" class="card card-body" style="max-width: 44rem">
            <?= csrf_field() ?>
            <p><?= e(t('move.intro')) ?></p>
            <label class="form-label" for="move-target"><?= e(t('move.target')) ?></label>
            <select class="form-select mb-3" id="move-target" name="target">
                <?php foreach ($targets as $id => $name): ?><option value="<?= $id ?>"><?= e($name) ?></option><?php endforeach; ?>
            </select>
            <p class="small text-secondary"><?= e(t('move.not_included')) ?></p>
            <div><button type="submit" class="btn btn-primary"><?= e(t('move.start')) ?></button></div>
        </form>
    <?php endif; ?>
<?php endif; ?>
