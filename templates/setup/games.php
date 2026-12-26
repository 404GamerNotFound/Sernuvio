<?php
declare(strict_types=1);

/**
 * @var array<string, mixed> $a
 * @var array<string, string> $errors
 * @var array<string, mixed> $facts
 * @var list<array{state: string, key: string, values: array<string, string>}>|null $checks Ergebnis von „Prüfen“
 */
use Sernuvio\Core\View;

$ip = $facts['public_ips'][0] ?? '';
$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors, 'ip' => $ip ?: $facts['address']]);
$namen = 'autocapitalize="none" spellcheck="false"';
$checks ??= null;
$stufen = array_column($checks ?? [], 'state');
$stufe = in_array('fail', $stufen, true) ? 'fail' : (in_array('warn', $stufen, true) ? 'warn' : 'ok');
$bild = ['ok' => ['check', 'text-success'], 'warn' => ['warn', 'text-warning'], 'fail' => ['close', 'text-danger']];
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
            <p><?= e(t('setup.games_need')) ?></p>
            <?= $feld(['name' => 'game_host', 'label' => 'setup.game_host', 'value' => $a['game_host'], 'hint' => 'setup.game_host_hint', 'attributes' => 'placeholder="spiele.example.de" ' . $namen]) ?>
            <?= $feld(['name' => 'game_email', 'label' => 'setup.game_email', 'value' => $a['game_email'] ?: $a['admin_email'], 'type' => 'email', 'hint' => 'setup.game_email_hint']) ?>
        </div>
        <?= View::partial('setup/toggle', ['name' => 'game_node', 'on' => $a['game_node'], 'label' => 'setup.game_node', 'hint' => 'setup.game_node_hint', 'parent' => 'game_panel']) ?>
        <div class="ms-5 mt-3" data-setup-needs="game_node">
            <?= $feld(['name' => 'node_host', 'label' => 'setup.node_host', 'value' => $a['node_host'], 'hint' => 'setup.node_host_hint', 'attributes' => 'placeholder="wings.example.de" ' . $namen]) ?>
        </div>
        <section class="mt-4" data-setup-needs="game_panel">
            <h2 class="h6"><?= e(t('setup.games_how')) ?></h2>
            <ol class="ps-3">
                <li class="mb-2"><?= e(t('setup.games_how_login')) ?></li>
                <li class="mb-2"><?= e(t('setup.games_how_records')) ?>
                    <table class="table table-sm mt-2 mb-1">
                        <thead><tr><th scope="col"><?= e(t('setup.dns_type')) ?></th><th scope="col"><?= e(t('setup.dns_name')) ?></th><th scope="col"><?= e(t('setup.dns_value')) ?></th></tr></thead>
                        <tbody>
                        <?php foreach (['game_panel' => ['game_host', 'spiele.example.de'], 'game_node' => ['node_host', 'wings.example.de']] as $schalter => [$name, $beispiel]): ?>
                            <tr data-setup-needs="<?= e($schalter) ?>"><td>A</td><td class="text-break" data-setup-echo="<?= e($name) ?>" data-example="<?= e($beispiel) ?>"><?= e($a[$name] ?: $beispiel) ?></td>
                                <td class="text-break user-select-all"><?= e($ip ?: t('setup.dns_your_ip')) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <span class="small text-secondary"><?= e(t('setup.games_how_short')) ?></span></li>
                <li class="mb-2"><?= e(t('setup.games_how_only')) ?></li>
                <li><?= e(t('setup.games_how_wait')) ?></li>
            </ol>
            <?php foreach (array_filter(['setup.games_nat' => $ip === '', 'setup.games_firewall' => true, 'setup.games_no_domain' => true]) as $hinweis => $_): ?>
                <p class="small d-flex gap-2 mb-2"><?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><span><?= e(t($hinweis)) ?></span></p>
            <?php endforeach; ?>
            <button class="btn sv-chip mt-2" type="submit" name="check" value="1" formaction="/step#pruefung" data-setup-check="<?= e(t('setup.games_checking')) ?>"><?= e(t('setup.games_check')) ?></button>
            <div id="pruefung" role="status">
                <?php if ($checks !== null && $checks !== []): ?>
                    <h2 class="h6 mt-4"><?= e(t('setup.games_result_' . $stufe)) ?></h2>
                    <ul class="list-unstyled mb-0">
                        <?php foreach ($checks as $punkt): ?>
                            <li class="d-flex gap-2 mb-2"><?= icon($bild[$punkt['state']][0], $bild[$punkt['state']][1] . ' flex-shrink-0 mt-1') ?>
                                <span class="text-break"><span class="visually-hidden"><?= e(t('setup.state_' . $punkt['state'])) ?>: </span><?= e(t($punkt['key'], $punkt['values'])) ?></span></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>
        <?php if ($a['dns_anyway'] || $stufe === 'fail' || in_array('setup.error_dns', $errors, true)): ?>
            <div class="form-check mt-3">
                <input class="form-check-input" type="checkbox" id="dns_anyway" name="dns_anyway" value="1"<?= $a['dns_anyway'] ? ' checked' : '' ?>>
                <label class="form-check-label" for="dns_anyway"><?= e(t('setup.dns_anyway')) ?></label>
            </div>
        <?php endif; ?>
    <?php endif; ?>
    <?= View::partial('setup/form', compact('step', 'csrf', 'reached') + ['skip' => $facts['apt']]) ?>
</form>
