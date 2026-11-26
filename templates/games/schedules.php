<?php
$taskLabels = ['power' => t('games.schedule_power'), 'backup' => t('games.backups'), 'command' => t('games.command')];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.schedules')) ?></h2></div>
    <?php if ($data['schedules'] === []): ?>
        <p class="card-body text-secondary mb-0"><?= e(t('games.schedules_empty')) ?></p>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($data['schedules'] as $schedule): ?>
                <div class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-3 py-3">
                    <div>
                        <div class="fw-semibold"><?= e($schedule['name']) ?></div>
                        <small class="text-secondary"><?= e(!empty($schedule['is_active']) ? t('games.schedule_active') : t('games.schedule_paused')) ?></small>
                        <code class="ms-1"><?= e(implode(' ', array_map(static fn (string $key) => $schedule['cron'][$key] ?? '*', ['minute', 'hour', 'day_of_month', 'month', 'day_of_week']))) ?></code>
                        <?php foreach ($schedule['relationships']['tasks']['data'] ?? [] as $task): ?>
                            <div class="small text-secondary"><?= e($taskLabels[$task['attributes']['action']] ?? $task['attributes']['action']) ?> · <?= e($task['attributes']['payload'] ?? '') ?></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <form method="post" action="<?= e($base) ?>/schedule" class="d-flex gap-2">
                            <?= csrf_field() ?>
                            <input type="hidden" name="schedule" value="<?= (int) $schedule['id'] ?>">
                            <button class="btn btn-sm sv-chip" name="action" value="<?= !empty($schedule['is_active']) ? 'pause' : 'resume' ?>"><?= e(!empty($schedule['is_active']) ? t('games.pause') : t('games.resume')) ?></button>
                            <button class="btn btn-sm sv-chip" name="action" value="execute"><?= e(t('games.run_now')) ?></button>
                        </form>
                        <form method="post" action="<?= e($base) ?>/schedule" data-sv-confirm="<?= e(t('games.confirm_schedule_delete')) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="schedule" value="<?= (int) $schedule['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger" name="action" value="delete"><?= e(t('games.delete')) ?></button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<form method="post" action="<?= e($base) ?>/schedule" class="card">
    <?= csrf_field() ?>
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.schedule_create')) ?></h2></div>
    <div class="card-body row g-3">
        <div class="col-md-6">
            <label class="form-label" for="game-schedule-name"><?= e(t('games.server_name')) ?></label>
            <input class="form-control" id="game-schedule-name" name="name" maxlength="60" required>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="game-schedule-cron"><?= e(t('games.schedule_cron')) ?></label>
            <input class="form-control font-monospace" id="game-schedule-cron" name="cron" maxlength="120" placeholder="0 5 * * *" required>
            <div class="form-text"><?= e(t('games.schedule_cron_hint')) ?></div>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="game-schedule-task"><?= e(t('games.actions')) ?></label>
            <select class="form-select" id="game-schedule-task" name="task">
                <option value="restart"><?= e(t('games.restart')) ?></option>
                <option value="backup"><?= e(t('games.backup_create')) ?></option>
                <option value="command"><?= e(t('games.command')) ?></option>
            </select>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="game-schedule-command"><?= e(t('games.schedule_command')) ?></label>
            <input class="form-control font-monospace" id="game-schedule-command" name="command" maxlength="1024">
        </div>
        <div class="col-12">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="game-schedule-online" name="only_online" value="1" checked>
                <label class="form-check-label" for="game-schedule-online"><?= e(t('games.schedule_online')) ?></label>
            </div>
        </div>
        <div class="col-12"><button class="btn btn-primary" name="action" value="create"><?= e(t('games.schedule_create')) ?></button></div>
    </div>
</form>
