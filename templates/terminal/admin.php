<?php
/**
 * Die Servershell.
 *
 * Kein Jail, kein Reiter an einer Webseite, nicht über die Paketschalter
 * erreichbar. Darunter steht, wer zuletzt eine Shell offen hatte — bei einer
 * Funktion dieser Tragweite gehört die Spur neben die Schaltfläche und nicht
 * in eine Protokolldatei, die niemand aufschlägt.
 *
 * @var bool $ready
 * @var string $account
 * @var array<int, string> $nodes
 * @var list<array<string, mixed>> $sessions
 */
use Sernuvio\Core\View;
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('terminal.server_title')) ?></h1>
    <p class="text-secondary mb-0">
        <?= e($nodes === [] ? t('terminal.server_subtitle') : t('terminal.server_subtitle_cluster')) ?>
    </p>
</div>

<div class="alert <?= $account === '' ? 'alert-secondary' : 'alert-warning' ?>" role="alert">
    <?= e($account === ''
        ? t('terminal.runs_as_panel')
        : t('terminal.runs_as_account', ['name' => $account])) ?>
    <?php if ($nodes !== []): ?>
        <br><?= e(t('terminal.node_decides')) ?>
    <?php endif; ?>
</div>

<section class="card mb-3">
    <div class="card-body">
        <?= View::partial('partials/terminal', [
            'openUrl' => '/terminal/open',
            'hint' => t('terminal.server_hint'),
            'ready' => $ready,
            'notReady' => t('terminal.not_installed'),
            'servers' => $nodes,
        ]) ?>
    </div>
</section>

<section class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('logs', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('terminal.history')) ?></span>
    </div>
    <?php if ($sessions === []): ?>
        <div class="card-body">
            <p class="small text-secondary mb-0"><?= e(t('terminal.history_empty')) ?></p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th><?= e(t('terminal.opened')) ?></th>
                        <th><?= e(t('terminal.who')) ?></th>
                        <th><?= e(t('terminal.where')) ?></th>
                        <th><?= e(t('terminal.ended')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sessions as $sitzung): ?>
                        <tr>
                            <td class="sv-mono small"><?= e(substr((string) $sitzung['opened_at'], 0, 16)) ?></td>
                            <td class="small">
                                #<?= (int) $sitzung['user_id'] ?>
                                <?php if (($sitzung['ip'] ?? '') !== ''): ?>
                                    <span class="text-secondary sv-mono"><?= e($sitzung['ip']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="small">
                                <?php
                                // Der Knotenname steht in `node`, sobald die
                                // Sitzung weitergereicht wurde. Ohne ihn war
                                // es dieser Server.
                                $wo = (string) ($sitzung['domain'] ?? '');
                                if ($wo === '') {
                                    $wo = t('terminal.server_title');
                                }
                                ?>
                                <?= e($wo) ?>
                                <?php if ((string) ($sitzung['node'] ?? '') !== ''): ?>
                                    <span class="text-secondary">· <?= e((string) $sitzung['node']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="small text-secondary">
                                <?php if (($sitzung['closed_at'] ?? null) === null): ?>
                                    <span class="badge border bg-success-subtle text-success-emphasis border-success-subtle">
                                        <?= e(t('terminal.still_open')) ?>
                                    </span>
                                <?php else: ?>
                                    <?= e(substr((string) $sitzung['closed_at'], 11, 5)) ?>
                                    <?php if (($sitzung['reason'] ?? '') !== ''): ?>
                                        · <?= e(t('terminal.reason_' . (string) $sitzung['reason'])) ?>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
