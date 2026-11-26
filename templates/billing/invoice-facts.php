<?php
/**
 * Kopf und Eckdaten einer Rechnung: Nummer, Betrag, Zustand, Netto und
 * Steuer, dazu die Daten, die es gibt.
 *
 * Gemeinsam genutzt von der Verwaltungsansicht und der Kundenansicht. Was
 * sich unterscheidet, sind die Knöpfe darunter — nicht die Zahlen darüber.
 *
 * @var array<string, mixed> $rechnung
 */
use Sernuvio\Core\Money;

$rstatus = (string) $rechnung['status'];
$rwaehrung = (string) $rechnung['currency'];
$rton = match ($rstatus) {
    'paid' => 'bg-success-subtle text-success-emphasis border-success-subtle',
    'open' => 'bg-warning-subtle text-warning-emphasis border-warning-subtle',
    default => 'bg-secondary-subtle text-secondary-emphasis border-secondary-subtle',
};
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
    <span class="fw-medium sv-mono">
        <?= e((string) ($rechnung['number'] ?? '') ?: t('billing.draft')) ?>
    </span>
    <span class="d-flex align-items-center gap-2">
        <span class="sv-mono"><?= e(Money::format((int) $rechnung['gross_cents'], $rwaehrung)) ?></span>
        <span class="badge border <?= $rton ?>"><?= e(t('billing.invoice_' . $rstatus)) ?></span>
    </span>
</div>
<div class="small text-secondary mt-1">
    <?= e(t('billing.net_and_vat', [
        'net' => Money::format((int) $rechnung['net_cents'], $rwaehrung),
        'vat' => Money::format((int) $rechnung['vat_cents'], $rwaehrung),
        'rate' => Money::vatText((int) $rechnung['vat_percent']),
    ])) ?>
    <?php if (($rechnung['issued_at'] ?? null) !== null): ?>
        · <?= e(t('billing.issued_on', ['date' => substr((string) $rechnung['issued_at'], 0, 10)])) ?>
    <?php endif; ?>
    <?php if ($rstatus === 'open' && ($rechnung['due_at'] ?? null) !== null): ?>
        · <?= e(t('billing.due_on', ['date' => substr((string) $rechnung['due_at'], 0, 10)])) ?>
    <?php endif; ?>
    <?php if ($rstatus === 'paid' && ($rechnung['paid_at'] ?? null) !== null): ?>
        · <?= e(t('billing.paid_on', ['date' => substr((string) $rechnung['paid_at'], 0, 10)])) ?>
    <?php endif; ?>
</div>
