<?php
declare(strict_types=1);

use Sernuvio\Core\ServerOverview;
use Sernuvio\Core\Translator;

$serverCount = count($overview['servers']);
$resources = [
    'cpu' => t('monitor.cpu'),
    'memory' => t('dashboard.ram'),
    'disk' => t('dashboard.disk'),
];
$percentText = static fn (?float $value): string => $value === null
    ? '—' : number_format($value, 1, Translator::locale() === 'en' ? '.' : ',', '') . ' %';
$capacityText = static fn (int|float $value): string => is_int($value) ? bytes_text($value) : '—';
?>
<section class="card mb-4" aria-labelledby="dashboard-server-title">
    <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2 py-3">
        <div>
            <h2 class="h5 mb-1" id="dashboard-server-title"><?= e(t('dashboard.server_title')) ?></h2>
            <p class="small text-body-secondary mb-0"><?= e(t('dashboard.server_coverage', [
                'current' => $overview['current'],
                'total' => $serverCount,
            ])) ?></p>
        </div>
        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
           href="/monitor<?= $serverCount > 1 ? '#sync-peer-metrics' : '' ?>">
            <?= e(t('dashboard.server_details')) ?> <?= icon('chevron') ?>
        </a>
    </div>

    <div class="card-body">
        <div class="row row-cols-1 row-cols-sm-3 g-3 mb-4">
            <?php foreach ($resources as $key => $label): ?>
                <?php
                $total = $overview['totals'][$key];
                $percent = $total['percent'];
                $isCpu = $key === 'cpu';
                ?>
                <div class="col">
                    <div class="h-100 bg-body-tertiary border rounded-3 p-3">
                        <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-1">
                            <h3 class="small fw-semibold mb-0"><?= e($key === 'disk' ? t('dashboard.website_storage') : $label) ?></h3>
                            <?php if ($total['count'] < $serverCount): ?>
                                <span class="small text-body-secondary"><?= e(t('dashboard.resource_coverage', [
                                    'current' => $total['count'],
                                    'total' => $serverCount,
                                ])) ?></span>
                            <?php endif; ?>
                        </div>
                        <?php if ($percent === null): ?>
                            <div class="sv-metric-value mt-1">—</div>
                            <p class="small text-body-secondary mb-0"><?= e(t('dashboard.no_current_readings')) ?></p>
                        <?php else: ?>
                            <div class="sv-metric-value mt-1"><?= e($isCpu
                                ? $percentText($percent) : $capacityText($total['total'] - $total['used'])) ?></div>
                            <p class="small text-body-secondary mb-2"><?= e($isCpu
                                ? t('dashboard.cpu_capacity', ['cores' => $total['total']])
                                : t('dashboard.capacity_free', [
                                    'total' => $capacityText($total['total']),
                                    'percent' => $percentText($percent),
                                ])) ?></p>
                            <div class="sv-quota" aria-hidden="true">
                                <div class="sv-quota-fill" style="width: <?= e((string) $percent) ?>%"></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <div class="row g-4">
            <div class="col-xl-7">
                <h3 class="h6 mb-2"><?= e(t('dashboard.server_utilization')) ?></h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="small">
                            <tr>
                                <th scope="col"><?= e(t('monitor.server_column')) ?></th>
                                <?php foreach ($resources as $label): ?>
                                    <th scope="col" class="text-end"><?= e($label) ?></th>
                                <?php endforeach; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($overview['servers'] as $server): ?>
                                <tr>
                                    <th scope="row" class="py-2">
                                        <span class="d-block fw-medium text-break"><?= e($server['name']) ?></span>
                                        <span class="d-flex flex-wrap gap-1 small fw-normal text-body-secondary">
                                            <?php if ($server['local']): ?>
                                                <span><?= e(t('website_sync.this_server')) ?></span>
                                                <span aria-hidden="true">·</span>
                                            <?php endif; ?>
                                            <span class="<?= $server['state'] === 'stale' ? 'text-warning-emphasis' : '' ?>">
                                                <?= e(t('monitor.readings_' . $server['state'])) ?>
                                            </span>
                                        </span>
                                    </th>
                                    <?php foreach ($server['percent'] as $resource => $percent): ?>
                                        <?php $tone = match (true) {
                                            $percent === null => 'text-body-secondary',
                                            $percent >= ServerOverview::CRITICAL_PERCENT => 'fw-semibold text-danger-emphasis',
                                            $percent >= ServerOverview::WARNING_PERCENT => 'fw-semibold text-warning-emphasis',
                                            default => '',
                                        }; ?>
                                        <td class="text-end text-nowrap">
                                            <span class="<?= e($tone) ?>"><?= e($percentText($percent)) ?></span>
                                            <?php if (isset($server['free'][$resource])): ?>
                                                <span class="d-block small text-body-secondary">
                                                    <?= e(t('dashboard.server_free', ['space' => bytes_text($server['free'][$resource])])) ?>
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="col-xl-5">
                <h3 class="h6 mb-2"><?= e(t('dashboard.bottlenecks')) ?></h3>
                <?php if ($overview['alerts'] === []): ?>
                    <div class="d-flex align-items-start gap-2 small border rounded-3 p-3">
                        <?php if ($overview['current'] > 0): ?>
                            <?= icon('ok', 'text-success-emphasis flex-shrink-0 mt-1') ?>
                            <?= e(t('dashboard.no_bottlenecks')) ?>
                        <?php else: ?>
                            <?= e(t('dashboard.no_current_readings')) ?>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <ul class="list-group">
                        <?php foreach (array_slice($overview['alerts'], 0, 4) as $alert): ?>
                            <?php $critical = $alert['percent'] >= ServerOverview::CRITICAL_PERCENT; ?>
                            <li class="list-group-item d-flex align-items-start justify-content-between gap-2 small">
                                <span class="text-break">
                                    <span class="fw-medium"><?= e($alert['name']) ?></span>
                                    <span class="d-block text-body-secondary"><?= e($resources[$alert['resource']]) ?></span>
                                </span>
                                <span class="text-end flex-shrink-0">
                                    <span class="d-block fw-semibold text-<?= $critical ? 'danger' : 'warning' ?>-emphasis">
                                        <?= e($percentText($alert['percent'])) ?>
                                    </span>
                                    <span class="text-body-secondary"><?= e(t($critical ? 'dashboard.usage_critical' : 'dashboard.usage_high')) ?></span>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php if (count($overview['alerts']) > 4): ?>
                        <p class="small text-body-secondary mt-2 mb-0">
                            <?= e(t('dashboard.more_alerts', ['count' => count($overview['alerts']) - 4])) ?>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
