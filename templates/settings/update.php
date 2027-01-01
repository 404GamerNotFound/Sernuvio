<?php
/**
 * Pakete des Servers aktualisieren.
 *
 * @var array{checked_at: string, pending: list<array{name: string, from: string, to: string}>,
 *            reboot_required: bool, last_upgrade_at: string, last_upgrade_ok: bool|null} $status
 * @var bool $busy
 * @var list<array{id: string, action: string, created_at: string, status: string, log: string}> $jobs
 * @var array{current: string, latest: string, date: string, notes: string, available: bool, checked_at: int, error: string} $panel
 * @var array{enabled: bool, at: int, failed: bool} $auto
 * @var array{ok: bool, reason: string, hint: string} $readiness
 * @var bool $clusterAvailable
 * @var array<int, array<string, mixed>> $clusterNodes
 * @var list<int> $nodesBehind Kennungen der Knoten mit älterer Fassung
 * @var string $schedule
 * @var int $scheduleHour
 * @var int $scheduleWeekday
 */
use Sernuvio\Core\PanelUpdate;
use Sernuvio\Core\UpdateManager;

$ton = [
    UpdateManager::JOB_DONE => ['success', 'ok'],
    UpdateManager::JOB_FAILED => ['danger', 'close'],
    UpdateManager::JOB_RUNNING => ['info', 'refresh'],
    UpdateManager::JOB_PENDING => ['secondary', 'clock'],
];
$wochentage = ['', 'update.monday', 'update.tuesday', 'update.wednesday',
    'update.thursday', 'update.friday', 'update.saturday', 'update.sunday'];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('update.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('update.subtitle')) ?></p>
    </div>
    <div class="d-flex flex-wrap align-items-center gap-2">
        <?php if ($clusterAvailable): ?>
            <?php // Der Umfang gehört zu beiden Knöpfen, darum steht er davor
                  // und reist als verstecktes Feld in dem Formular mit, das
                  // abgeschickt wird. ?>
            <div class="btn-group btn-group-sm" role="group" aria-label="<?= e(t('update.scope')) ?>">
                <input type="radio" class="btn-check" name="sv-scope" id="sv-scope-local"
                       value="local" checked data-sv-scope>
                <label class="btn sv-chip" for="sv-scope-local"><?= e(t('update.scope_local')) ?></label>

                <input type="radio" class="btn-check" name="sv-scope" id="sv-scope-cluster"
                       value="cluster" data-sv-scope>
                <label class="btn sv-chip" for="sv-scope-cluster">
                    <?= e(t('update.scope_cluster', ['count' => count($clusterNodes) + 1])) ?>
                </label>
            </div>
        <?php endif; ?>

        <form method="post" action="/settings/update/check">
            <?= csrf_field() ?>
            <input type="hidden" name="scope" value="local" data-sv-scope-target>
            <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                    <?= $busy ? 'disabled' : '' ?>>
                <?= icon('refresh') ?><?= e(t('update.check')) ?>
            </button>
        </form>
        <form method="post" action="/settings/update/upgrade"
              data-sv-confirm="<?= e(t('update.upgrade_confirm')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="scope" value="local" data-sv-scope-target>
            <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2"
                    <?= $busy ? 'disabled' : '' ?>>
                <?= icon('download') ?><?= e(t('update.upgrade')) ?>
            </button>
        </form>
    </div>
</div>

<?php if ($busy): ?>
    <?php $lauf = array_values(array_filter($jobs, static fn (array $j): bool => in_array($j['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true)))[0] ?? null; ?>
    <div class="alert alert-info d-flex flex-wrap align-items-start gap-2" data-sv-poll="5">
        <?= icon('refresh', 'mt-1 flex-shrink-0') ?>
        <div class="flex-grow-1 min-w-0">
            <?= e(t(($lauf['cancelling'] ?? false) ? 'update.cancelling' : 'update.running')) ?>
            <?php if ($lauf !== null): ?>
                <div class="small"><?= e(t('update.job_' . $lauf['action'])) ?> · <?= e(t('update.since', ['time' => date('d.m.Y H:i', (int) strtotime($lauf['created_at']))])) ?></div>
            <?php endif; ?>
        </div>
        <?php if ($lauf !== null && !$lauf['cancelling']): ?>
            <form method="post" action="/settings/update/cancel" data-sv-confirm="<?= e(t('update.cancel_confirm')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('update.cancel')) ?></button>
            </form>
        <?php endif; ?>
    </div>
<?php endif; ?>

<section class="card mb-3" id="sv-panel-update">
    <div class="card-body d-flex flex-wrap align-items-start justify-content-between gap-3">
        <div class="min-w-0">
            <h2 class="h6 mb-1"><?= e($panel['available'] ? t('panel_update.available', ['version' => $panel['latest']]) : t('panel_update.title')) ?></h2>
            <p class="mb-0 text-secondary small">
                <?= e(t('panel_update.current', ['version' => $panel['current']])) ?>
                <?php if ($panel['checked_at'] > 0): ?> · <?= e(t('update.checked_at', ['time' => date('d.m.Y H:i', $panel['checked_at'])])) ?><?php endif; ?>
                <?php if ($panel['error'] !== ''): ?><br><?= e($panel['error']) ?><?php endif; ?>
            </p>
            <p class="mb-0 mt-1 small"><?= e(match (true) {
                $auto['failed'] => t('panel_update.auto_failed'),
                $auto['at'] > 0 => t('panel_update.auto_at', ['time' => date('d.m.Y H:i', $auto['at'])]),
                default => t($auto['enabled'] ? 'panel_update.auto_on' : 'panel_update.auto_off'),
            }) ?> <a href="/settings/options?group=updates"><?= e(t('panel_update.auto_change')) ?></a></p>
            <?php // Scheitert das Einspielen, bleibt die Version stehen: Dann gehört der Grund hierher und nicht ans Seitenende
            $letztes = array_values(array_filter($jobs, static fn (array $j): bool => $j['action'] === UpdateManager::ACTION_PANEL))[0] ?? null; ?>
            <?php if ($panel['available'] && ($letztes['status'] ?? '') === UpdateManager::JOB_FAILED): ?>
                <div class="alert alert-danger mt-3 mb-0">
                    <?= e(t('panel_update.failed', ['time' => date('d.m.Y H:i', (int) strtotime($letztes['created_at']))])) ?>
                    <?php if ($letztes['log'] !== ''): ?><pre class="small mt-2 mb-0 text-break" style="white-space: pre-wrap"><?= e(implode("\n", array_slice(explode("\n", trim($letztes['log'])), -6))) ?></pre><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php if ($panel['available']): ?>
                <?php if ($panel['notes'] !== ''): ?><div class="mt-3"><?= PanelUpdate::notesHtml($panel['notes']) ?></div><?php endif; ?>
                <p class="small text-secondary mt-3 mb-0"><?= e(t($clusterAvailable ? 'panel_update.hint_cluster' : 'panel_update.hint')) ?></p>
            <?php endif; ?>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <form method="post" action="/settings/update/panel/check"><?= csrf_field() ?><button type="submit" class="btn btn-sm sv-chip"><?= e(t('panel_update.check')) ?></button></form>
            <?php if ($panel['available']): ?>
                <form method="post" action="/settings/update/panel" data-sv-confirm="<?= e(t('panel_update.confirm', ['version' => $panel['latest']])) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2" <?= $busy || !$readiness['ok'] ? 'disabled' : '' ?>><?= icon('download') ?><?= e(t('panel_update.install')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</section>

<?php if ($status['reboot_required']): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('update.reboot_required')) ?></div>
    </div>
<?php endif; ?>

<?php if (!$readiness['ok']): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e($readiness['reason']) ?></div>
            <?php if ($readiness['hint'] !== ''): ?>
                <div class="small"><?= e($readiness['hint']) ?></div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($clusterAvailable): ?>
    <section class="card mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="fw-medium"><?= e(t('update.nodes')) ?></span>
            <?php if ($nodesBehind !== []): ?>
                <form method="post" action="/settings/update/nodes"><?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-primary"><?= e(t('update.nodes_upgrade', ['version' => $panel['current']])) ?></button>
                </form>
            <?php else: ?>
                <span class="small text-secondary"><?= e(t('update.nodes_hint')) ?></span>
            <?php endif; ?>
        </div>
        <ul class="list-group list-group-flush">
            <?php foreach ($clusterNodes as $id => $knoten): ?>
                <?php
                if (!$knoten['reachable']) {
                    $ton = 'bg-danger-subtle text-danger-emphasis border-danger-subtle';
                    $text = t('update.node_unreachable');
                } elseif (!$knoten['ready']) {
                    $ton = 'bg-warning-subtle text-warning-emphasis border-warning-subtle';
                    $text = t('update.node_not_ready');
                } elseif ($knoten['busy']) {
                    $ton = 'bg-info-subtle text-info-emphasis border-info-subtle';
                    $text = t('update.running_short');
                } else {
                    $ton = 'bg-success-subtle text-success-emphasis border-success-subtle';
                    $text = t('update.node_ready');
                }
                ?>
                <li class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span class="fw-medium"><?= e($knoten['name']) ?></span>
                        <span class="d-flex align-items-center gap-2">
                            <?php if ($knoten['reachable'] && $knoten['busy']): ?>
                                <form method="post" action="/settings/update/cancel" data-sv-confirm="<?= e(t('update.cancel_confirm')) ?>">
                                    <?= csrf_field() ?><input type="hidden" name="node" value="<?= (int) $id ?>">
                                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('update.cancel')) ?></button>
                                </form>
                            <?php endif; ?>
                            <span class="badge border <?= $ton ?>"><?= e($text) ?></span>
                        </span>
                    </div>
                    <?php if ($knoten['manual'] ?? false): ?>
                        <div class="small mt-1 text-warning-emphasis"><?= e(t('update.node_manual')) ?></div>
                        <div class="d-flex align-items-start gap-2 my-2">
                            <pre class="sv-output flex-grow-1 mb-0"><?= e(\Sernuvio\Core\ClusterUpdates::COMMAND) ?></pre>
                            <button type="button" class="btn btn-sm sv-chip flex-shrink-0" data-sv-copy="<?= e(\Sernuvio\Core\ClusterUpdates::COMMAND) ?>"
                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                        </div>
                    <?php elseif ($knoten['reachable']): ?>
                        <div class="small mt-1 <?= in_array($id, $nodesBehind, true) ? 'text-warning-emphasis' : 'text-secondary' ?>">
                            <?= e($knoten['version'] !== '' ? 'Sernuvio ' . $knoten['version'] : t('servers.version_unknown', ['current' => $panel['current']])) ?>
                        </div>
                    <?php endif; ?>
                    <div class="small text-secondary mt-1">
                        <?php if ($knoten['problem'] !== '' && $knoten['problem'] !== 'answered'): ?>
                            <?= e(t('servers.reason_' . $knoten['problem'])) ?>
                            <a href="/servers"><?= e(t('nav.servers')) ?></a>
                        <?php elseif ($knoten['reachable'] && $knoten['ready']): ?>
                            <?= e(t('update.node_pending', ['count' => (int) $knoten['pending']])) ?>
                            <?php if ($knoten['reboot_required']): ?>
                                · <span class="text-warning-emphasis"><?= e(t('update.reboot_required_short')) ?></span>
                            <?php endif; ?>
                        <?php elseif ($knoten['reason'] !== ''): ?>
                            <?= e($knoten['reason']) ?>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
<?php endif; ?>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="fw-medium"><?= e(t('update.pending_title')) ?></span>
        <span class="small text-secondary">
            <?php if ($status['checked_at'] !== ''): ?>
                <?= e(t('update.checked_at', ['time' => $status['checked_at']])) ?>
            <?php else: ?>
                <?= e(t('update.never_checked')) ?>
            <?php endif; ?>
        </span>
    </div>

    <?php if ($status['pending'] === []): ?>
        <div class="card-body text-secondary">
            <?= e($status['checked_at'] === '' ? t('update.check_first') : t('update.nothing_pending')) ?>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle">
                <thead>
                    <tr>
                        <th><?= e(t('update.package')) ?></th>
                        <th><?= e(t('update.from')) ?></th>
                        <th><?= e(t('update.to')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($status['pending'] as $paket): ?>
                        <tr>
                            <td class="sv-mono"><?= e($paket['name']) ?></td>
                            <td class="sv-mono small text-secondary"><?= e($paket['from']) ?></td>
                            <td class="sv-mono small"><?= e($paket['to']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-footer bg-transparent small text-secondary">
            <?= e(t('update.pending_count', ['count' => count($status['pending'])])) ?>
        </div>
    <?php endif; ?>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent fw-medium"><?= e(t('update.schedule_title')) ?></div>
    <div class="card-body">
        <?php if ($schedule === 'daily'): ?>
            <p class="mb-1"><?= e(t('update.schedule_daily', ['hour' => sprintf('%02d:00', $scheduleHour)])) ?></p>
        <?php elseif ($schedule === 'weekly'): ?>
            <p class="mb-1"><?= e(t('update.schedule_weekly', [
                'day' => t($wochentage[max(1, min(7, $scheduleWeekday))]),
                'hour' => sprintf('%02d:00', $scheduleHour),
            ])) ?></p>
        <?php else: ?>
            <p class="mb-1 text-secondary"><?= e(t('update.schedule_off')) ?></p>
        <?php endif; ?>
        <p class="small text-secondary"><?= e(t('update.schedule_hint')) ?></p>
        <a class="btn btn-sm sv-chip" href="/settings/options?group=updates"><?= e(t('update.schedule_change')) ?></a>
    </div>
</section>

<?php if ($jobs !== []): ?>
    <section class="card">
        <div class="card-header bg-transparent fw-medium"><?= e(t('update.runs_title')) ?></div>
        <div class="list-group list-group-flush">
            <?php foreach ($jobs as $job): ?>
                <?php [$farbe, $symbol] = $ton[$job['status']] ?? ['secondary', 'clock']; ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-<?= e($farbe) ?> d-inline-flex align-items-center gap-1">
                            <?= icon($symbol) ?><?= e(t('update.state_' . $job['status'])) ?>
                        </span>
                        <span class="small"><?= e(t('update.action_' . $job['action'])) ?></span>
                        <span class="small text-secondary sv-mono ms-auto"><?= e($job['created_at']) ?></span>
                    </div>
                    <?php if ($job['log'] !== ''): ?>
                        <details class="mt-2">
                            <summary class="small text-secondary"><?= e(t('update.show_log')) ?></summary>
                            <pre class="small mt-2 mb-0 p-2 bg-body-tertiary rounded text-break"
                                 style="max-height: 20rem; overflow: auto;"><?= e($job['log']) ?></pre>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>
