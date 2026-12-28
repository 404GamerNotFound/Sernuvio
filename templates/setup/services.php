<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, string> $errors
 * @var array<string, mixed> $facts
 */
use Sernuvio\Core\View;

$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors]);
$schalter = static fn (string $name, string $parent = ''): string => View::partial('setup/toggle', ['name' => $name, 'on' => (bool) $a[$name],
    'label' => 'setup.service_' . $name, 'hint' => 'setup.service_' . $name . '_hint', 'parent' => $parent]);
?>
<h1 class="h4"><?= e(t('setup.services_title')) ?></h1>
<p class="text-secondary"><?= e(t($facts['installed'] ? 'setup.services_intro_installed' : 'setup.services_intro')) ?></p>
<form method="post" action="/step" novalidate>
    <fieldset class="mb-4" data-sv-switch="database">
        <legend class="h6"><?= e(t('setup.database')) ?></legend>
        <?php foreach (['local', 'external', 'none'] as $art): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="database" id="database_<?= $art ?>" value="<?= $art ?>"<?= $a['database'] === $art ? ' checked' : '' ?>>
                <label class="form-check-label" for="database_<?= $art ?>"><?= e(t('setup.database_' . $art)) ?></label>
            </div>
        <?php endforeach; ?>
        <div class="row mt-3" data-sv-case="database:external">
            <div class="col-sm-8"><?= $feld(['name' => 'db_host', 'label' => 'setup.db_host', 'value' => $a['db_host']]) ?></div>
            <div class="col-sm-4"><?= $feld(['name' => 'db_port', 'label' => 'setup.db_port', 'value' => $a['db_port'], 'type' => 'number', 'attributes' => 'min="1" max="65535"']) ?></div>
            <div class="col-sm-6"><?= $feld(['name' => 'db_user', 'label' => 'setup.db_user', 'value' => $a['db_user'], 'hint' => 'setup.db_user_hint', 'attributes' => 'autocomplete="off"']) ?></div>
            <div class="col-sm-6"><?= $feld(['name' => 'db_password', 'label' => 'auth.password', 'value' => '', 'type' => 'password', 'required' => $a['db_password'] === '',
                'hint' => $a['db_password'] === '' ? '' : 'setup.password_kept', 'attributes' => 'autocomplete="off"']) ?></div>
        </div>
    </fieldset>

    <fieldset class="mb-4">
        <legend class="h6"><?= e(t('setup.services_domains')) ?></legend>
        <?= $schalter('dns') . $schalter('mail') . $schalter('webmail', 'mail') . $schalter('calendar', 'mail') . $schalter('analytics') ?>
    </fieldset>

    <fieldset class="mb-4">
        <legend class="h6"><?= e(t('setup.services_apps')) ?></legend>
        <?= $schalter('ftp') ?>
        <?= $schalter('postgres') . $schalter('docker') ?>
        <?= $schalter('vms') ?>
        <?= $schalter('steam') ?>
    </fieldset>

    <fieldset>
        <legend class="h6"><?= e(t('setup.services_protection')) ?></legend>
        <?= $schalter('hardening') . $schalter('auto_updates', 'hardening') . $schalter('disk_quota') ?>
        <div class="ms-4 mt-3" data-setup-needs="hardening">
            <?= $feld(['name' => 'ignore', 'label' => 'setup.ignore', 'value' => $a['ignore'], 'required' => false, 'hint' => 'setup.ignore_hint', 'attributes' => 'spellcheck="false"']) ?>
        </div>
    </fieldset>
    <?php if (!$facts['installed']): ?>
    <fieldset class="mt-4">
        <legend class="h6"><?= e(t('usage_report.title')) ?></legend>
        <?= $schalter('usage_report') ?>
        <p class="small mt-2 mb-0"><a href="https://sernuvio.de/datenschutz#panel" target="_blank" rel="noopener"><?= e(t('usage_report.privacy')) ?></a></p>
    </fieldset>
    <?php endif; ?>
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached')) ?>
</form>
