<?php
/**
 * Die eigenen Rechnungen eines Kunden.
 *
 * Bewusst keine Verwaltungsseite: ein Kunde sieht, was er zahlen soll, und
 * hat je offener Rechnung einen Knopf pro Zahlart. Kein "als bezahlt
 * markieren", kein Stornieren — das sind Vorgänge, bei denen jemand anders
 * entscheidet.
 *
 * Netto und brutto stehen auch hier nebeneinander. Für einen
 * Geschäftskunden ist netto die Zahl, die ihn interessiert; zu zahlen ist
 * aber brutto, und wer nur eine der beiden sieht, wundert sich beim
 * Kontoauszug.
 *
 * @var array<string, mixed>|null $subscription
 * @var list<array<string, mixed>> $invoices
 * @var list<array{id: string, label: string}> $methods
 * @var bool $baseUrlMissing
 */
use Sernuvio\Core\Money;
use Sernuvio\Core\View;

$offene = array_values(array_filter(
    $invoices,
    static fn (array $r): bool => (string) $r['status'] === 'open',
));
$summe = 0;
$waehrungOffen = 'EUR';
foreach ($offene as $eintrag) {
    $summe += (int) $eintrag['gross_cents'];
    $waehrungOffen = (string) $eintrag['currency'];
}
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('billing.my_invoices')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('billing.my_invoices_sub')) ?></p>
    </div>
    <?php if ($offene !== []): ?>
        <div class="text-md-end">
            <div class="small text-secondary"><?= e(t('billing.open_total')) ?></div>
            <div class="h4 mb-0 sv-mono"><?= e(Money::format($summe, $waehrungOffen)) ?></div>
        </div>
    <?php endif; ?>
</div>

<?php if ($subscription !== null): ?>
    <?php $zustand = (string) $subscription['status']; ?>
    <section class="card mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="d-flex align-items-center gap-2">
                <?= icon('billing', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('billing.subscription')) ?></span>
            </span>
            <span class="badge border <?= $zustand === 'past_due'
                ? 'bg-danger-subtle text-danger-emphasis border-danger-subtle'
                : 'bg-success-subtle text-success-emphasis border-success-subtle' ?>">
                <?= e(t('billing.status_' . $zustand)) ?>
            </span>
        </div>
        <div class="card-body">
            <?= View::partial('billing/subscription-facts', [
                'subscription' => $subscription,
                'endDate' => substr((string) ($subscription['current_period_end'] ?? ''), 0, 10),
                'note' => '',
            ]) ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($baseUrlMissing && $offene !== [] && $methods !== []): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('billing.base_url_missing')) ?></div>
<?php endif; ?>

<section class="card">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('document', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('billing.invoices')) ?></span>
    </div>
    <?php if ($invoices === []): ?>
        <div class="sv-empty">
            <?= icon('document', 'mb-2') ?>
            <p class="mb-0"><?= e(t('billing.no_invoices')) ?></p>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($invoices as $rechnung): ?>
                <?php
                $rstatus = (string) $rechnung['status'];

                // Entwürfe gehen den Kunden nichts an: sie haben noch keine
                // Nummer und können sich noch ändern.
                if ($rstatus === 'draft') {
                    continue;
                }

                $rid = (int) $rechnung['id'];
                ?>
                <li class="list-group-item">
                    <?= View::partial('billing/invoice-facts', ['rechnung' => $rechnung]) ?>

                    <?php if ($rstatus === 'open'): ?>
                        <?php if ($methods === []): ?>
                            <p class="small text-secondary mt-2 mb-0"><?= e(t('billing.transfer_only')) ?></p>
                        <?php else: ?>
                            <div class="mt-2 d-flex flex-wrap gap-2">
                                <?php foreach ($methods as $zahlart): ?>
                                    <form method="post" action="/billing/invoices/<?= $rid ?>/pay">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="provider" value="<?= e($zahlart['id']) ?>">
                                        <button type="submit" class="btn btn-sm btn-primary">
                                            <?= e(t('billing.pay_with', ['name' => $zahlart['label']])) ?>
                                        </button>
                                    </form>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
