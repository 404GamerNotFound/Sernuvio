<?php
/** @var array<string, mixed> $v Werte des Formulars, siehe Containers::FIELDS */
$feld = static fn (string $name, string $art = 'text', string $mehr = ''): string => '<input class="form-control' . ($name === 'memory' || $name === 'cpus' ? '' : ' sv-mono') . '" id="ct-' . $name . '" name="' . $name . '" type="' . $art . '" value="' . e((string) $v[$name]) . '" autocomplete="off" spellcheck="false" autocapitalize="none" ' . $mehr . ' aria-describedby="ct-' . $name . '-hint">';
$text = static fn (string $name, int $zeilen, string $beispiel): string => '<textarea class="form-control sv-mono" id="ct-' . $name . '" name="' . $name . '" rows="' . $zeilen . '" spellcheck="false" autocapitalize="none" placeholder="' . e($beispiel) . '" aria-describedby="ct-' . $name . '-hint">' . e("\n" . $v[$name]) . '</textarea>';
$rahmen = static fn (string $name, string $inhalt): string => '<label class="form-label" for="ct-' . $name . '">' . e(t('ct.field_' . $name)) . '</label>' . $inhalt . '<div class="form-text" id="ct-' . $name . '-hint">' . e(t('ct.field_' . $name . '_hint')) . '</div>';
?>
<div class="row g-3">
    <div class="col-12 col-md-5"><?= $rahmen('name', $feld('name', 'text', 'required maxlength="40" pattern="[a-z][a-z0-9\-]{1,39}"')) ?></div>
    <div class="col-12 col-md-7"><?= $rahmen('image', $feld('image', 'text', 'required maxlength="200" placeholder="ghcr.io/beispiel/app:1"')) ?></div>
    <div class="col-12 col-md-6"><?= $rahmen('ports', $text('ports', 3, "8090:80\n127.0.0.1:5433:5432")) ?></div>
    <div class="col-12 col-md-6"><?= $rahmen('volumes', $text('volumes', 3, '/data')) ?></div>
    <div class="col-12"><?= $rahmen('env', $text('env', 5, 'TZ=Europe/Berlin')) ?></div>
    <div class="col-6 col-md-3"><?= $rahmen('memory', $feld('memory', 'number', 'required min="32" max="1048576"')) ?></div>
    <div class="col-6 col-md-3"><?= $rahmen('cpus', $feld('cpus', 'number', 'required min="0.1" max="64" step="0.1"')) ?></div>
    <div class="col-12 col-md-6"><?= $rahmen('group', $feld('group', 'text', 'maxlength="20" pattern="[a-z][a-z0-9\-]{1,19}"')) ?></div>
    <div class="col-12"><?= $rahmen('command', $feld('command', 'text', 'maxlength="2000"')) ?></div>
    <div class="col-12">
        <div class="form-check form-switch">
            <input class="form-check-input" type="checkbox" role="switch" id="ct-autostart" name="autostart" value="1"<?= $v['autostart'] ? ' checked' : '' ?>>
            <label class="form-check-label" for="ct-autostart"><?= e(t('ct.field_autostart')) ?></label>
        </div>
    </div>
</div>
