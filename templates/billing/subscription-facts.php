<?php
/**
 * Die drei Eckdaten eines Vertrags: Paket, Preis, Laufzeitende.
 *
 * Gemeinsam genutzt von der Verwaltungsansicht und der Kundenansicht. Beide
 * zeigten dieselben zwanzig Zeilen, und als der Bruttohinweis dazukam, stand
 * er zuerst nur an einer der beiden Stellen.
 *
 * Beträge stehen immer **netto und brutto** nebeneinander. Wer nur eine der
 * beiden Zahlen sieht, vergleicht früher oder später die falsche.
 *
 * @var array<string, mixed> $subscription
 * @var string $endDate   schon gekürzt auf das Datum, oder leer
 * @var string $note      zusätzliche Zeile unter dem Datum, oder leer
 */
use Sernuvio\Core\Money;

$netto = (int) $subscription['price_cents'];
$satz = (int) $subscription['vat_percent'];
$waehrung = (string) $subscription['currency'];
?>
<div class="row g-3">
    <div class="col-12 col-md-4">
        <div class="small text-secondary"><?= e(t('plans.single')) ?></div>
        <div class="fw-medium"><?= e($subscription['plan_name']) ?></div>
    </div>
    <div class="col-12 col-md-4">
        <div class="small text-secondary"><?= e(t('billing.price')) ?></div>
        <div class="fw-medium sv-mono"><?= e(Money::format($netto, $waehrung)) ?></div>
        <div class="small text-secondary">
            <?= e(t('billing.gross_is', [
                'gross' => Money::format(Money::gross($netto, $satz), $waehrung),
                'vat' => Money::vatText($satz),
            ])) ?>
            · <?= e(t('billing.period_' . (string) $subscription['period'])) ?>
        </div>
    </div>
    <div class="col-12 col-md-4">
        <div class="small text-secondary"><?= e(t('billing.period_end')) ?></div>
        <div class="fw-medium"><?= e($endDate !== '' ? $endDate : '—') ?></div>
        <?php if ($note !== ''): ?>
            <div class="small text-warning-emphasis"><?= e($note) ?></div>
        <?php endif; ?>
    </div>
</div>
