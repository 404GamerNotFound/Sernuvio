<?php
/**
 * Verlauf einer geplanten Aufgabe.
 *
 * @var array<string, mixed> $website
 * @var array<string, mixed> $task
 * @var list<array<string, mixed>> $runs
 * @var string $base   für Webseiten auf einem Hosting-Knoten /websites/{id}/hosting/cron
 * @var string $back   Rückweg zur Webseite
 */
use Sernuvio\Core\CronManager;

$id = (int) $website['id'];
$back ??= '/websites/' . $id . '#sv-cron';
$base ??= '/websites/' . $id . '/cron';

$badge = [
    CronManager::STATUS_OK => ['success', 'cron.status_ok'],
    CronManager::STATUS_FAILED => ['danger', 'cron.status_failed'],
    CronManager::STATUS_TIMEOUT => ['warning', 'cron.status_timeout'],
    CronManager::STATUS_RUNNING => ['info', 'cron.status_running'],
];
$laeuft = (string) ($task['running_since'] ?? '') !== '';
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4"<?= $laeuft ? ' data-sv-poll="5"' : '' ?>>
    <div class="min-w-0">
        <h1 class="h4 mb-1 text-break"><?= e((string) $task['name']) ?></h1>
        <p class="text-secondary mb-0 small">
            <span class="sv-mono"><?= e((string) $task['schedule']) ?></span>
            <?php $inWorten = \Sernuvio\Core\CronExpression::describe((string) $task['schedule']); ?>
            <?php if ($inWorten !== null): ?>· <?= e($inWorten) ?><?php endif; ?>
            · <?= e(t('cron.type_' . (string) $task['type'])) ?>
            · <span class="sv-mono text-break"><?= e((string) $task['target']) ?></span>
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <form method="post" action="<?= e($base) ?>/<?= (int) $task['id'] ?>/run">
            <?= csrf_field() ?>
            <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2" <?= $laeuft ? 'disabled' : '' ?>>
                <?= icon('play') ?><span><?= e(t('cron.run_now')) ?></span>
            </button>
        </form>
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($back) ?>">
            <?= icon('back') ?><span><?= e(t('cron.title')) ?></span>
        </a>
    </div>
</div>

<?php if ($runs === []): ?>
    <div class="card">
        <div class="card-body text-secondary"><?= e(t('cron.no_runs')) ?></div>
    </div>
<?php else: ?>
    <?php foreach ($runs as $run): ?>
        <?php [$tone, $label] = $badge[(string) $run['status']] ?? ['secondary', 'cron.status_never']; ?>
        <div class="card mb-3">
            <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
                <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                <span class="sv-mono small"><?= e((string) $run['started_at']) ?></span>
                <?php if ($run['duration_ms'] !== null): ?>
                    <span class="small text-secondary">
                        <?= e(number_format((int) $run['duration_ms'] / 1000, 1)) ?> s
                    </span>
                <?php endif; ?>
                <?php if ($run['exit_code'] !== null): ?>
                    <span class="small text-secondary">
                        <?= e((string) $task['type'] === 'url' ? 'HTTP ' . (int) $run['exit_code']
                            : t('cron.exit_code', ['code' => (int) $run['exit_code']])) ?>
                    </span>
                <?php endif; ?>
                <span class="small text-secondary ms-auto">
                    <?= e(t('cron.source_' . (string) $run['source'])) ?>
                </span>
            </div>
            <?php if (trim((string) $run['output']) !== ''): ?>
                <div class="card-body">
                    <pre class="sv-output mb-0"><?= e((string) $run['output']) ?></pre>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
