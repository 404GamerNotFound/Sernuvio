<?php
/**
 * Statistik einer Webseite aus Matomo.
 *
 * @var array<string, mixed> $website
 * @var array<string, mixed>|null $report  Analytics::report()
 * @var string|null $error
 * @var int $range  Tage
 * @var string|null $matomoLink  nur für Administratoren
 * @var array{last: int|null, error: string|null}|null $import  Importstand dieses Servers
 */
use Sernuvio\Core\Analytics;
use Sernuvio\Core\Chart;

$id = (int) $website['id'];
$zahl = static fn (mixed $wert): string => number_format((float) $wert, 0, ',', '.');
$dauer = static function (mixed $sekunden): string {
    $s = (int) $sekunden;

    return $s >= 60 ? intdiv($s, 60) . ' min ' . ($s % 60) . ' s' : $s . ' s';
};
$summe = $report['summary'] ?? [];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('analytics.title')) ?> · <?= e((string) $website['domain']) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('analytics.subtitle')) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <div class="btn-group" role="group" aria-label="<?= e(t('analytics.range')) ?>">
            <?php foreach (Analytics::RANGES as $tage): ?>
                <a class="btn btn-sm <?= $tage === $range ? 'btn-primary' : 'btn-outline-primary' ?>"
                   href="/websites/<?= $id ?>/statistik?range=<?= $tage ?>"><?= e(t('analytics.days', ['days' => $tage])) ?></a>
            <?php endforeach; ?>
        </div>
        <?php if ($matomoLink !== null): ?>
            <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1" href="<?= e($matomoLink) ?>" target="_blank" rel="noopener">
                <?= icon('external') ?><span><?= e(t('analytics.open_matomo')) ?></span>
            </a>
        <?php endif; ?>
        <a class="btn btn-sm sv-chip" href="/websites/<?= $id ?>"><?= e(t('analytics.back')) ?></a>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-secondary d-flex align-items-start gap-2">
        <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e($error) ?></div>
    </div>
<?php else: ?>
    <?php if ((int) ($summe['nb_visits'] ?? 0) === 0): ?>
        <?php
        $roh = $report['raw_visits'] ?? null;
        if (is_int($roh) && $roh > 0) {
            $hinweis = t('analytics.raw_pending', ['count' => $zahl($roh)]);
        } elseif ($import === null) {
            $hinweis = t('analytics.waiting_node');
        } elseif ($import['last'] === null) {
            $hinweis = t('analytics.waiting_first');
        } else {
            $hinweis = t('analytics.waiting_traffic', ['time' => date('d.m.Y H:i', $import['last'])]);
        }
        ?>
        <div class="alert alert-secondary d-flex align-items-start gap-2">
            <?= icon('info', 'mt-1 flex-shrink-0') ?>
            <div>
                <div><?= e($hinweis) ?></div>
                <div class="small text-secondary mt-1"><?= e(t('analytics.no_code')) ?></div>
                <?php if (!empty($import['error'])): ?>
                    <div class="small text-danger mt-1"><?= e(t('analytics.import_error', ['error' => (string) $import['error']])) ?></div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>
    <div class="row g-3 mb-4">
        <?php foreach ([
            ['nb_visits', 'analytics.visits', $zahl],
            // Eindeutige Besucher rechnet Matomo für Zeiträume nur auf Wunsch; Seiten je Besuch immer
            ['nb_actions_per_visit', 'analytics.visitors', static fn (mixed $w): string => number_format((float) $w, 1, ',', '.')],
            ['nb_actions', 'analytics.pageviews', $zahl],
            ['bounce_rate', 'analytics.bounce', static fn (mixed $w): string => (string) $w],
            ['avg_time_on_site', 'analytics.duration', $dauer],
        ] as [$feld, $text, $format]): ?>
            <div class="col-6 col-lg">
                <div class="card h-100">
                    <div class="card-body">
                        <div class="small text-secondary"><?= e(t($text)) ?></div>
                        <div class="h4 mb-0"><?= isset($summe[$feld]) ? e($format($summe[$feld])) : '–' ?></div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php
    $tage = is_array($report['days'] ?? null) ? $report['days'] : [];
    $achse = array_map(static fn (string $d): string => date('d.m.', (int) strtotime($d)), array_keys($tage));
    $werte = static fn (string $feld): array => array_map(static fn (mixed $tag): ?float => is_array($tag) ? (float) ($tag[$feld] ?? 0) : 0.0, array_values($tage));
    ?>
    <div class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('analytics.chart')) ?></div>
        <div class="card-body">
            <?= Chart::lines([
                ['label' => t('analytics.visits'), 'color' => 'var(--bs-primary)', 'values' => $werte('nb_visits'), 'fill' => true],
                ['label' => t('analytics.pageviews'), 'color' => 'var(--bs-info)', 'values' => $werte('nb_actions')],
            ], $achse, ['format' => 'number']) ?>
            <div class="small text-secondary mt-2 d-flex flex-wrap gap-3">
                <span class="text-primary"><?= e(t('analytics.visits')) ?></span>
                <span class="text-info"><?= e(t('analytics.pageviews')) ?></span>
            </div>
        </div>
    </div>

    <div class="row g-3">
        <?php foreach ([
            ['pages', 'analytics.top_pages', 'label', 'nb_hits'],
            ['referrers', 'analytics.top_referrers', 'label', 'nb_visits'],
            ['channels', 'analytics.channels', 'label', 'nb_visits'],
            ['browsers', 'analytics.browsers', 'label', 'nb_visits'],
            ['devices', 'analytics.devices', 'label', 'nb_visits'],
            ['downloads', 'analytics.downloads', 'label', 'nb_hits'],
        ] as [$schluessel, $titel, $name, $wert]): ?>
            <div class="col-12 col-xl-6">
                <div class="card h-100">
                    <div class="card-header bg-transparent fw-medium"><?= e(t($titel)) ?></div>
                    <?php $zeilen = is_array($report[$schluessel] ?? null) ? $report[$schluessel] : []; ?>
                    <?php if ($zeilen === []): ?>
                        <div class="card-body small text-secondary"><?= e(t('analytics.empty')) ?></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <tbody>
                                <?php foreach ($zeilen as $zeile): ?>
                                    <tr>
                                        <td class="text-break small"><?= e((string) ($zeile[$name] ?? '')) ?></td>
                                        <td class="text-end small text-nowrap"><?= e($zahl($zeile[$wert] ?? 0)) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="small text-secondary mt-3"><?= e(t('analytics.footnote')) ?></p>
<?php endif; ?>
