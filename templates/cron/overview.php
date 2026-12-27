<?php
/**
 * Alle geplanten Aufgaben an einer Stelle.
 *
 * @var list<array<string, mixed>> $tasks
 * @var bool $enabled
 */
use Sernuvio\Core\CronExpression;

$badge = [
    'ok' => ['success', 'cron.status_ok'],
    'failed' => ['danger', 'cron.status_failed'],
    'timeout' => ['warning', 'cron.status_timeout'],
    'running' => ['info', 'cron.status_running'],
];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('cron.overview_title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('cron.overview_subtitle')) ?></p>
    </div>
</div>

<?php if (!$enabled): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('flash.cron_off')) ?></div>
<?php elseif ($tasks === []): ?>
    <div class="card">
        <div class="sv-empty">
            <?= icon('cron', 'mb-2') ?>
            <p class="mb-0"><?= e(t('cron.overview_empty')) ?></p>
        </div>
    </div>
<?php else: ?>
    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('cron.overview_task')) ?></th>
                        <th scope="col"><?= e(t('cron.overview_website')) ?></th>
                        <th scope="col"><?= e(t('cron.overview_schedule')) ?></th>
                        <th scope="col"><?= e(t('cron.overview_state')) ?></th>
                        <th scope="col"><?= e(t('cron.overview_last')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($tasks as $task): ?>
                    <?php
                    $id = (int) $task['website_id'];
                    $inWorten = CronExpression::describe((string) $task['schedule']);
                    $status = (string) $task['last_status'];
                    ?>
                    <tr>
                        <td>
                            <a class="text-decoration-none" href="/websites/<?= $id ?>?tab=cron"><?= e($task['name']) ?></a>
                        </td>
                        <td>
                            <a class="text-decoration-none" href="/websites/<?= $id ?>"><?= e($task['website_name']) ?></a>
                            <div class="small text-secondary"><?= e($task['website_domain']) ?></div>
                        </td>
                        <td>
                            <?php if ($inWorten !== null): ?>
                                <?= e($inWorten) ?>
                            <?php else: ?>
                                <span class="sv-mono small"><?= e($task['schedule']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int) $task['enabled'] === 1): ?>
                                <span class="badge text-bg-success"><?= e(t('cron.overview_active')) ?></span>
                            <?php else: ?>
                                <span class="badge text-bg-secondary"><?= e(t('cron.overview_paused')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($status === '' || !isset($badge[$status])): ?>
                                <span class="small text-secondary"><?= e(t('cron.status_never')) ?></span>
                            <?php else: ?>
                                <span class="badge text-bg-<?= e($badge[$status][0]) ?>"><?= e(t($badge[$status][1])) ?></span>
                            <?php endif; ?>
                            <?php if (!empty($task['last_run_at'])): ?>
                                <div class="small text-secondary"><?= e((string) $task['last_run_at']) ?></div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>
