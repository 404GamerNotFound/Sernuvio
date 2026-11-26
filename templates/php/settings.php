<?php
/**
 * PHP-Einstellungen einer Webseite.
 *
 * @var array<string, mixed> $website
 * @var array<string, string> $values   gesetzte Werte, Name => Wert
 * @var array<string, array<string, mixed>> $allowed
 * @var string $file        Pfad der .user.ini
 * @var bool $fileExists
 * @var ?string $iniValues  was PHP im Webserver gerade meldet, oder null
 */
$id = (int) $website['id'];

$beschreibung = [
    'memory_limit' => t('php_settings.memory_limit'),
    'upload_max_filesize' => t('php_settings.upload_max_filesize'),
    'post_max_size' => t('php_settings.post_max_size'),
    'max_execution_time' => t('php_settings.max_execution_time'),
    'max_input_time' => t('php_settings.max_input_time'),
    'max_input_vars' => t('php_settings.max_input_vars'),
    'display_errors' => t('php_settings.display_errors'),
    'date.timezone' => t('php_settings.date_timezone'),
];
?>
<div class="card mt-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('php', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('php_settings.title')) ?></span>
            <?php if ($values !== []): ?>
                <span class="badge text-bg-secondary"><?= count($values) ?></span>
            <?php endif; ?>
        </span>
        <?php if ($values !== []): ?>
            <form method="post" action="/websites/<?= $id ?>/php/reset"
                  data-sv-confirm="<?= e(t('php_settings.reset_confirm')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('refresh') ?><?= e(t('php_settings.reset')) ?>
                </button>
            </form>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="post" action="/websites/<?= $id ?>/php" class="row g-3">
            <?= csrf_field() ?>
            <?php foreach ($allowed as $name => $regel): ?>
                <?php
                $feld = str_replace('.', '_', $name);
                $wert = $values[$name] ?? '';
                ?>
                <div class="col-12 col-md-6 col-xl-3">
                    <label class="form-label" for="sv-php-<?= e($feld) ?>">
                        <code class="sv-mono"><?= e($name) ?></code>
                    </label>

                    <?php if ($regel['type'] === 'bool'): ?>
                        <select class="form-select" id="sv-php-<?= e($feld) ?>" name="<?= e($feld) ?>">
                            <option value=""<?= $wert === '' ? ' selected' : '' ?>>
                                <?= e(t('php_settings.server_default', ['value' => (string) $regel['default']])) ?>
                            </option>
                            <option value="On"<?= $wert === 'On' ? ' selected' : '' ?>>On</option>
                            <option value="Off"<?= $wert === 'Off' ? ' selected' : '' ?>>Off</option>
                        </select>
                    <?php else: ?>
                        <input type="text" class="form-control sv-mono" id="sv-php-<?= e($feld) ?>"
                               name="<?= e($feld) ?>" value="<?= e($wert) ?>"
                               placeholder="<?= e((string) $regel['default']) ?>">
                    <?php endif; ?>

                    <div class="form-text"><?= e($beschreibung[$name] ?? '') ?></div>
                </div>
            <?php endforeach; ?>

            <div class="col-12 d-flex flex-wrap align-items-center gap-3">
                <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                <span class="small text-secondary"><?= e(t('php_settings.empty_hint')) ?></span>
            </div>
        </form>

        <hr class="my-4">

        <div class="small text-secondary">
            <div><?= e(t('php_settings.file_hint')) ?></div>
            <code class="sv-mono d-block mt-1"><?= e($file) ?></code>
            <div class="mt-2">
                <?= e($fileExists ? t('php_settings.file_exists') : t('php_settings.file_missing')) ?>
            </div>
            <div class="mt-2"><?= e(t('php_settings.cache_hint')) ?></div>
            <div class="mt-2"><?= e(t('php_settings.scope_hint')) ?></div>
        </div>
    </div>
</div>
