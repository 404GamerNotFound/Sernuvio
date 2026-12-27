<?php
/**
 * Felder eines Servers, beim Anlegen und in den Einstellungen.
 *
 * @var string $game
 * @var array<string, mixed> $v Werte
 * @var bool $new
 * @var int $total Arbeitsspeicher des Servers in MB
 */
use Sernuvio\Core\SteamCatalog;

$spiel = SteamCatalog::GAMES[$game];
$custom = $game === SteamCatalog::CUSTOM;
$feld = static function (string $name, string $text, string $hinweis = '', string $mehr = '', string $breite = 'col-md-6') use ($v): string {
    return '<div class="col-12 ' . $breite . '"><label class="form-label" for="steam-' . $name . '">' . e($text) . '</label><input class="form-control" id="steam-' . $name . '" name="' . $name . '" value="' . e((string) ($v[$name] ?? '')) . '" ' . $mehr . '>'
        . ($hinweis === '' ? '' : '<div class="form-text">' . e($hinweis) . '</div>') . '</div>';
};
?>
<div class="row g-3">
    <?= $feld('name', t('steam.field_name'), '', 'maxlength="60" required') ?>
    <?php if ($custom): ?>
        <?= $feld('app', t('steam.field_app'), t('steam.field_app_hint'), 'type="number" min="1" max="2147483647" required' . ($new ? '' : ' disabled')) ?>
        <?= $feld('file', t('steam.field_file'), t('steam.field_file_hint'), 'maxlength="300" autocapitalize="none" spellcheck="false" placeholder="server.x86_64" required') ?>
        <?= $feld('ports', t('steam.field_ports'), t('steam.field_ports_hint'), 'maxlength="200" autocapitalize="none" spellcheck="false" placeholder="27015/udp, 27016/udp" required') ?>
        <?= $feld('arguments', t('steam.field_arguments'), t('steam.field_arguments_hint'), 'maxlength="4000" autocapitalize="none" spellcheck="false" placeholder="-port {port}"', '') ?>
    <?php endif; ?>
    <?php foreach ($spiel['fields'] as $name => $regel): ?>
        <?= $name === 'players' ? $feld($name, t('steam.field_players'), '', 'type="number" min="' . $regel[1] . '" max="' . $regel[2] . '" required')
            : $feld($name, t('steam.field_' . $name), $name === 'token' ? t('steam.field_token_hint') : ($name === 'world' && $game === 'rust' ? t('steam.field_world_rust') : ($regel[1] > 1 ? t('steam.min_length', ['count' => $regel[1]]) : (in_array($name, SteamCatalog::SECRETS, true) ? t('steam.optional') : ''))),
                'maxlength="200" autocomplete="off" autocapitalize="none" spellcheck="false"' . ($regel[1] > 0 ? ' minlength="' . $regel[1] . '" required' : '')) ?>
    <?php endforeach; ?>
    <?= $feld('memory_mb', t('steam.field_memory'), t('steam.field_memory_hint', ['value' => bytes_text($spiel['memory'] * 1048576)]) . ($total > 0 ? ' ' . t('steam.field_memory_total', ['value' => bytes_text($total * 1048576)]) : ''), 'type="number" min="256" max="1048576" required') ?>
    <?= $feld('cpu', t('steam.field_cpu'), t('steam.field_cpu_hint'), 'type="number" min="0" max="128" required') ?>
    <?= $feld('port', t('steam.field_port'), t($new ? 'steam.field_port_new' : 'steam.field_port_hint'), 'type="number" min="' . ($new ? 0 : 1024) . '" max="65535"' . ($new ? '' : ' required')) ?>
    <?= $feld('beta', t('steam.field_beta'), t('steam.field_beta_hint'), 'maxlength="60" autocapitalize="none" spellcheck="false"') ?>
    <?php if (!$custom): ?><?= $feld('extra', t('steam.field_extra'), t('steam.field_extra_hint'), 'maxlength="1000" autocapitalize="none" spellcheck="false"', '') ?><?php endif; ?>
    <div class="col-12"><div class="form-check form-switch">
        <input class="form-check-input" type="checkbox" role="switch" id="steam-auto" name="auto_update" value="1"<?= ($v['auto_update'] ?? $new) ? ' checked' : '' ?>>
        <label class="form-check-label" for="steam-auto"><?= e(t('steam.auto_update')) ?></label>
        <div class="form-text"><?= e(t('steam.auto_update_hint')) ?></div>
    </div></div>
</div>
