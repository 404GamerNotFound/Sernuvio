<?php
/**
 * Vertrag und Rechnungen eines Kontos.
 *
 * Beträge stehen immer **netto und brutto** nebeneinander. Wer nur eine der
 * beiden Zahlen sieht, vergleicht früher oder später die falsche.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed>|null $subscription
 * @var list<array<string, mixed>> $plans       buchbare Pakete
 * @var list<array<string, mixed>> $invoices
 */
use Sernuvio\Core\Money;
use Sernuvio\Core\View;

$userId = (int) $user['id'];
$zustand = (string) ($subscription['status'] ?? '');
$ton = match ($zustand) {
    'active' => 'bg-success-subtle text-success-emphasis border-success-subtle',
    'past_due' => 'bg-danger-subtle text-danger-emphasis border-danger-subtle',
    'canceled' => 'bg-warning-subtle text-warning-emphasis border-warning-subtle',
    'ended' => 'bg-secondary-subtle text-secondary-emphasis border-secondary-subtle',
    default => 'text-bg-light',
};
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('billing', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('billing.subscription')) ?></span>
        </span>
        <?php if ($subscription !== null): ?>
            <span class="badge border <?= $ton ?>"><?= e(t('billing.status_' . $zustand)) ?></span>
        <?php endif; ?>
    </div>

    <?php if ($subscription !== null): ?>
        <div class="card-body">
            <?= View::partial('billing/subscription-facts', [
                'subscription' => $subscription,
                'endDate' => substr((string) ($subscription['period_end'] ?? ''), 0, 10),
                'note' => (int) ($subscription['cancel_at_period_end'] ?? 0) === 1 ? t('billing.will_end') : '',
            ]) ?>
        </div>
        <div class="card-body border-top d-flex flex-wrap gap-2">
            <?php if ((int) ($subscription['cancel_at_period_end'] ?? 0) === 1): ?>
                <form method="post" action="/users/<?= $userId ?>/subscription/resume">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('billing.resume')) ?></button>
                </form>
            <?php elseif (in_array($zustand, ['active', 'past_due'], true)): ?>
                <form method="post" action="/users/<?= $userId ?>/subscription/cancel">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('billing.cancel')) ?></button>
                </form>
            <?php endif; ?>
            <?php if ((int) $subscription['price_cents'] > 0): ?>
                <form method="post" action="/users/<?= $userId ?>/invoices">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('billing.invoice_now')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="card-body">
            <p class="small text-secondary"><?= e(t('billing.no_subscription')) ?></p>
            <?php if ($plans === []): ?>
                <p class="small text-secondary mb-0"><?= e(t('billing.no_purchasable_plans')) ?></p>
            <?php else: ?>
                <form method="post" action="/users/<?= $userId ?>/subscription" class="row g-2 align-items-end mb-0">
                    <?= csrf_field() ?>
                    <div class="col-12 col-md-6">
                        <label class="form-label" for="sv-sub-plan"><?= e(t('plans.single')) ?></label>
                        <select class="form-select" id="sv-sub-plan" name="plan_id">
                            <?php foreach ($plans as $angebot): ?>
                                <option value="<?= (int) $angebot['id'] ?>">
                                    <?= e($angebot['name']) ?> —
                                    <?= e(Money::format((int) $angebot['price_monthly_cents'], (string) $angebot['currency'])) ?>
                                    <?= e(t('plans.per_month')) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <label class="form-label" for="sv-sub-period"><?= e(t('billing.billing_period')) ?></label>
                        <select class="form-select" id="sv-sub-period" name="period">
                            <option value="monthly"><?= e(t('billing.period_monthly')) ?></option>
                            <option value="yearly"><?= e(t('billing.period_yearly')) ?></option>
                        </select>
                    </div>
                    <div class="col-12 col-md-3">
                        <button type="submit" class="btn sv-chip w-100"><?= e(t('billing.subscribe')) ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('document', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('billing.invoices')) ?></span>
    </div>
    <?php if ($invoices === []): ?>
        <div class="card-body">
            <p class="small text-secondary mb-0"><?= e(t('billing.no_invoices')) ?></p>
        </div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($invoices as $rechnung): ?>
                <?php $rstatus = (string) $rechnung['status']; ?>
                <li class="list-group-item">
                    <?= View::partial('billing/invoice-facts', ['rechnung' => $rechnung]) ?>
                    <?php if ($rstatus === 'open'): ?>
                        <div class="mt-2 d-flex flex-wrap gap-2">
                            <form method="post" action="/invoices/<?= (int) $rechnung['id'] ?>/settle">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('billing.mark_paid')) ?></button>
                            </form>
                            <form method="post" action="/invoices/<?= (int) $rechnung['id'] ?>/void">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('billing.void')) ?></button>
                            </form>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
