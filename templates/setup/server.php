<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, string> $errors
 * @var array<string, mixed> $facts
 */
use Sernuvio\Core\View;

$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors]);
?>
<h1 class="h4"><?= e(t('setup.server_title')) ?></h1>
<p class="text-secondary"><?= e(t('setup.server_intro')) ?></p>
<form method="post" action="/step" novalidate>
    <?= $feld(['name' => 'server_name', 'label' => 'setup.server_name', 'value' => $a['server_name'], 'required' => false,
        'hint' => 'setup.server_name_hint', 'attributes' => 'placeholder="server1.example.de" autocapitalize="none" spellcheck="false"']) ?>

    <?php if (!$facts['installed']): ?>
    <div class="mb-3">
        <label class="form-label" for="webserver"><?= e(t('setup.webserver')) ?></label>
        <select class="form-select" id="webserver" name="webserver">
            <option value="nginx"<?= $a['webserver'] === 'nginx' ? ' selected' : '' ?>>nginx</option>
            <option value="apache"<?= $a['webserver'] === 'apache' ? ' selected' : '' ?>>Apache</option>
        </select>
        <div class="form-text"><?= e(t($facts['webserver_found'] ? 'setup.webserver_found' : 'setup.webserver_hint')) ?></div>
    </div>

    <fieldset class="mb-3" data-sv-switch="panel_mode">
        <legend class="form-label fs-6"><?= e(t('setup.panel_address')) ?></legend>
        <?php foreach (['port', 'host'] as $art): ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="panel_mode" id="panel_mode_<?= $art ?>" value="<?= $art ?>"<?= $a['panel_mode'] === $art ? ' checked' : '' ?>>
                <label class="form-check-label" for="panel_mode_<?= $art ?>"><?= e(t('setup.panel_' . $art)) ?></label>
            </div>
        <?php endforeach; ?>
        <div class="mt-3" data-sv-case="panel_mode:port">
            <?= $feld(['name' => 'panel_port', 'label' => 'setup.panel_port_label', 'value' => $a['panel_port'], 'type' => 'number', 'attributes' => 'min="1024" max="65535"']) ?>
        </div>
        <div class="mt-3" data-sv-case="panel_mode:host">
            <?= $feld(['name' => 'panel_host', 'label' => 'setup.panel_host_label', 'value' => $a['panel_host'], 'hint' => 'setup.panel_host_hint',
                'attributes' => 'placeholder="panel.example.de" autocapitalize="none" spellcheck="false"']) ?>
        </div>
    </fieldset>
    <?php else: ?>
        <p class="small text-secondary"><?= e(t('setup.server_fixed')) ?></p>
    <?php endif; ?>

    <?php if ($facts['webserver_found']): ?>
        <?= View::partial('setup/toggle', ['name' => 'import', 'on' => $a['import'], 'label' => 'setup.import', 'hint' => 'setup.import_hint']) ?>
    <?php endif; ?>
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached')) ?>
</form>
