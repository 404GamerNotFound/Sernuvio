<?php
/**
 * @var array{enabled: bool, smtp_host: string, smtp_port: int, smtp_encryption: string, smtp_user: string,
 *     password_set: bool, from_address: string, to_address: string, cpu_percent: int,
 *     memory_percent: int, disk_percent: int, notify_failed_tasks: bool, webhook_url: string} $settings
 */
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('notifications.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('notifications.subtitle')) ?></p>
    </div>
</div>

<form method="post" action="/settings/system/notifications" class="card mb-4">
    <?= csrf_field() ?>
    <div class="card-body">
        <div class="form-check form-switch mb-4">
            <input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1"
                   <?= $settings['enabled'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="enabled"><?= e(t('notifications.enabled')) ?></label>
        </div>

        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('notifications.smtp_heading')) ?></h2>
        <div class="row g-3 mb-4">
            <div class="col-md-8">
                <label class="form-label" for="smtp_host"><?= e(t('notifications.smtp_host')) ?></label>
                <input class="form-control" id="smtp_host" name="smtp_host" value="<?= e($settings['smtp_host']) ?>"
                       placeholder="smtp.example.com" autocomplete="off">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="smtp_port"><?= e(t('notifications.smtp_port')) ?></label>
                <input class="form-control" id="smtp_port" name="smtp_port" type="number" min="1" max="65535"
                       value="<?= (int) $settings['smtp_port'] ?>">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="smtp_encryption"><?= e(t('notifications.smtp_encryption')) ?></label>
                <select class="form-select" id="smtp_encryption" name="smtp_encryption">
                    <?php foreach (['starttls' => 'notifications.enc_starttls', 'ssl' => 'notifications.enc_ssl',
                        'none' => 'notifications.enc_none'] as $wert => $schluessel): ?>
                        <option value="<?= e($wert) ?>" <?= $settings['smtp_encryption'] === $wert ? 'selected' : '' ?>>
                            <?= e(t($schluessel)) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="smtp_user"><?= e(t('notifications.smtp_user')) ?></label>
                <input class="form-control" id="smtp_user" name="smtp_user" value="<?= e($settings['smtp_user']) ?>"
                       autocomplete="off">
            </div>
            <div class="col-md-6">
                <label class="form-label" for="smtp_password"><?= e(t('notifications.smtp_password')) ?></label>
                <input class="form-control" id="smtp_password" name="smtp_password" type="password"
                       autocomplete="new-password"
                       placeholder="<?= e($settings['password_set'] ? t('notifications.password_keep') : '') ?>">
                <div class="form-text"><?= e(t('notifications.password_hint')) ?></div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="from_address"><?= e(t('notifications.from_address')) ?></label>
                <input class="form-control" id="from_address" name="from_address" type="email"
                       value="<?= e($settings['from_address']) ?>">
            </div>
            <div class="col-12">
                <label class="form-label" for="to_address"><?= e(t('notifications.to_address')) ?></label>
                <input class="form-control" id="to_address" name="to_address" type="email"
                       value="<?= e($settings['to_address']) ?>">
            </div>
        </div>

        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('notifications.webhook_heading')) ?></h2>
        <div class="mb-4">
            <label class="form-label" for="webhook_url"><?= e(t('notifications.webhook_url')) ?></label>
            <input class="form-control sv-mono" id="webhook_url" name="webhook_url" type="url"
                   value="<?= e($settings['webhook_url']) ?>" placeholder="https://hooks.example.com/" autocomplete="off">
            <div class="form-text"><?= e(t('notifications.webhook_hint')) ?></div>
        </div>

        <h2 class="h6 text-uppercase text-secondary mb-3"><?= e(t('notifications.thresholds_heading')) ?></h2>
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <label class="form-label" for="cpu_percent"><?= e(t('notifications.cpu')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="cpu_percent" name="cpu_percent" type="number" min="1" max="100"
                           value="<?= (int) $settings['cpu_percent'] ?>">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="memory_percent"><?= e(t('notifications.memory')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="memory_percent" name="memory_percent" type="number" min="1" max="100"
                           value="<?= (int) $settings['memory_percent'] ?>">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label" for="disk_percent"><?= e(t('notifications.disk')) ?></label>
                <div class="input-group">
                    <input class="form-control" id="disk_percent" name="disk_percent" type="number" min="1" max="100"
                           value="<?= (int) $settings['disk_percent'] ?>">
                    <span class="input-group-text">%</span>
                </div>
            </div>
        </div>
        <p class="small text-secondary mb-4"><?= e(t('notifications.thresholds_hint')) ?></p>

        <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" id="notify_failed_tasks" name="notify_failed_tasks" value="1"
                   <?= $settings['notify_failed_tasks'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="notify_failed_tasks"><?= e(t('notifications.failed_tasks')) ?></label>
        </div>
    </div>
    <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"><?= e(t('notifications.save')) ?></button>
    </div>
</form>

<form method="post" action="/settings/system/notifications/test" class="card">
    <?= csrf_field() ?>
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
        <p class="mb-0 text-secondary"><?= e(t('notifications.test_hint')) ?></p>
        <button class="btn sv-chip" type="submit"><?= e(t('notifications.test')) ?></button>
    </div>
</form>
