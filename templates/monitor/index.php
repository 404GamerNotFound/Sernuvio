<?php
/**
 * Leistung des Servers: Momentaufnahme, Verlauf, Traffic.
 *
 * @var bool $available
 * @var array<string, mixed> $topology
 * @var array<string, mixed> $current
 * @var list<array{id: string, name: string, running: bool}> $services
 * @var list<array<string, mixed>> $history
 * @var string $range
 * @var list<string> $ranges
 * @var string $diskPath
 * @var list<array<string, mixed>> $trafficDays
 * @var list<array<string, mixed>> $trafficSites
 * @var string $month
 * @var int $sampleMinutes
 * @var int $samples
 */
use Sernuvio\Core\Chart;
use Sernuvio\Core\View;

/** Eine Spalte aus dem Verlauf holen, mit Umrechnung. */
$spalte = static function (string $feld, ?callable $um = null) use ($history): array {
    $aus = [];

    foreach ($history as $zeile) {
        $wert = $zeile[$feld];
        $aus[] = $wert === null ? null : ($um === null ? (float) $wert : $um((float) $wert));
    }

    return $aus;
};

$zeitachse = array_map(
    static fn (array $z): string => date($range === '1h' || $range === '24h' ? 'H:i' : 'd.m.', strtotime((string) $z['taken_at'])),
    $history
);

$mem = $current['memory'] ?? null;
$disk = $current['disk'] ?? null;
$load = $current['load'] ?? null;

$memProzent = percent_of($mem['used'] ?? null, $mem['total'] ?? null);
$diskProzent = percent_of($disk['used'] ?? null, $disk['total'] ?? null);
$cpu = $current['cpu_percent'];
$hasPeers = $topology['peers'] !== [];

$ton = static fn (?float $prozent): string => $prozent === null
    ? ''
    : ($prozent >= 90 ? ' is-over' : ($prozent >= 75 ? ' is-warn' : ''));

$kacheln = [
    [
        'label' => t('monitor.cpu'),
        'value' => $cpu === null ? '—' : $cpu . ' %',
        'note' => $load === null
            ? t('monitor.no_load')
            : t('monitor.load_note', [
                'load' => number_format((float) $load['load1'], 2, ',', '.'),
                'cores' => (int) $load['cores'],
            ]),
        'percent' => $cpu,
        'show_percent' => false,
        'spark' => $spalte('cpu_percent'),
        'color' => 'var(--bs-primary)',
    ],
    [
        'label' => t('monitor.memory'),
        'value' => bytes_text($mem['used'] ?? null),
        'note' => t('monitor.of_total', ['total' => bytes_text($mem['total'] ?? null)]),
        'percent' => $memProzent,
        'spark' => $spalte('mem_used'),
        'color' => 'var(--bs-success)',
    ],
    [
        'label' => t('monitor.disk'),
        'value' => bytes_text($disk['used'] ?? null),
        'note' => t('monitor.of_total', ['total' => bytes_text($disk['total'] ?? null)]),
        'percent' => $diskProzent,
        'spark' => $spalte('disk_used'),
        'color' => 'var(--bs-info)',
    ],
    [
        'label' => t('monitor.network'),
        'value' => bytes_text($current['net_tx'] ?? null, 1) . '/s',
        'note' => t('monitor.net_in', ['value' => bytes_text($current['net_rx'] ?? null, 1) . '/s']),
        'percent' => null,
        'spark' => $spalte('net_tx'),
        'color' => 'var(--bs-warning)',
    ],
];
?>
<?php if (!$available): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e(t('monitor.unavailable')) ?></div>
            <div class="small"><?= e(t('monitor.unavailable_hint')) ?></div>
        </div>
    </div>
<?php endif; ?>

<?php if ($hasPeers): ?>
    <?= View::partial('monitor/peers', [
        'topology' => $topology,
        'current' => $current,
        'services' => $services,
        'available' => $available,
    ]) ?>
<?php else: ?>
<div class="row g-3 mb-3">
    <?php foreach ($kacheln as $kachel): ?>
        <div class="col-6 col-xl-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="d-flex align-items-baseline justify-content-between gap-2">
                        <span class="text-secondary small"><?= e($kachel['label']) ?></span>
                        <?php if ($kachel['percent'] !== null && ($kachel['show_percent'] ?? true)): ?>
                            <span class="small text-secondary"><?= e(round($kachel['percent']) . ' %') ?></span>
                        <?php endif; ?>
                    </div>
                    <div class="sv-metric-value mt-1"><?= e($kachel['value']) ?></div>
                    <div class="sv-metric-note"><?= e($kachel['note']) ?></div>
                    <?php if ($kachel['percent'] !== null): ?>
                        <div class="sv-quota mt-2">
                            <div class="sv-quota-fill<?= e($ton($kachel['percent'])) ?>"
                                 style="width: <?= e((string) max(1, (int) round($kachel['percent']))) ?>%"></div>
                        </div>
                    <?php else: ?>
                        <div class="mt-2"><?= Chart::spark($kachel['spark'], $kachel['color'], 28) ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<div class="card mb-3">
    <div class="card-body d-flex flex-wrap align-items-center gap-3">
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <?php foreach ($services as $dienst): ?>
                <span class="badge text-bg-<?= $dienst['running'] ? 'success' : 'secondary' ?> d-inline-flex align-items-center gap-1">
                    <?= icon($dienst['running'] ? 'ok' : 'warn') ?><?= e($dienst['name']) ?>
                </span>
            <?php endforeach; ?>
        </div>
        <div class="ms-auto d-flex flex-wrap align-items-center gap-3 small text-secondary">
            <span><?= e(t('monitor.uptime', ['value' => duration_text($current['uptime'] ?? null)])) ?></span>
            <span><?= e(t('monitor.processes', ['count' => (int) ($current['processes'] ?? 0)])) ?></span>
            <form method="post" action="/monitor/sample" class="d-inline">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('refresh') ?><?= e(t('monitor.sample_now')) ?>
                </button>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
    <h2 class="h6 mb-0"><?= e($hasPeers ? t('monitor.local_history') : t('monitor.history')) ?></h2>
    <div class="btn-group btn-group-sm" role="group">
        <?php foreach ($ranges as $wert): ?>
            <a class="btn <?= $range === $wert ? 'btn-primary' : 'sv-chip' ?>"
               href="/monitor?range=<?= e($wert) ?>"><?= e(t('monitor.range_' . $wert)) ?></a>
        <?php endforeach; ?>
    </div>
</div>

<?php if ($history === []): ?>
    <div class="card mb-3">
        <div class="card-body">
            <p class="text-secondary mb-0">
                <?= e(t('monitor.history_empty', ['minutes' => $sampleMinutes])) ?>
            </p>
        </div>
    </div>
<?php else: ?>
    <div class="row g-3 mb-3">
        <div class="col-12 col-xxl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon('dashboard', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('monitor.chart_cpu')) ?></span>
                </div>
                <div class="card-body">
                    <?= Chart::lines([
                        ['label' => t('monitor.cpu'), 'color' => 'var(--bs-primary)',
                            'values' => $spalte('cpu_percent'), 'fill' => true],
                    ], $zeitachse, ['format' => 'percent', 'max' => 100]) ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-xxl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon('stack', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('monitor.chart_load')) ?></span>
                </div>
                <div class="card-body">
                    <?= Chart::lines([
                        ['label' => '1', 'color' => 'var(--bs-primary)', 'values' => $spalte('load1')],
                        ['label' => '5', 'color' => 'var(--bs-info)', 'values' => $spalte('load5')],
                        ['label' => '15', 'color' => 'var(--bs-secondary)', 'values' => $spalte('load15')],
                    ], $zeitachse, ['format' => 'number']) ?>
                    <div class="small text-secondary mt-2 d-flex flex-wrap gap-3">
                        <span class="text-primary">1 min</span>
                        <span class="text-info">5 min</span>
                        <span class="text-secondary">15 min</span>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-xxl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon('disk', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('monitor.chart_memory')) ?></span>
                </div>
                <div class="card-body">
                    <?= Chart::lines([
                        ['label' => t('monitor.memory'), 'color' => 'var(--bs-success)',
                            'values' => $spalte('mem_used'), 'fill' => true],
                        ['label' => t('monitor.swap'), 'color' => 'var(--bs-danger)',
                            'values' => $spalte('swap_used')],
                    ], $zeitachse, ['format' => 'bytes']) ?>
                    <div class="small text-secondary mt-2">
                        <?= e(t('monitor.swap_note', [
                            'used' => bytes_text($current['memory']['swap_used'] ?? null),
                            'total' => bytes_text($current['memory']['swap_total'] ?? null),
                        ])) ?>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-12 col-xxl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon('external', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('monitor.chart_network')) ?></span>
                </div>
                <div class="card-body">
                    <?= Chart::lines([
                        ['label' => t('monitor.net_out_short'), 'color' => 'var(--bs-warning)',
                            'values' => $spalte('net_tx'), 'fill' => true],
                        ['label' => t('monitor.net_in_short'), 'color' => 'var(--bs-info)',
                            'values' => $spalte('net_rx')],
                    ], $zeitachse, ['format' => 'rate']) ?>
                    <div class="small text-secondary mt-2 d-flex flex-wrap gap-3">
                        <span class="text-warning"><?= e(t('monitor.net_out_short')) ?></span>
                        <span class="text-info"><?= e(t('monitor.net_in_short')) ?></span>
                    </div>
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-12 col-xxl-7">
        <div class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('logs', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('monitor.traffic_days')) ?></span>
            </div>
            <div class="card-body">
                <?php if ($trafficDays === []): ?>
                    <p class="text-secondary mb-0"><?= e(t('monitor.traffic_empty')) ?></p>
                <?php else: ?>
                    <?= Chart::bars(array_map(static function (array $zeile): array {
                        return [
                            'label' => date('d.m.', strtotime((string) $zeile['day'])),
                            'value' => (float) $zeile['bytes'],
                            'title' => date('d.m.Y', strtotime((string) $zeile['day'])) . ': '
                                . bytes_text((int) $zeile['bytes']) . ', '
                                . (int) $zeile['requests'] . ' ' . t('monitor.requests_short'),
                        ];
                    }, $trafficDays), ['format' => 'bytes']) ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-12 col-xxl-5">
        <div class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('websites', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('monitor.traffic_sites', ['month' => $month])) ?></span>
            </div>
            <?php if ($trafficSites === []): ?>
                <div class="card-body">
                    <p class="text-secondary mb-0"><?= e(t('monitor.traffic_empty')) ?></p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th><?= e(t('websites.title')) ?></th>
                                <th class="text-end"><?= e(t('monitor.requests')) ?></th>
                                <th class="text-end"><?= e(t('monitor.traffic')) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($trafficSites as $zeile): ?>
                                <tr>
                                    <td>
                                        <a href="/websites/<?= (int) $zeile['website_id'] ?>">
                                            <?= e((string) $zeile['name']) ?>
                                        </a>
                                        <span class="d-block small text-secondary sv-mono">
                                            <?= e((string) $zeile['domain']) ?>
                                        </span>
                                    </td>
                                    <td class="text-end">
                                        <?= e(number_format((int) $zeile['requests'], 0, ',', '.')) ?>
                                        <?php if ((int) $zeile['errors'] > 0): ?>
                                            <span class="d-block small text-danger">
                                                <?= e(t('monitor.errors', ['count' => (int) $zeile['errors']])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end sv-mono"><?= e(bytes_text((int) $zeile['bytes'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<p class="small text-secondary mt-3 mb-0">
    <?= e(t('monitor.footnote', ['minutes' => $sampleMinutes, 'count' => $samples])) ?>
</p>
