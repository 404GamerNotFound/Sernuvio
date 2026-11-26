<?php
declare(strict_types=1);

use Sernuvio\Core\SyncStatus;

$servers = array_merge([[
    'name' => $topology['name'],
    'address' => $topology['address'],
    'role' => $topology['source'] && $topology['target'] ? 'both' : ($topology['source'] ? 'source' : 'target'),
    'local' => true,
    'status' => [
        'taken_at' => strtotime($current['taken_at']),
        'values' => SyncStatus::values($current),
        'services' => $services,
    ],
]], $topology['peers']);

$whole = static fn (int|float|null $value): ?int => $value === null ? null : (int) $value;
$usage = static fn (?int $used, ?int $total): string => $used === null || $total === null
    ? '—' : bytes_text($used) . ' ' . t('monitor.of_total', ['total' => bytes_text($total)]);
$rate = static fn (?int $value): string => $value === null ? '—' : bytes_text($value) . '/s';
$number = static fn (int|float|null $value, int $decimals = 0): string => $value === null
    ? '—' : number_format($value, $decimals, ',', '.');
$now = time();
?>
<section class="card sv-server-overview mb-4" id="sync-peer-metrics" aria-labelledby="sv-server-overview-title">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-3 py-3">
        <h1 class="h5 mb-0" id="sv-server-overview-title"><?= e(t('monitor.server_overview')) ?></h1>
        <form method="post" action="/monitor/sample" class="m-0">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                <?= icon('refresh') ?><?= e(t('monitor.measure_local')) ?>
            </button>
        </form>
    </div>

    <div class="sv-server-grid sv-server-columns small text-body-secondary" aria-hidden="true">
        <span><?= e(t('monitor.server_column')) ?></span>
        <span><?= e(t('monitor.cpu')) ?></span>
        <span><?= e(t('monitor.memory')) ?></span>
        <span><?= e(t('monitor.disk')) ?></span>
        <span><?= e(t('monitor.peer_network')) ?></span>
    </div>

    <?php foreach ($servers as $server): ?>
        <?php
        $local = $server['local'] ?? false;
        $status = $server['status'];
        $values = $status['values'] ?? [];
        $fresh = $status !== null && $status['taken_at'] >= $now - SyncStatus::FRESH_SECONDS;
        [$state, $color] = match (true) {
            $local && !$available => [t('monitor.unavailable'), 'secondary'],
            $status === null => [t('monitor.readings_pending'), 'secondary'],
            !$fresh && !$local => [t('monitor.readings_stale'), 'warning'],
            default => [t('monitor.readings_current'), 'success'],
        };

        $cpu = $values['cpu_percent'] ?? null;
        $cpu = $cpu === null ? null : max(0, min(100, $cpu));
        $meters = [
            ['label' => t('monitor.cpu'), 'percent' => $cpu, 'note' => null],
        ];
        foreach (['mem' => t('monitor.memory'), 'disk' => t('monitor.disk')] as $key => $label) {
            $used = $whole($values[$key . '_used'] ?? null);
            $total = $whole($values[$key . '_total'] ?? null);
            $meters[] = ['label' => $label, 'percent' => percent_of($used, $total), 'note' => $usage($used, $total)];
        }
        ?>
        <details class="sv-server-row<?= $local ? ' sv-server-local' : '' ?>">
            <summary class="sv-server-grid">
                <span class="sv-server-identity">
                    <span class="sv-server-name"><?= e($server['name']) ?></span>
                    <span class="sv-server-meta">
                        <?php if ($local): ?>
                            <span><?= e(t('website_sync.this_server')) ?></span>
                            <span aria-hidden="true">·</span>
                        <?php endif; ?>
                        <span><?= e(t('website_sync.role_' . $server['role'])) ?></span>
                        <?php if ($server['address'] !== null): ?>
                            <span aria-hidden="true">·</span>
                            <span class="sv-mono"><?= e($server['address']) ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="sv-server-state text-<?= $color ?>-emphasis"><?= e($state) ?></span>
                </span>

                <?php foreach ($meters as $meter): ?>
                    <?php $percent = $meter['percent']; ?>
                    <span class="sv-server-stat">
                        <span class="sv-server-stat-label"><?= e($meter['label']) ?></span>
                        <span class="sv-server-value"><?= e($percent === null ? '—' : $number($percent, 1) . ' %') ?></span>
                        <?php if ($meter['note'] !== null): ?>
                            <span class="sv-server-note"><?= e($meter['note']) ?></span>
                        <?php endif; ?>
                        <?php if ($percent !== null): ?>
                            <span class="sv-quota sv-server-meter" aria-hidden="true">
                                <span class="sv-quota-fill<?= $percent >= 90 ? ' is-over' : ($percent >= 75 ? ' is-warn' : '') ?>"
                                      style="width: <?= e((string) $percent) ?>%"></span>
                            </span>
                        <?php endif; ?>
                    </span>
                <?php endforeach; ?>

                <span class="sv-server-stat sv-server-network">
                    <span class="sv-server-stat-label"><?= e(t('monitor.peer_network')) ?></span>
                    <span class="sv-server-rate">
                        <span class="sv-server-note"><?= e(t('monitor.net_in_short')) ?></span>
                        <span class="sv-server-value"><?= e($rate($whole($values['net_rx'] ?? null))) ?></span>
                    </span>
                    <span class="sv-server-rate">
                        <span class="sv-server-note"><?= e(t('monitor.net_out_short')) ?></span>
                        <span class="sv-server-value"><?= e($rate($whole($values['net_tx'] ?? null))) ?></span>
                    </span>
                </span>
                <?= icon('chevron', 'sv-server-chevron text-body-secondary') ?>
            </summary>

            <div class="sv-server-details">
                <?php if ($status === null): ?>
                    <p class="small text-body-secondary mb-0"><?= e(t('monitor.peer_missing')) ?></p>
                <?php else: ?>
                    <?php
                    $metrics = [
                        'monitor.peer_load' => implode(' / ', array_map(
                            static fn (string $key): string => $number($values[$key] ?? null, 2), ['load1', 'load5', 'load15']
                        )),
                        'monitor.peer_cores' => $number($values['cores'] ?? null),
                        'monitor.peer_mem_available' => bytes_text($whole($values['mem_available'] ?? null)),
                        'monitor.peer_mem_cached' => bytes_text($whole($values['mem_cached'] ?? null)),
                        'monitor.peer_disk_free' => bytes_text($whole($values['disk_free'] ?? null)),
                        'monitor.swap' => $usage($whole($values['swap_used'] ?? null), $whole($values['swap_total'] ?? null)),
                        'monitor.peer_processes' => $number($values['processes'] ?? null),
                        'monitor.peer_uptime' => duration_text($whole($values['uptime'] ?? null)),
                    ];
                    ?>
                    <?php if (!$local || $available): ?>
                        <p class="small text-body-secondary mb-2">
                            <?= e(t($fresh || $local ? 'monitor.peer_measured' : 'monitor.peer_stale', [
                                'time' => date('Y-m-d H:i:s', $status['taken_at']),
                            ])) ?>
                        </p>
                    <?php endif; ?>
                    <dl class="sv-server-detail-grid small mb-0">
                        <?php foreach ($metrics as $label => $value): ?>
                            <div>
                                <dt class="fw-normal text-body-secondary"><?= e(t($label)) ?></dt>
                                <dd class="mb-0"><?= e($value) ?></dd>
                            </div>
                        <?php endforeach; ?>
                    </dl>
                    <?php if ($status['services'] !== []): ?>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <?php foreach ($status['services'] as $service): ?>
                                <span class="badge text-bg-<?= $service['running'] ? 'success' : 'secondary' ?> d-inline-flex align-items-center gap-1">
                                    <?= icon($service['running'] ? 'ok' : 'warn') ?><?= e($service['name']) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </details>
    <?php endforeach; ?>
</section>
