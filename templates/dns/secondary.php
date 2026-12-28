<?php
/** Weitere Nameserver. @var list<array{name: string, ip: string, state?: string}> $weitere @var bool $weitergabe @var string $ipv4 */
use Sernuvio\Core\Auth;

if (!Auth::isAdmin() && $weitere === []) {
    return;
}
$farbe = ['ok' => 'success', 'behind' => 'warning', 'missing' => 'danger', 'unknown' => 'secondary'];
?>
<div class="card mb-4">
    <div class="card-header"><?= e(t('dns2.title')) ?></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($weitere as $w): ?>
            <li class="list-group-item d-flex flex-wrap align-items-center gap-2">
                <span class="min-w-0 me-auto"><span class="text-break"><?= e($w['name']) ?></span><span class="d-block small text-secondary sv-mono"><?= e($w['ip']) ?></span></span>
                <?php if (isset($w['state'])): ?><span class="badge text-bg-<?= e($farbe[$w['state']]) ?>"><?= e(t('dns2.state_' . $w['state'])) ?></span><?php endif; ?>
                <?php if (Auth::isAdmin()): ?>
                    <form method="post" action="/dns/secondary" data-sv-confirm="<?= e(t('dns2.remove_confirm', ['name' => $w['name']])) ?>"><?= csrf_field() ?>
                        <input type="hidden" name="remove" value="<?= e($w['name']) ?>"><button type="submit" class="btn btn-sm btn-outline-danger" aria-label="<?= e(t('common.delete')) ?>"><?= icon('delete') ?></button></form>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <?php if (Auth::isAdmin()): ?>
        <div class="card-body">
            <p class="small text-secondary"><?= e(t('dns2.hint')) ?></p>
            <?php if (!$weitergabe): ?><div class="alert alert-warning small"><?= e(t('dns2.repair_first')) ?></div><?php endif; ?>
            <form method="post" action="/dns/secondary" class="d-grid gap-2"><?= csrf_field() ?>
                <input class="form-control" name="name" required maxlength="190" placeholder="ns2.example.com" aria-label="<?= e(t('dns2.name')) ?>">
                <input class="form-control sv-mono" name="ip" required maxlength="45" placeholder="203.0.113.7" aria-label="<?= e(t('dns2.ip')) ?>">
                <button type="submit" class="btn btn-primary"><?= e(t('dns2.add')) ?></button>
            </form>
            <details class="mt-3"><summary class="small"><?= e(t('dns2.setup_title')) ?></summary>
                <p class="small mt-2 mb-2"><?= e(t('dns2.setup_text')) ?></p>
                <code class="d-block text-break small">sudo bash dns-secondary.sh --primary=<?= e($ipv4 !== '' ? $ipv4 : '203.0.113.1') ?> --name=ns2.example.com</code>
            </details>
        </div>
    <?php endif; ?>
</div>
