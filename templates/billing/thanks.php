<?php
/**
 * Die Seite nach dem Bezahlen — oder nach dem Abbruch.
 *
 * Der Text ist mit Absicht zurückhaltend. "Vielen Dank, Ihre Zahlung ist
 * eingegangen" wäre hier eine Behauptung: ob Geld geflossen ist, weiß erst
 * der Webhook, und der kann Sekunden oder bei Lastschrift Tage brauchen.
 * Steht die Rechnung schon auf bezahlt, sagt die Seite das; steht sie noch
 * offen, sagt sie, dass die Bestätigung noch aussteht. Beides ist wahr und
 * beides beruhigt mehr als eine falsche Gewissheit, die der Kunde zwei
 * Minuten später widerlegt sieht.
 *
 * @var array<string, mixed>|null $invoice
 * @var bool $aborted
 */
use Sernuvio\Core\Money;

$bezahlt = $invoice !== null && (string) $invoice['status'] === 'paid';
?>
<div class="row justify-content-center">
    <div class="col-12 col-lg-7">
        <section class="card">
            <div class="card-body text-center py-5">
                <?php if ($aborted): ?>
                    <?= icon('info', 'text-secondary mb-3') ?>
                    <h1 class="h4"><?= e(t('billing.aborted_title')) ?></h1>
                    <p class="text-secondary"><?= e(t('billing.aborted_text')) ?></p>
                <?php elseif ($bezahlt): ?>
                    <?= icon('check', 'text-success mb-3') ?>
                    <h1 class="h4"><?= e(t('billing.paid_title')) ?></h1>
                    <p class="text-secondary"><?= e(t('billing.paid_text')) ?></p>
                <?php else: ?>
                    <?= icon('clock', 'text-secondary mb-3') ?>
                    <h1 class="h4"><?= e(t('billing.thanks_title')) ?></h1>
                    <p class="text-secondary"><?= e(t('billing.thanks_text')) ?></p>
                <?php endif; ?>

                <?php if ($invoice !== null): ?>
                    <p class="sv-mono mb-4">
                        <?= e((string) $invoice['number']) ?> ·
                        <?= e(Money::format((int) $invoice['gross_cents'], (string) $invoice['currency'])) ?>
                    </p>
                <?php endif; ?>

                <a class="btn sv-chip" href="/billing"><?= e(t('billing.back_to_invoices')) ?></a>
            </div>
        </section>
    </div>
</div>
