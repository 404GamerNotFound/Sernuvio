<?php
/**
 * Geplante Aufgaben einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var list<array<string, mixed>> $tasks     je Aufgabe ergänzt: next, problem, runs
 * @var bool $schedulerAlive
 * @var ?string $lastBeat
 * @var string $crontabLine
 * @var string $timezone
 * @var bool $busy
 * @var string $base     Ziel der Formulare; für Webseiten auf einem Hosting-Knoten
 *                       /websites/{id}/hosting/cron (HostedCronController)
 * @var bool $onlyUrl    nur Adressen anbieten (isolierte Webseiten, also alle auf Knoten)
 */
use Sernuvio\Core\CronManager;
use Sernuvio\Core\View;

$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/cron';
$onlyUrl ??= false;

$badge = [
    CronManager::STATUS_OK => ['success', 'cron.status_ok'],
    CronManager::STATUS_FAILED => ['danger', 'cron.status_failed'],
    CronManager::STATUS_TIMEOUT => ['warning', 'cron.status_timeout'],
    CronManager::STATUS_RUNNING => ['info', 'cron.status_running'],
];
?>
<?php if (!$schedulerAlive): ?>
    <div class="alert alert-warning" role="alert">
        <div class="d-flex align-items-start gap-2">
            <?= icon('warn', 'mt-1 flex-shrink-0') ?>
            <div class="min-w-0">
                <div class="fw-medium"><?= e(t('cron.scheduler_missing')) ?></div>
                <div class="small"><?= e(t('cron.scheduler_missing_hint')) ?></div>
                <div class="d-flex align-items-start gap-2 mt-2">
                    <pre class="sv-output flex-grow-1 mb-0"><?= e($crontabLine) ?></pre>
                    <button type="button" class="btn btn-sm sv-chip flex-shrink-0"
                            data-sv-copy="<?= e($crontabLine) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                </div>
                <?php if ($lastBeat !== null): ?>
                    <div class="small text-secondary mt-2"><?= e(t('cron.last_beat', ['time' => $lastBeat])) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-3"<?= $busy ? ' data-sv-poll="5"' : '' ?>>
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('cron', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('cron.title')) ?></span>
            <span class="badge text-bg-secondary"><?= count($tasks) ?></span>
        </span>
        <span class="small text-secondary d-flex align-items-center gap-2">
            <?php if ($schedulerAlive): ?>
                <span class="d-inline-flex align-items-center gap-1">
                    <?= icon('ok', 'text-success') ?><?= e(t('cron.scheduler_ok')) ?>
                </span>
            <?php endif; ?>
            <span><?= e(t('cron.timezone', ['zone' => $timezone])) ?></span>
        </span>
    </div>

    <?php if ($tasks === []): ?>
        <div class="card-body">
            <p class="text-secondary mb-0"><?= e(t('cron.empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($tasks as $task): ?>
                <?php
                $taskId = (int) $task['id'];
                $an = (int) $task['enabled'] === 1;
                $laeuft = (string) ($task['running_since'] ?? '') !== '';
                $status = $laeuft ? CronManager::STATUS_RUNNING : (string) $task['last_status'];
                [$tone, $label] = $badge[$status] ?? ['secondary', 'cron.status_never'];
                ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="fw-medium"><?= e((string) $task['name']) ?></span>

                        <span class="badge text-bg-light-subtle border text-body-secondary">
                            <?= e(t('cron.type_' . (string) $task['type'])) ?>
                        </span>

                        <?php if (!$an): ?>
                            <span class="badge text-bg-secondary"><?= e(t('cron.paused')) ?></span>
                        <?php elseif ($status !== ''): ?>
                            <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                        <?php endif; ?>

                        <?php if (($task['problem'] ?? '') !== ''): ?>
                            <span class="badge text-bg-danger-subtle text-danger-emphasis"
                                  title="<?= e((string) $task['problem']) ?>"><?= e(t('cron.broken')) ?></span>
                        <?php endif; ?>

                        <span class="ms-auto d-flex flex-wrap gap-1">
                            <form method="post" action="<?= e($base) ?>/<?= $taskId ?>/run">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                        <?= $laeuft ? 'disabled' : '' ?> title="<?= e(t('cron.run_now')) ?>">
                                    <?= icon('play') ?><span class="d-none d-md-inline"><?= e(t('cron.run_now')) ?></span>
                                </button>
                            </form>

                            <form method="post" action="<?= e($base) ?>/<?= $taskId ?>/toggle">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                        title="<?= e($an ? t('cron.pause') : t('cron.resume')) ?>">
                                    <?= icon($an ? 'pause' : 'play') ?>
                                    <span class="d-none d-lg-inline"><?= e($an ? t('cron.pause') : t('cron.resume')) ?></span>
                                </button>
                            </form>

                            <button type="button" class="btn btn-sm sv-chip" data-bs-toggle="collapse"
                                    data-bs-target="#sv-cron-edit-<?= $taskId ?>" title="<?= e(t('common.edit')) ?>">
                                <?= icon('edit') ?>
                            </button>

                            <a class="btn btn-sm sv-chip" href="<?= e($base) ?>/<?= $taskId ?>/runs"
                               title="<?= e(t('cron.history')) ?>"><?= icon('clock') ?></a>

                            <form method="post" action="<?= e($base) ?>/<?= $taskId ?>/delete"
                                  data-sv-confirm="<?= e(t('cron.delete_confirm')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip text-danger" title="<?= e(t('common.delete')) ?>">
                                    <?= icon('delete') ?>
                                </button>
                            </form>
                        </span>
                    </div>

                    <div class="small text-secondary mt-1 d-flex flex-wrap gap-3">
                        <span class="sv-mono text-break"><?= e((string) $task['target']) ?><?php
                            if ((string) $task['type'] === 'script' && (string) $task['arguments'] !== ''):
                                ?> <?= e((string) $task['arguments']) ?><?php endif; ?></span>
                        <span class="sv-mono"><?= e((string) $task['schedule']) ?></span>
                        <?php $inWorten = \Sernuvio\Core\CronExpression::describe((string) $task['schedule']); ?>
                        <?php if ($inWorten !== null): ?><span><?= e($inWorten) ?></span><?php endif; ?>
                        <?php if ($an && ($task['next'] ?? null) !== null): ?>
                            <span><?= e(t('cron.next', ['time' => (string) $task['next']])) ?></span>
                        <?php endif; ?>
                        <?php if ((string) $task['last_run_at'] !== ''): ?>
                            <span><?= e(t('cron.last', [
                                'time' => (string) $task['last_run_at'],
                                'duration' => number_format((int) $task['last_duration_ms'] / 1000, 1),
                            ])) ?></span>
                        <?php endif; ?>
                    </div>

                    <?php if (($task['problem'] ?? '') !== ''): ?>
                        <div class="small text-danger-emphasis mt-1"><?= e((string) $task['problem']) ?></div>
                    <?php endif; ?>

                    <?php if (($task['runs'] ?? []) !== []): ?>
                        <div class="mt-2">
                            <?php foreach ($task['runs'] as $run): ?>
                                <?php [$rTone] = $badge[(string) $run['status']] ?? ['secondary', '']; ?>
                                <span class="badge text-bg-<?= e($rTone) ?> me-1" title="<?= e((string) $run['started_at']) ?>">
                                    <?= e(substr((string) $run['started_at'], 5, 11)) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="collapse mt-3" id="sv-cron-edit-<?= $taskId ?>">
                        <div class="border rounded p-3">
                            <?= View::partial('cron/form', [
                                'website' => $website,
                                'task' => $task,
                                'action' => $base . '/' . $taskId,
                                'onlyUrl' => $onlyUrl,
                            ]) ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<div class="card">
    <div class="card-header bg-transparent">
        <button type="button" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2"
                data-bs-toggle="collapse" data-bs-target="#sv-cron-new">
            <?= icon('add') ?><span><?= e(t('cron.add')) ?></span>
        </button>
    </div>
    <div class="collapse<?= $tasks === [] ? ' show' : '' ?>" id="sv-cron-new">
        <div class="card-body">
            <?= View::partial('cron/form', [
                'website' => $website,
                'task' => null,
                'action' => $base,
                'onlyUrl' => $onlyUrl,
            ]) ?>
        </div>
    </div>
</div>
