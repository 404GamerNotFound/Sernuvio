<?php
/**
 * Zustellprotokoll: Was wurde aus einer Mail?
 *
 * @var string $query
 * @var ?list<array{time: string, from: string, to: string, state: string, reason: string}> $entries
 * @var string $error
 */
$farbe = ['sent' => 'success', 'deferred' => 'warning', 'bounced' => 'danger', 'rejected' => 'danger'];
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('mail_log.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('mail_log.intro')) ?></p>
</div>
<form method="get" action="/mail/log" class="d-flex gap-2 mb-3" style="max-width: 36rem">
    <input type="search" class="form-control" name="q" value="<?= e($query) ?>" maxlength="200" aria-label="<?= e(t('mail_log.search')) ?>" placeholder="<?= e(t('mail_log.search')) ?>">
    <button type="submit" class="btn btn-primary"><?= e(t('mail_log.show')) ?></button>
</form>
<?php if ($entries === null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif ($entries === []): ?>
    <div class="card card-body text-secondary"><?= e(t('mail_log.empty')) ?></div>
<?php else: ?>
    <ul class="list-group">
        <?php foreach ($entries as $m): ?>
            <li class="list-group-item d-flex flex-column flex-md-row gap-2 gap-md-3 align-items-start">
                <div class="flex-shrink-0" style="min-width: 8rem">
                    <span class="badge text-bg-<?= $farbe[$m['state']] ?? 'secondary' ?>"><?= e(t('mail_log.state_' . $m['state'])) ?></span>
                    <div class="small text-secondary mt-1"><?= e($m['time']) ?></div>
                </div>
                <div class="text-break">
                    <div><?= e($m['from'] === '' ? t('mail_queue.bounce') : $m['from']) ?> → <?= e($m['to']) ?></div>
                    <?php if ($m['reason'] !== ''): ?><div class="small text-secondary"><?= e($m['reason']) ?></div><?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
