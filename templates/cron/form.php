<?php
/**
 * Formular für eine geplante Aufgabe, für neue und vorhandene.
 *
 * @var array<string, mixed> $website
 * @var ?array<string, mixed> $task  null = neue Aufgabe
 * @var string $action
 * @var bool $onlyUrl                nur Adressen (Webseiten auf einem Hosting-Knoten)
 */
use Sernuvio\Core\SiteIsolation;

$uid = 'cr' . bin2hex(random_bytes(3));
$onlyUrl ??= false;
$type = $onlyUrl ? 'url' : ($task === null ? 'script' : (string) $task['type']);
$target = $task === null ? '' : (string) $task['target'];

$vorlagen = [
    ['*/15 * * * *', t('cron.preset_quarter')],
    ['0 * * * *', t('cron.preset_hourly')],
    ['0 3 * * *', t('cron.preset_daily')],
    ['0 4 * * 1', t('cron.preset_weekly')],
    ['0 5 1 * *', t('cron.preset_monthly')],
];
?>
<form method="post" action="<?= e($action) ?>" class="row g-3" data-sv-switch="type">
    <?= csrf_field() ?>

    <div class="col-12 col-lg-5">
        <label class="form-label" for="<?= $uid ?>-name"><?= e(t('cron.name')) ?></label>
        <input type="text" class="form-control" id="<?= $uid ?>-name" name="name" required maxlength="80"
               value="<?= e($task === null ? '' : (string) $task['name']) ?>"
               placeholder="<?= e(t('cron.name_placeholder')) ?>">
    </div>

    <div class="col-12 col-lg-3">
        <label class="form-label" for="<?= $uid ?>-type"><?= e(t('cron.type')) ?></label>
        <select class="form-select" id="<?= $uid ?>-type" name="type">
            <?php if (!$onlyUrl): ?>
            <option value="script"<?= $type === 'script' ? ' selected' : '' ?>><?= e(t('cron.type_script')) ?></option>
            <?php endif; ?>
            <option value="url"<?= $type === 'url' ? ' selected' : '' ?>><?= e(t('cron.type_url')) ?></option>
        </select>
    </div>

    <div class="col-12 col-lg-4 d-flex align-items-end">
        <div class="form-check form-switch mb-2">
            <input class="form-check-input" type="checkbox" role="switch" value="1"
                   id="<?= $uid ?>-enabled" name="enabled"
                   <?= $task === null || (int) $task['enabled'] === 1 ? 'checked' : '' ?>>
            <label class="form-check-label" for="<?= $uid ?>-enabled"><?= e(t('cron.enabled')) ?></label>
        </div>
    </div>

    <!-- PHP-Skript -->
    <?php if (!$onlyUrl): ?>
    <div class="col-12" data-sv-case="type:script">
        <div class="row g-3">
            <div class="col-12 col-lg-7">
                <label class="form-label" for="<?= $uid ?>-script"><?= e(t('cron.script')) ?></label>
                <input type="text" class="form-control sv-mono" id="<?= $uid ?>-script" name="target"
                       spellcheck="false" autocapitalize="off" autocomplete="off"
                       value="<?= e($type === 'script' ? $target : '') ?>"
                       placeholder="cron/taeglich.php">
                <div class="form-text"><?= e(t('cron.script_hint',
                    ['dir' => SiteIsolation::displayRoot($website)])) ?></div>
            </div>
            <div class="col-12 col-lg-5">
                <label class="form-label" for="<?= $uid ?>-arguments"><?= e(t('cron.arguments')) ?></label>
                <input type="text" class="form-control sv-mono" id="<?= $uid ?>-arguments" name="arguments"
                       spellcheck="false" autocapitalize="off" autocomplete="off"
                       value="<?= e($task === null ? '' : (string) $task['arguments']) ?>"
                       placeholder="schedule:run --quiet">
                <div class="form-text"><?= e(t('cron.arguments_hint')) ?></div>
            </div>
        </div>
    </div>

    <?php endif; ?>

    <!-- Adresse -->
    <div class="col-12" data-sv-case="type:url">
        <label class="form-label" for="<?= $uid ?>-url"><?= e(t('cron.url')) ?></label>
        <input type="text" class="form-control sv-mono" id="<?= $uid ?>-url" name="target"
               spellcheck="false" autocapitalize="off" autocomplete="off"
               value="<?= e($type === 'url' ? $target : '') ?>"
               placeholder="/cron.php?key=…">
        <div class="form-text"><?= e(t('cron.url_hint', ['domain' => (string) $website['domain']])) ?></div>
    </div>

    <div class="col-12">
        <label class="form-label" for="<?= $uid ?>-schedule"><?= e(t('cron.schedule')) ?></label>
        <div class="input-group">
            <input type="text" class="form-control sv-mono" id="<?= $uid ?>-schedule" name="schedule" required
                   spellcheck="false" autocapitalize="off" autocomplete="off"
                   value="<?= e($task === null ? '0 3 * * *' : (string) $task['schedule']) ?>"
                   placeholder="0 3 * * *"
                   data-sv-describe="/cron/describe" data-sv-describe-target="#<?= $uid ?>-describe">
            <button class="btn sv-chip dropdown-toggle" type="button" data-bs-toggle="dropdown"
                    aria-expanded="false"><?= e(t('cron.presets')) ?></button>
            <ul class="dropdown-menu dropdown-menu-end">
                <?php foreach ($vorlagen as [$ausdruck, $label]): ?>
                    <li>
                        <button type="button" class="dropdown-item d-flex justify-content-between gap-3"
                                data-sv-fill="#<?= $uid ?>-schedule" data-sv-fill-value="<?= e($ausdruck) ?>">
                            <span><?= e($label) ?></span>
                            <code class="sv-mono small text-secondary"><?= e($ausdruck) ?></code>
                        </button>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="form-text">
            <?= e(t('cron.schedule_hint')) ?>
            <span class="d-block sv-mono mt-1"><?= e(t('cron.schedule_fields')) ?></span>
            <?php $inWorten = \Sernuvio\Core\CronExpression::describe($task === null ? '0 3 * * *' : (string) $task['schedule']); ?>
            <span class="d-block mt-1" id="<?= $uid ?>-describe"><?= e($inWorten ?? '') ?></span>
        </div>
    </div>

    <div class="col-12">
        <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2">
            <?= icon($task === null ? 'add' : 'check') ?>
            <span><?= e($task === null ? t('cron.add') : t('common.save')) ?></span>
        </button>
    </div>
</form>
