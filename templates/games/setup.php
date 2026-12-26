<?php
declare(strict_types=1);

/**
 * Pterodactyl auf diesem Server einrichten.
 *
 * @var string $mode GameSetup::NEW, NODE oder NONE
 * @var array<string, mixed> $a Angaben
 * @var array<string, string> $errors
 * @var list<array{state: string, key: string, values: array<string, string>}> $checks
 * @var ?array<string, mixed> $job letzter Lauf
 * @var string $problem Warum es gerade nicht geht, sonst leer
 * @var string $ip öffentliche Adresse, leer hinter einem Router
 */
use Sernuvio\Core\GameSetup;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

$laeuft = $job !== null && in_array($job['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);
$gescheitert = $job !== null && $job['status'] === UpdateManager::JOB_FAILED;
$nurKnoten = $mode === GameSetup::NODE;
$feld = static fn (array $d): string => View::partial('setup/field', $d + ['errors' => $errors, 'ip' => $ip]);
$namen = 'autocapitalize="none" spellcheck="false"';
$zeilen = $nurKnoten ? ['node_host' => 'wings.example.de'] : ['game_host' => 'spiele.example.de', 'node_host' => 'wings.example.de'];
$fraglich = in_array('fail', array_column($checks, 'state'), true);
?>
<?php if ($laeuft): ?>
<section class="card mb-4" id="game-setup" data-sv-poll="5">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.setup_running')) ?></h2></div>
    <div class="card-body">
        <p class="d-flex gap-2"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('games.setup_running_hint')) ?></span></p>
        <?php if ($job['log'] !== ''): ?>
            <pre class="sv-job-log mb-0"><?= e(implode("\n", array_slice(explode("\n", rtrim($job['log'])), -25))) ?></pre>
        <?php endif; ?>
    </div>
</section>
<?php elseif ($mode !== GameSetup::NONE): ?>
<section class="card mb-4" id="game-setup">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t($nurKnoten ? 'games.setup_node_heading' : 'games.setup_heading')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t($nurKnoten ? 'games.setup_node_intro' : 'games.setup_intro')) ?></p>
        <?php if ($gescheitert): ?>
            <div class="alert alert-danger" role="alert">
                <p class="mb-1"><?= e(t('games.setup_failed')) ?></p>
                <details open><summary class="small"><?= e(t('update.show_log')) ?></summary>
                    <pre class="sv-job-log mt-2 mb-0"><?= e(implode("\n", array_slice(explode("\n", rtrim($job['log'])), -25))) ?></pre></details>
            </div>
        <?php endif; ?>
        <?php if ($problem !== ''): ?>
            <div class="alert alert-warning mb-0" role="alert"><?= e($problem) ?></div>
        <?php else: ?>
        <form method="post" action="/games/setup" novalidate>
            <?= csrf_field() ?>
            <?php if (!$nurKnoten): ?>
                <?= $feld(['name' => 'game_host', 'label' => 'setup.game_host', 'value' => $a['game_host'], 'hint' => 'setup.game_host_hint', 'attributes' => 'placeholder="spiele.example.de" ' . $namen]) ?>
                <?= $feld(['name' => 'game_email', 'label' => 'setup.game_email', 'value' => $a['game_email'] ?: $a['admin_email'], 'type' => 'email', 'hint' => 'setup.game_email_hint']) ?>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="game_node" name="game_node" value="1"<?= $a['game_node'] ? ' checked' : '' ?>
                           data-bs-toggle="collapse" data-bs-target="#game-setup-node" aria-describedby="game_node-text">
                    <label class="form-check-label" for="game_node"><?= e(t('setup.game_node')) ?></label>
                    <div class="small text-secondary" id="game_node-text"><?= e(t('setup.game_node_hint')) ?></div>
                </div>
            <?php endif; ?>
            <div class="<?= $nurKnoten ? '' : 'collapse' . ($a['game_node'] ? ' show' : '') ?>" id="game-setup-node">
                <?= $feld(['name' => 'node_host', 'label' => 'setup.node_host', 'value' => $a['node_host'], 'hint' => 'setup.node_host_hint', 'required' => false, 'attributes' => 'placeholder="wings.example.de" ' . $namen]) ?>
            </div>
            <details class="mb-3"<?= $fraglich ? ' open' : '' ?>>
                <summary><?= e(t('setup.games_how')) ?></summary>
                <ol class="ps-3 mt-3">
                    <li class="mb-2"><?= e(t('setup.games_how_login')) ?></li>
                    <li class="mb-2"><?= e(t('setup.games_how_records')) ?>
                        <table class="table table-sm mt-2 mb-1">
                            <thead><tr><th scope="col"><?= e(t('setup.dns_type')) ?></th><th scope="col"><?= e(t('setup.dns_name')) ?></th><th scope="col"><?= e(t('setup.dns_value')) ?></th></tr></thead>
                            <tbody>
                            <?php foreach ($zeilen as $name => $beispiel): ?>
                                <tr><td>A</td><td class="text-break"><?= e($a[$name] ?: $beispiel) ?></td><td class="text-break user-select-all"><?= e($ip ?: t('setup.dns_your_ip')) ?></td></tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <span class="small text-secondary"><?= e(t('setup.games_how_short')) ?></span></li>
                    <li><?= e(t('setup.games_how_only')) ?></li>
                </ol>
                <?php foreach (array_filter(['setup.games_nat' => $ip === '', 'setup.games_firewall' => true]) as $hinweis => $_): ?>
                    <p class="small d-flex gap-2 mb-2"><?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><span><?= e(t($hinweis)) ?></span></p>
                <?php endforeach; ?>
            </details>
            <?php if ($checks !== []): ?><div role="status" class="mb-3"><?= View::partial('setup/checks', ['checks' => $checks]) ?></div><?php endif; ?>
            <?php if ($fraglich): ?>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="dns_anyway" name="dns_anyway" value="1">
                    <label class="form-check-label" for="dns_anyway"><?= e(t('games.setup_anyway')) ?></label>
                </div>
            <?php endif; ?>
            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-primary" type="submit"><?= e(t($gescheitert ? 'games.setup_retry' : 'games.setup_start')) ?></button>
                <button class="btn sv-chip" type="submit" name="check" value="1"><?= e(t('games.setup_check')) ?></button>
            </div>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('games.setup_changes')) ?></p>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
<?php if (!$laeuft && $mode !== GameSetup::NEW && GameSetup::installed() && $url !== ''): ?>
<section class="card mb-4">
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
        <p class="mb-0 text-secondary"><?= e(t('games.setup_login')) ?> <code class="text-break">sudo cat /etc/sernuvio/game-panel.env</code></p>
        <a class="btn sv-chip" href="<?= e($url) ?>" target="_blank" rel="noopener"><?= e(t('games.setup_open')) ?></a>
    </div>
</section>
<?php endif; ?>
