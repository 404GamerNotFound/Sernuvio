<?php
/**
 * Auswertung des Zugriffsprotokolls.
 *
 * @var array<string, mixed> $website
 * @var ?array<string, mixed> $stats
 * @var bool $readable
 * @var int $mb
 * @var string $base   Adresse der Protokolle (für Webseiten auf einem Hosting-Knoten /websites/{id}/hosting/logs)
 */
$id = (int) $website['id'];
$base ??= '/websites/' . $id . '/logs';

$zahl = static fn (int $n): string => number_format($n, 0, ',', '.');
$prozent = static fn (int $wert, int $max): int => $max > 0 ? (int) round($wert / $max * 100) : 0;
$menge = static function (int $bytes): string {
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }

    return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
};
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="min-w-0">
        <h1 class="h4 mb-1"><?= e(t('logs.stats_title')) ?></h1>
        <p class="text-secondary mb-0 small"><?= e(t('logs.stats_note', ['mb' => $mb])) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="<?= e($base) ?>?file=access">
            <?= icon('logs') ?><span><?= e(t('logs.title')) ?></span>
        </a>
        <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/websites/<?= $id ?>">
            <?= icon('back') ?><span><?= e((string) $website['name']) ?></span>
        </a>
    </div>
</div>

<?php if (!$readable || $stats === null): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('logs.stats_unreadable')) ?></div>
    </div>
<?php elseif ($stats['requests'] === 0): ?>
    <div class="alert alert-info d-flex align-items-start gap-2" role="status">
        <?= icon('info', 'mt-1 flex-shrink-0') ?>
        <div><?= e(t('logs.stats_empty')) ?></div>
    </div>
<?php else: ?>
    <?php
    $fehler = (int) $stats['classes']['4xx'] + (int) $stats['classes']['5xx'];
    $anfragen = (int) $stats['requests'];
    $tagMax = $stats['days'] === [] ? 0 : max($stats['days']);
    ?>
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-secondary small"><?= e(t('logs.stats_requests')) ?></div>
            <div class="h4 mb-0"><?= e($zahl($anfragen)) ?></div>
        </div></div></div>
        <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-secondary small"><?= e(t('logs.stats_transfer')) ?></div>
            <div class="h4 mb-0"><?= e($menge((int) $stats['bytes'])) ?></div>
        </div></div></div>
        <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-secondary small"><?= e(t('logs.stats_errors')) ?></div>
            <div class="h4 mb-0"><?= e($zahl($fehler)) ?></div>
            <div class="small text-secondary"><?= e($prozent($fehler, $anfragen)) ?> %</div>
        </div></div></div>
        <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
            <div class="text-secondary small">2xx / 3xx / 4xx / 5xx</div>
            <div class="sv-mono small"><?= e($zahl((int) $stats['classes']['2xx'])) ?> / <?= e($zahl((int) $stats['classes']['3xx'])) ?> / <?= e($zahl((int) $stats['classes']['4xx'])) ?> / <?= e($zahl((int) $stats['classes']['5xx'])) ?></div>
        </div></div></div>
    </div>

    <div class="row g-4">
        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent fw-medium"><?= e(t('logs.stats_days')) ?></div>
                <div class="card-body">
                    <?php foreach ($stats['days'] as $tag => $n): ?>
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <span class="sv-mono small" style="width: 6.5rem"><?= e((string) $tag) ?></span>
                            <div class="progress flex-grow-1" style="height: 8px">
                                <div class="progress-bar" style="width: <?= (int) $prozent((int) $n, $tagMax) ?>%"></div>
                            </div>
                            <span class="small" style="width: 5rem; text-align: right"><?= e($zahl((int) $n)) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent fw-medium"><?= e(t('logs.stats_codes')) ?></div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th><?= e(t('logs.stats_col_value')) ?></th><th class="text-end"><?= e(t('logs.stats_col_count')) ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($stats['codes'] as $code => $n): ?>
                                <tr><td class="sv-mono"><?= e((string) $code) ?></td><td class="text-end"><?= e($zahl((int) $n)) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent fw-medium"><?= e(t('logs.stats_paths')) ?></div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th><?= e(t('logs.stats_col_value')) ?></th><th class="text-end"><?= e(t('logs.stats_col_count')) ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($stats['paths'] as $pfad => $n): ?>
                                <tr><td class="sv-mono small text-break"><?= e((string) $pfad) ?></td><td class="text-end"><?= e($zahl((int) $n)) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="col-12 col-xl-6">
            <div class="card h-100">
                <div class="card-header bg-transparent fw-medium"><?= e(t('logs.stats_ips')) ?></div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th><?= e(t('logs.stats_col_value')) ?></th><th class="text-end"><?= e(t('logs.stats_col_count')) ?></th></tr></thead>
                        <tbody>
                            <?php foreach ($stats['ips'] as $ip => $n): ?>
                                <tr><td class="sv-mono small"><?= e((string) $ip) ?></td><td class="text-end"><?= e($zahl((int) $n)) ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if (($stats['errors'] ?? []) !== []): ?>
            <div class="col-12">
                <div class="card">
                    <div class="card-header bg-transparent fw-medium"><?= e(t('logs.stats_error_paths')) ?></div>
                    <div class="card-body pb-0"><p class="small text-secondary mb-2"><?= e(t('logs.stats_error_paths_hint')) ?></p></div>
                    <div class="card-body p-0">
                        <table class="table table-sm mb-0">
                            <thead><tr>
                                <th style="width: 6rem"><?= e(t('logs.stats_col_code')) ?></th>
                                <th><?= e(t('logs.stats_col_path')) ?></th>
                                <th class="text-end"><?= e(t('logs.stats_col_count')) ?></th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($stats['errors'] as $fehler): ?>
                                    <?php $code = (int) $fehler['code']; ?>
                                    <tr>
                                        <td><span class="badge text-bg-<?= $code >= 500 ? 'danger' : ($code === 404 ? 'secondary' : 'warning') ?> sv-mono"><?= e((string) $code) ?></span></td>
                                        <td class="sv-mono small text-break"><?= e((string) $fehler['path']) ?></td>
                                        <td class="text-end"><?= e($zahl((int) $fehler['count'])) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>
