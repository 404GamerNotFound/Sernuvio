<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, string> $errors
 * @var array<string, mixed> $facts
 */
use Sernuvio\Core\View;

$ip = $facts['public_ips'][0] ?? $facts['address'];
$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors, 'ip' => $ip]);
$namen = 'autocapitalize="none" spellcheck="false"';
?>
<h1 class="h4"><?= e(t('setup.games_title')) ?></h1>
<?php if (!$facts['apt']): ?>
    <p><?= e(t('setup.games_no_apt')) ?></p>
<?php else: ?>
    <p class="text-secondary"><?= e(t('setup.games_intro')) ?></p>
<?php endif; ?>
<form method="post" action="/step" novalidate>
    <?php if ($facts['apt']): ?>
        <?= View::partial('setup/toggle', ['name' => 'game_panel', 'on' => $a['game_panel'], 'label' => 'setup.game_panel', 'hint' => 'setup.game_panel_hint']) ?>
        <div class="ms-4 mt-3" data-setup-needs="game_panel">
            <?= $feld(['name' => 'game_host', 'label' => 'setup.game_host', 'value' => $a['game_host'], 'attributes' => 'placeholder="spiele.example.de" ' . $namen]) ?>
            <?= $feld(['name' => 'game_email', 'label' => 'setup.game_email', 'value' => $a['game_email'] ?: $a['admin_email'], 'type' => 'email', 'hint' => 'setup.game_email_hint']) ?>
        </div>
        <?= View::partial('setup/toggle', ['name' => 'game_node', 'on' => $a['game_node'], 'label' => 'setup.game_node', 'hint' => 'setup.game_node_hint', 'parent' => 'game_panel']) ?>
        <div class="ms-5 mt-3" data-setup-needs="game_node">
            <?= $feld(['name' => 'node_host', 'label' => 'setup.node_host', 'value' => $a['node_host'], 'attributes' => 'placeholder="wings.example.de" ' . $namen]) ?>
        </div>
        <p class="small d-flex gap-2 mt-3" data-setup-needs="game_panel">
            <?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><span><?= e(t('setup.games_dns', ['ip' => $ip])) ?></span>
        </p>
        <?php if ($a['dns_anyway'] || in_array('setup.error_dns', $errors, true)): ?>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" id="dns_anyway" name="dns_anyway" value="1"<?= $a['dns_anyway'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="dns_anyway"><?= e(t('setup.dns_anyway')) ?></label>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached') + ['skip' => $facts['apt']]) ?>
</form>
