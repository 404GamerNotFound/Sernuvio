<?php
/**
 * @var array<string, mixed> $user
 * @var string $password
 * @var bool $isNew
 * @var string $host
 * @var int $port
 * @var list<string> $grants
 */
$dsn ??= sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, (string) $user['database_name']);
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('db.connection_info')) ?></h1>
        <p class="text-secondary mb-0 sv-mono"><?= e($user['database_name']) ?></p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($back ?? '/websites/' . (int) $user['website_id']) ?>">
        <?= icon('back') ?><span><?= e(t('websites.manage')) ?></span>
    </a>
</div>

<div class="alert alert-<?= $isNew ? 'success' : 'warning' ?> d-flex align-items-start gap-2" role="alert">
    <?= icon($isNew ? 'ok' : 'warn', 'mt-1 flex-shrink-0') ?>
    <div><?= e($isNew ? t('db.password_changed') : t('credentials.reveal_warning')) ?></div>
</div>

<div class="card mb-3">
    <div class="card-body">
        <?php
        $rows = [
            ['label' => t('db.server'), 'value' => $host],
            ['label' => t('credentials.port'), 'value' => (string) $port],
            ['label' => t('db.name'), 'value' => (string) $user['database_name']],
            ['label' => t('db.user'), 'value' => (string) $user['username']],
            ['label' => t('credentials.password'), 'value' => $password],
            ['label' => 'DSN', 'value' => $dsn],
        ];
        ?>
        <?php foreach ($rows as $index => $row): ?>
            <div class="row align-items-center g-2 py-2<?= $index === count($rows) - 1 ? '' : ' border-bottom' ?>">
                <div class="col-12 col-sm-3 text-secondary small"><?= e($row['label']) ?></div>
                <div class="col-12 col-sm-7"><code class="sv-mono user-select-all"><?= e($row['value']) ?></code></div>
                <div class="col-12 col-sm-2 text-sm-end">
                    <button type="button" class="btn btn-sm sv-chip"
                            data-sv-copy="<?= e($row['value']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($grants !== []): ?>
<div class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('shield', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('db.grants')) ?></span>
    </div>
    <div class="card-body">
        <p class="small text-secondary"><?= e(t('db.grants_hint')) ?></p>
        <pre class="sv-output mb-0"><?= e(implode("\n", $grants)) ?></pre>
    </div>
</div>
<?php endif; ?>
