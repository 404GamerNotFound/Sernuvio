<?php
/**
 * Verbrauch einer Webseite: Belegung, Grenzen, Traffic.
 *
 * @var array<string, mixed> $website
 * @var array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}> $state
 * @var array<string, mixed> $usage
 * @var list<array<string, mixed>> $trafficDays
 * @var string $trafficStatus
 * @var bool $isAdmin
 * @var bool $quotasEnabled
 */
use Sernuvio\Core\Chart;

$id = (int) $website['id'];

/** Ein Balken mit Beschriftung. Ohne Grenze wird nur die Zahl gezeigt. */
$balken = static function (array $eintrag, string $label, bool $bytes, string $note = ''): string {
    $anteil = $eintrag['percent'];
    $ton = $eintrag['over'] ? ' is-over' : ($eintrag['warn'] ? ' is-warn' : '');
    $wert = $bytes ? bytes_text($eintrag['used']) : (string) $eintrag['used'];
    $grenze = $eintrag['limit'] > 0
        ? ($bytes ? bytes_text($eintrag['limit']) : (string) $eintrag['limit'])
        : t('quota.unlimited');

    $html = '<div class="mb-3">'
        . '<div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2">'
        . '<span class="fw-medium">' . e($label) . '</span>'
        . '<span class="small text-secondary">' . e($wert) . ' / ' . e($grenze)
        . ($anteil === null ? '' : ' · ' . e(round($anteil) . ' %')) . '</span>'
        . '</div>';

    if ($anteil !== null) {
        $html .= '<div class="sv-quota mt-1"><div class="sv-quota-fill' . $ton
            . '" style="width: ' . max(1, (int) round(min(100, $anteil))) . '%"></div></div>';
    }

    if ($note !== '') {
        $html .= '<div class="small text-secondary mt-1">' . e($note) . '</div>';
    }

    return $html . '</div>';
};

$ueberschritten = array_keys(array_filter($state, static fn (array $e): bool => $e['over']));
?>
<?php if ($quotasEnabled && $ueberschritten !== []): ?>
    <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div class="fw-medium"><?= e(t('quota.over_title')) ?></div>
            <div class="small">
                <?= e(t('quota.over_list', [
                    'names' => implode(', ', array_map(static fn (string $d): string => t('quota.' . $d), $ueberschritten)),
                ])) ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('disk', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('quota.usage_title')) ?></span>
        </span>
        <span class="small text-secondary d-flex align-items-center gap-2">
            <?php if ($usage['measured_at'] !== null): ?>
                <span><?= e(t('quota.measured_at', ['time' => (string) $usage['measured_at']])) ?></span>
            <?php else: ?>
                <span><?= e(t('quota.never_measured')) ?></span>
            <?php endif; ?>
            <?php if ($isAdmin): ?>
                <form method="post" action="/websites/<?= $id ?>/quotas/measure" class="d-inline">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2">
                        <?= icon('refresh') ?><?= e(t('quota.measure_now')) ?>
                    </button>
                </form>
            <?php endif; ?>
        </span>
    </div>
    <div class="card-body">
        <div class="row g-4">
            <div class="col-12 col-lg-6">
                <?= $balken($state['disk'], t('quota.disk'), true,
                    t('quota.files_note', ['count' => (int) $usage['disk_files']])) ?>
                <?= $balken($state['databases'], t('quota.databases'), true) ?>
                <?= $balken($state['traffic'], t('quota.traffic'), true,
                    t('quota.traffic_note', [
                        'month' => (string) $usage['month'],
                        'requests' => number_format((int) $usage['requests'], 0, ',', '.'),
                    ])) ?>
            </div>
            <div class="col-12 col-lg-6">
                <?= $balken($state['db_count'], t('quota.db_count'), false) ?>
                <?= $balken($state['credentials'], t('quota.credentials'), false) ?>
                <?= $balken($state['tasks'], t('quota.tasks'), false) ?>
                <?php $jetzt = \Sernuvio\Core\SiteLimits::usage($website); if ($jetzt !== null): ?>
                    <div class="mb-3">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <span class="fw-medium"><?= e(t('limits.memory_now')) ?></span><span class="small text-secondary"><?= e(bytes_text($jetzt['memory'])) ?></span>
                        </div>
                        <?php if ($jetzt['killed'] > 0): ?><div class="small text-warning-emphasis"><?= e(t('limits.killed', ['count' => $jetzt['killed']])) ?></div><?php endif; ?>
                        <?php if ($jetzt['throttled'] >= 10): ?><div class="small text-warning-emphasis"><?= e(t('limits.throttled', ['percent' => (string) (int) round($jetzt['throttled'])])) ?></div><?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ((int) $usage['backups'] > 0): ?>
                    <div class="small text-secondary">
                        <?= e(t('quota.backups_note', ['size' => bytes_text((int) $usage['backups'])])) ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('activity', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('quota.traffic_chart')) ?></span>
    </div>
    <div class="card-body">
        <?php if ($trafficStatus !== 'ready'): ?>
            <p class="text-secondary <?= $trafficDays === [] ? 'mb-0' : 'mb-3' ?>">
                <?= e(match ($trafficStatus) {
                    'disabled' => t('quota.traffic_disabled'),
                    'invalid' => t('quota.traffic_invalid'),
                    'missing' => t('quota.traffic_missing'),
                    'unreadable' => t('quota.traffic_unreadable'),
                    default => t('quota.traffic_empty'),
                }) ?>
            </p>
        <?php endif; ?>
        <?php if ($trafficDays === [] && $trafficStatus === 'ready'): ?>
            <p class="text-secondary mb-0"><?= e(t('quota.traffic_empty')) ?></p>
        <?php elseif ($trafficDays !== []): ?>
            <?= Chart::bars(array_map(static function (array $zeile): array {
                return [
                    'label' => date('d.m.', strtotime((string) $zeile['day'])),
                    'value' => (float) $zeile['bytes'],
                    'title' => date('d.m.Y', strtotime((string) $zeile['day'])) . ': '
                        . bytes_text((int) $zeile['bytes']) . ', '
                        . (int) $zeile['requests'] . ' ' . t('monitor.requests_short'),
                ];
            }, $trafficDays), ['format' => 'bytes']) ?>
            <div class="small text-secondary mt-2">
                <?= e(t('quota.traffic_chart_note')) ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($isAdmin && $quotasEnabled): ?>
    <div class="card">
        <div class="card-header bg-transparent d-flex align-items-center gap-2">
            <?= icon('shield', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('quota.limits_title')) ?></span>
        </div>
        <div class="card-body">
            <form method="post" action="/websites/<?= $id ?>/quotas">
                <?= csrf_field() ?>
                <div class="row g-3">
                    <?php foreach ([
                        ['quota_disk_mb', 'quota.disk', true],
                        ['quota_db_mb', 'quota.databases', true],
                        ['quota_traffic_mb', 'quota.traffic', true],
                        ['quota_databases', 'quota.db_count', false],
                        ['quota_credentials', 'quota.credentials', false],
                        ['quota_tasks', 'quota.tasks', false],
                    ] as [$feld, $label, $inMb]): ?>
                        <div class="col-6 col-lg-4">
                            <label class="form-label" for="sv-<?= e($feld) ?>">
                                <?= e(t($label)) ?>
                                <span class="text-secondary small">
                                    <?= e($inMb ? t('quota.in_mb') : t('quota.in_count')) ?>
                                </span>
                            </label>
                            <input type="number" class="form-control" id="sv-<?= e($feld) ?>"
                                   name="<?= e($feld) ?>" min="0" step="1"
                                   value="<?= (int) ($website[$feld] ?? 0) ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php $getrennt = $website['hosting_server_id'] !== null || \Sernuvio\Core\SiteIsolation::enabled($website); if ($getrennt): ?>
                    <div class="row g-3 mt-0">
                        <?php foreach (['quota_cpu_percent' => 'limits.cpu', 'quota_memory_mb' => 'limits.memory'] as $feld => $label): ?>
                            <div class="col-6 col-lg-4">
                                <label class="form-label" for="sv-<?= e($feld) ?>"><?= e(t($label)) ?></label>
                                <input type="number" class="form-control" id="sv-<?= e($feld) ?>" name="<?= e($feld) ?>" min="0" step="1"
                                       value="<?= e((string) ($website[$feld] ?? '')) ?>" placeholder="<?= e(t('app.from_plan')) ?>">
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-text"><?= e(t('limits.hint')) ?> <?= e(t(\Sernuvio\Core\SiteLimits::diskEnforced() ? 'limits.disk_enforced' : 'limits.disk_not_enforced')) ?></div>
                <?php endif; ?>
                <div class="mt-3">
                    <label class="form-label" for="sv-traffic-action"><?= e(t('quota.traffic_action')) ?></label>
                    <?php $aktion = (string) ($website['traffic_action'] ?? 'none'); ?>
                    <select class="form-select" id="sv-traffic-action" name="traffic_action">
                        <option value="none"<?= $aktion === 'none' ? ' selected' : '' ?>><?= e(t('quota.traffic_action_none')) ?></option>
                        <option value="suspend"<?= $aktion === 'suspend' ? ' selected' : '' ?>><?= e(t('quota.traffic_action_suspend')) ?></option>
                    </select>
                    <div class="form-text"><?= e(t('quota.traffic_action_hint')) ?></div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                    <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2">
                        <?= icon('check') ?><?= e(t('common.save')) ?>
                    </button>
                    <span class="small text-secondary"><?= e(t('quota.zero_hint')) ?></span>
                </div>
            </form>
            <p class="small text-secondary mt-3 mb-0"><?= e(t('quota.enforce_hint')) ?></p>
        </div>
    </div>
<?php endif; ?>
