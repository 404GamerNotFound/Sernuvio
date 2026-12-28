<?php
/**
 * Ein Paket bearbeiten.
 *
 * Zwei Gruppen, weil die Zahlen zwei verschiedene Fragen beantworten: was
 * dem Konto insgesamt zusteht, und womit eine neue Webseite dieses Kontos
 * startet. Die zweite Gruppe ist eine Vorlage — wer sie ändert, ändert nicht
 * die Grenzen laufender Webseiten.
 *
 * @var array<string, mixed> $plan
 * @var list<string> $features  Kennungen der freigeschalteten Funktionen
 */
$id = (int) $plan['id'];

// Beträge stehen in Cent in der Datenbank. Im Formular stehen sie so, wie
// man sie tippt — und zwar ohne Tausendertrennung, damit sich der Wert
// unverändert wieder abschicken lässt.
$inFeld = static fn (int $cent): string => $cent === 0 ? ''
    : number_format($cent / 100, 2, t('money.decimal_separator'), '');

$waehrung = \Sernuvio\Core\Money::currency((string) ($plan['currency'] ?? 'EUR'));
$monatCent = (int) ($plan['price_monthly_cents'] ?? 0);
$jahrCent = (int) ($plan['price_yearly_cents'] ?? 0);
$satzRoh = \Sernuvio\Core\Money::clampVat((int) ($plan['vat_percent'] ?? 0));

$preisMonat = $inFeld($monatCent);
$preisJahr = $inFeld($jahrCent);
$preisEinrichtung = $inFeld((int) ($plan['setup_cents'] ?? 0));
$satz = $inFeld($satzRoh);

// Wie viel spart der Jahrespreis gegenüber zwölf Monaten? Eine Zahl, die
// beim Festlegen hilft und sonst nirgends steht.
$ersparnis = null;
if ($monatCent > 0 && $jahrCent > 0 && $jahrCent < $monatCent * 12) {
    $ersparnis = (int) round((1 - $jahrCent / ($monatCent * 12)) * 100);
}

$bruttoMonat = $monatCent > 0
    ? \Sernuvio\Core\Money::format(\Sernuvio\Core\Money::gross($monatCent, $satzRoh), $waehrung) : '';
$bruttoJahr = $jahrCent > 0
    ? \Sernuvio\Core\Money::format(\Sernuvio\Core\Money::gross($jahrCent, $satzRoh), $waehrung) : '';

$konto = [
    ['max_websites', 'plan.websites', false],
    ['max_databases', 'plan.databases', false],
    ['max_credentials', 'plan.credentials', false],
    ['max_tasks', 'plan.tasks', false],
    ['max_disk_mb', 'plan.disk', true],
    ['max_traffic_mb', 'plan.traffic', true],
];

$webseite = [
    ['site_disk_mb', 'quota.disk', true],
    ['site_db_mb', 'quota.databases', true],
    ['site_traffic_mb', 'quota.traffic', true],
    ['site_databases', 'quota.db_count', false],
    ['site_credentials', 'quota.credentials', false],
    ['site_tasks', 'quota.tasks', false],
    ['site_cpu_percent', 'limits.cpu', false],
    ['site_memory_mb', 'limits.memory', false],
];
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e($plan['name']) ?></h1>
        <p class="text-secondary mb-0">
            <?= e(t('plans.assigned_users', ['count' => (int) ($plan['user_count'] ?? 0)])) ?>
        </p>
    </div>
    <a class="btn sv-chip d-inline-flex align-items-center gap-2" href="/plans">
        <?= icon('back') ?><span><?= e(t('plans.title')) ?></span>
    </a>
</div>

<form method="post" action="/plans/<?= $id ?>" novalidate>
    <?= csrf_field() ?>

    <section class="card mb-4">
        <div class="card-header bg-transparent fw-medium"><?= e(t('plans.section_name')) ?></div>
        <div class="card-body row g-3">
            <div class="col-12 col-md-5">
                <label class="form-label" for="plan-name"><?= e(t('plans.name')) ?></label>
                <input type="text" class="form-control" id="plan-name" name="name" maxlength="60"
                       value="<?= e($plan['name']) ?>" required>
            </div>
            <div class="col-12 col-md-5">
                <label class="form-label" for="plan-description"><?= e(t('plans.description')) ?></label>
                <input type="text" class="form-control" id="plan-description" name="description"
                       maxlength="200" value="<?= e($plan['description']) ?>">
            </div>
            <div class="col-12 col-md-2">
                <label class="form-label" for="plan-sort"><?= e(t('plans.sort_order')) ?></label>
                <input type="number" class="form-control" id="plan-sort" name="sort_order" min="0"
                       value="<?= (int) $plan['sort_order'] ?>">
            </div>
        </div>
    </section>

    <section class="card mb-4">
        <div class="card-header bg-transparent">
            <div class="fw-medium"><?= e(t('plans.section_price')) ?></div>
            <div class="small text-secondary"><?= e(t('plans.section_price_hint')) ?></div>
        </div>
        <div class="card-body row g-3">
            <div class="col-12 col-sm-6 col-lg-3">
                <label class="form-label" for="plan-price-monthly"><?= e(t('plans.price_monthly')) ?></label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="plan-price-monthly"
                           name="price_monthly" value="<?= e($preisMonat) ?>">
                    <span class="input-group-text"><?= e(\Sernuvio\Core\Money::symbol($waehrung)) ?></span>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <label class="form-label" for="plan-price-yearly"><?= e(t('plans.price_yearly')) ?></label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="plan-price-yearly"
                           name="price_yearly" value="<?= e($preisJahr) ?>">
                    <span class="input-group-text"><?= e(\Sernuvio\Core\Money::symbol($waehrung)) ?></span>
                </div>
                <?php if ($ersparnis !== null): ?>
                    <div class="form-text"><?= e(t('plans.yearly_saving', ['percent' => $ersparnis])) ?></div>
                <?php endif; ?>
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label" for="plan-setup"><?= e(t('plans.setup')) ?></label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="plan-setup"
                           name="setup" value="<?= e($preisEinrichtung) ?>">
                    <span class="input-group-text"><?= e(\Sernuvio\Core\Money::symbol($waehrung)) ?></span>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label" for="plan-vat"><?= e(t('plans.vat')) ?></label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="plan-vat"
                           name="vat_percent" value="<?= e($satz) ?>">
                    <span class="input-group-text">%</span>
                </div>
            </div>
            <div class="col-12 col-sm-6 col-lg-2">
                <label class="form-label" for="plan-currency"><?= e(t('plans.currency')) ?></label>
                <input type="text" class="form-control sv-mono" id="plan-currency" name="currency"
                       maxlength="3" value="<?= e($waehrung) ?>">
            </div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" value="1" id="plan-purchasable"
                           name="purchasable"<?= (int) ($plan['purchasable'] ?? 0) === 1 ? ' checked' : '' ?>>
                    <label class="form-check-label" for="plan-purchasable">
                        <span class="fw-medium"><?= e(t('plans.purchasable')) ?></span>
                        <span class="d-block small text-secondary"><?= e(t('plans.purchasable_hint')) ?></span>
                    </label>
                </div>
            </div>
            <?php if ($bruttoMonat !== ''): ?>
                <div class="col-12">
                    <span class="small text-secondary"><?= e(t('plans.gross_note', [
                        'monthly' => $bruttoMonat, 'yearly' => $bruttoJahr,
                    ])) ?></span>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card mb-4">
        <div class="card-header bg-transparent">
            <div class="fw-medium"><?= e(t('plans.section_account')) ?></div>
            <div class="small text-secondary"><?= e(t('plans.section_account_hint')) ?></div>
        </div>
        <div class="card-body row g-3">
            <?php foreach ($konto as [$feld, $schluessel, $mb]): ?>
                <div class="col-12 col-sm-6 col-lg-4">
                    <label class="form-label" for="plan-<?= e($feld) ?>"><?= e(t($schluessel)) ?></label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="plan-<?= e($feld) ?>"
                               name="<?= e($feld) ?>" min="0" value="<?= (int) $plan[$feld] ?>">
                        <?php if ($mb): ?>
                            <span class="input-group-text">MB</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            <div class="col-12">
                <span class="small text-secondary d-inline-flex align-items-center gap-1">
                    <?= icon('info') ?><?= e(t('plans.zero_hint')) ?>
                </span>
            </div>
        </div>
    </section>

    <?= \Sernuvio\Core\View::partial('games/quota-fields', ['plan' => $plan]) ?>
    <?= \Sernuvio\Core\View::partial('games/quota-fields', ['plan' => $plan, 'class' => \Sernuvio\Core\VmQuota::class, 'text' => 'vms', 'kind' => 'vm']) ?>
    <?= \Sernuvio\Core\View::partial('mail/quota-fields', ['plan' => $plan]) ?>

    <section class="card mb-4">
        <div class="card-header bg-transparent">
            <div class="fw-medium"><?= e(t('plans.section_site')) ?></div>
            <div class="small text-secondary"><?= e(t('plans.section_site_hint')) ?></div>
        </div>
        <div class="card-body row g-3">
            <?php foreach ($webseite as [$feld, $schluessel, $mb]): ?>
                <div class="col-12 col-sm-6 col-lg-4">
                    <label class="form-label" for="plan-<?= e($feld) ?>"><?= e(t($schluessel)) ?></label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="plan-<?= e($feld) ?>"
                               name="<?= e($feld) ?>" min="0" value="<?= (int) $plan[$feld] ?>">
                        <?php if ($mb): ?>
                            <span class="input-group-text">MB</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="card mb-4">
        <div class="card-header bg-transparent">
            <div class="fw-medium"><?= e(t('plans.section_features')) ?></div>
            <div class="small text-secondary"><?= e(t('plans.section_features_hint')) ?></div>
        </div>
        <div class="card-body row g-3">
            <?php foreach (\Sernuvio\Core\FeatureAccess::all() as $kennung): ?>
                <div class="col-12 col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="<?= e($kennung) ?>"
                               id="feature-<?= e($kennung) ?>" name="features[]"
                               <?= in_array($kennung, $features, true) ? ' checked' : '' ?>>
                        <label class="form-check-label" for="feature-<?= e($kennung) ?>">
                            <span class="fw-medium"><?= e(t('feature.' . $kennung)) ?></span>
                            <span class="d-block small text-secondary"><?= e(t('feature.' . $kennung . '_hint')) ?></span>
                        </label>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <div class="d-flex justify-content-end">
        <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
    </div>
</form>
