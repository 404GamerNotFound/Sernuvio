<?php
/**
 * Warteschlange von Postfix.
 *
 * @var ?array{total: int, senders: array<string, int>, messages: list<array<string, mixed>>} $queue
 * @var string $error
 * @var list<array{name: string, hour: int, day: int, blocked: bool}> $web
 * @var int $webLimit
 */
?>
<div class="mb-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
    <div>
        <h1 class="h4 mb-1"><?= e(t('mail_queue.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('mail_queue.intro')) ?></p>
    </div>
    <?php if ($queue !== null && $queue['total'] > 0): ?>
        <form method="post" action="/mail/queue/flush">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm btn-primary"><?= icon('refresh') ?> <?= e(t('mail_queue.flush')) ?></button>
        </form>
    <?php endif; ?>
</div>

<?php if ($web !== []): ?>
    <section class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('mail_queue.web')) ?></div>
        <ul class="list-group list-group-flush">
            <?php foreach (array_slice($web, 0, 20) as $w): ?>
                <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                    <span class="text-break"><?= e($w['name']) ?></span>
                    <span class="small <?= $w['blocked'] ? 'text-danger' : 'text-secondary' ?>"><?= e(t('mail.sent', ['hour' => (string) $w['hour'], 'day' => (string) $w['day'], 'limit' => $webLimit === 0 ? '∞' : (string) $webLimit])) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="card-body small text-secondary border-top"><?= e(t('mail_queue.web_hint')) ?></div>
    </section>
<?php endif; ?>
<?php if ($queue === null): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
    <?php return; ?>
<?php endif; ?>
<?php if ($queue['total'] === 0): ?>
    <div class="card card-body text-secondary"><?= e(t('mail_queue.empty')) ?></div>
    <?php return; ?>
<?php endif; ?>

<section class="card mb-4">
    <div class="card-header bg-transparent fw-medium"><?= e(t('mail_queue.senders')) ?></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($queue['senders'] as $absender => $zahl): ?>
            <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span class="text-break"><?= e($absender === '' ? t('mail_queue.bounce') : (string) $absender) ?> <span class="badge text-bg-secondary"><?= $zahl ?></span></span>
                <form method="post" action="/mail/queue/delete" data-sv-confirm="<?= e(t('mail_queue.delete_all_confirm', ['count' => (string) $zahl])) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="sender" value="<?= e((string) $absender) ?>">
                    <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('mail_queue.delete_all')) ?></button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<section class="card">
    <div class="card-header bg-transparent fw-medium"><?= e(t('mail_queue.messages', ['shown' => (string) count($queue['messages']), 'total' => (string) $queue['total']])) ?></div>
    <div class="list-group list-group-flush">
        <?php foreach ($queue['messages'] as $m): ?>
            <div class="list-group-item d-flex justify-content-between gap-3">
                <div class="min-w-0 small">
                    <div class="fw-medium text-break"><?= e($m['sender'] === '' ? t('mail_queue.bounce') : $m['sender']) ?></div>
                    <div class="text-secondary"><?= e(date('d.m.Y H:i', $m['time'])) ?> · <?= e(bytes_text($m['size'])) ?> · <span class="sv-mono"><?= e($m['id']) ?></span></div>
                    <?php foreach ($m['recipients'] as $r): ?>
                        <div class="text-break mt-1">→ <?= e($r['address']) ?><?php if ($r['reason'] !== ''): ?><br><span class="text-secondary"><?= e($r['reason']) ?></span><?php endif; ?></div>
                    <?php endforeach; ?>
                    <?php if ($m['count'] > count($m['recipients'])): ?>
                        <div class="text-secondary"><?= e(t('mail_queue.more', ['count' => (string) ($m['count'] - count($m['recipients']))])) ?></div>
                    <?php endif; ?>
                </div>
                <form method="post" action="/mail/queue/delete" class="flex-shrink-0">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= e($m['id']) ?>">
                    <button type="submit" class="btn btn-sm sv-chip" title="<?= e(t('common.delete')) ?>" aria-label="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
</section>
