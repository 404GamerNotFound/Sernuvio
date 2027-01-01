<?php
declare(strict_types=1);

/**
 * Wohin Speicherplatz, Arbeitsspeicher und Prozessor gehen: drei Reiter, darunter je ein Flussbild.
 *
 * @var array<string, array{groups: list<array<string, mixed>>, total: float, at: int, unit: string}> $flow
 * @var ?array<string, mixed> $server  dieser Server aus ServerOverview; null bei Kunden
 */
use Sernuvio\Core\Sankey;
use Sernuvio\Core\ServerOverview;
use Sernuvio\Core\Translator;

$prozent = static fn (?float $w): string => $w === null ? '—' : number_format($w, 1, Translator::locale() === 'en' ? '.' : ',', '') . ' %';
$werte = $server['values'] ?? [];
$kerne = max(1, (int) ($werte['cores'] ?? 1));
$reiter = [
    'disk' => ['disk', t('dashboard.disk'), 'disk', isset($werte['disk_used'], $werte['disk_total'])
        ? t('flow.of', ['used' => bytes_text((int) $werte['disk_used']), 'total' => bytes_text((int) $werte['disk_total'])]) : ''],
    'memory' => ['stack', t('dashboard.ram'), 'memory', isset($werte['mem_used'], $werte['mem_total'])
        ? t('flow.of', ['used' => bytes_text((int) $werte['mem_used']), 'total' => bytes_text((int) $werte['mem_total'])]) : ''],
    'cpu' => ['activity', t('monitor.cpu'), 'cpu', isset($werte['cores']) ? t('flow.cores', ['count' => $kerne]) : ''],
];
if ($server === null) {
    $reiter = array_intersect_key($reiter, $flow);
}
$aktiv = array_key_first(array_intersect_key($reiter, $flow)) ?? 'disk';
?>
<section class="card h-100" aria-labelledby="sv-flow-title">
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-baseline gap-2 mb-3">
            <h2 class="h6 mb-0 flex-grow-1" id="sv-flow-title"><?= e(t($server === null ? 'flow.title_own' : 'flow.title')) ?></h2>
            <?php if ($server !== null): ?><span class="small text-secondary text-truncate"><?= e($server['name']) ?></span><?php endif; ?>
        </div>

        <?php if ($server !== null): ?>
            <div class="sv-meters nav" role="tablist">
                <?php foreach ($reiter as $key => [$symbol, $name, $feld, $text]): ?>
                    <?php $w = $server['percent'][$feld]; $ton = $w === null ? '' : ($w >= ServerOverview::CRITICAL_PERCENT ? ' is-over' : ($w >= ServerOverview::WARNING_PERCENT ? ' is-warn' : '')); ?>
                    <button type="button" role="tab" id="sv-flow-tab-<?= $key ?>" data-bs-toggle="tab" data-bs-target="#sv-flow-<?= $key ?>" aria-controls="sv-flow-<?= $key ?>"
                            aria-selected="<?= $key === $aktiv ? 'true' : 'false' ?>"<?= $key === $aktiv ? '' : ' tabindex="-1"' ?> class="nav-link<?= $key === $aktiv ? ' active' : '' ?>">
                        <span class="sv-meters-name"><?= icon($symbol) ?> <?= e($name) ?></span>
                        <span class="sv-meters-value"><?= e($prozent($w)) ?></span>
                        <span class="sv-quota" aria-hidden="true"><span class="sv-quota-fill d-block<?= $ton ?>" style="width:<?= e((string) ($w ?? 0)) ?>%"></span></span>
                        <span class="sv-meters-note"><?= e($text) ?></span>
                    </button>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="tab-content mt-3">
            <?php foreach ($reiter as $key => [, $name]): ?>
                <div class="tab-pane<?= $key === $aktiv ? ' show active' : '' ?>" id="sv-flow-<?= $key ?>" role="tabpanel"<?= $server !== null ? ' aria-labelledby="sv-flow-tab-' . $key . '"' : '' ?> tabindex="0">
                    <?php if (!isset($flow[$key])): ?>
                        <div class="sv-empty"><?= icon('clock', 'mb-2') ?><p class="mb-0"><?= e(t('flow.waiting')) ?></p></div>
                    <?php else: ?>
                        <?php
                        $ansicht = $flow[$key];
                        $format = $ansicht['unit'] === 'cores'
                            ? static fn (float $v): string => $prozent($v / $kerne * 100)
                            : static fn (float $v): string => bytes_text((int) $v);
                        ?>
                        <div class="d-none d-md-block"><?= Sankey::render($ansicht['groups'], $ansicht['total'], $format) ?></div>
                        <div class="d-md-none"><?= Sankey::render($ansicht['groups'], $ansicht['total'], $format, false) ?></div>
                        <details class="sv-flow-table mt-3">
                            <summary class="small text-secondary"><?= e(t('flow.as_list')) ?></summary>
                            <table class="table table-sm small mb-0 mt-2">
                                <tbody>
                                    <?php foreach ($ansicht['groups'] as $gruppe): ?>
                                        <tr><th scope="row"><span class="sv-dot sv-flow-<?= e($gruppe['key']) ?>"></span><?= e(t('flow.group_' . $gruppe['key'])) ?></th>
                                            <td class="text-end text-nowrap fw-medium"><?= e($format($gruppe['value'])) ?></td></tr>
                                        <?php foreach ($gruppe['items'] as $eintrag): ?>
                                            <tr><td class="ps-4 text-break"><?php if ($eintrag['url'] !== ''): ?><a href="<?= e($eintrag['url']) ?>"><?= e($eintrag['name']) ?></a><?php else: ?><?= e($eintrag['name']) ?><?php endif; ?></td>
                                                <td class="text-end text-nowrap text-secondary"><?= e($format($eintrag['value'])) ?></td></tr>
                                        <?php endforeach; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </details>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
