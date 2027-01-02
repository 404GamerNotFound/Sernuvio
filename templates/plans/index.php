<?php
/**
 * Liste aller Pakete.
 *
 * Eine Zeile je Paket, die wichtigsten Grenzen im Überblick. Alles Weitere
 * steht auf der Seite des Pakets — zwölf Zahlen in einer Tabellenzeile liest
 * niemand.
 *
 * @var list<array<string, mixed>> $plans
 * @var list<array{id: string, label: string, ready: bool, webhook: string}> $providers
 * @var bool $billingEnabled
 */
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('plans.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('plans.subtitle')) ?></p>
    </div>
    <button type="button" class="btn btn-primary d-inline-flex align-items-center gap-2"
            data-bs-toggle="modal" data-bs-target="#svNewPlan">
        <?= icon('add') ?><span><?= e(t('plans.add')) ?></span>
    </button>
</div>

<?php if ($plans === []): ?>
    <div class="card">
        <div class="sv-empty">
            <?= icon('package', 'mb-2') ?>
            <p class="mb-0"><?= e(t('plans.empty')) ?></p>
        </div>
    </div>
<?php else: ?>
    <div class="card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('plans.name')) ?></th>
                        <th scope="col"><?= e(t('plans.price')) ?></th>
                        <th scope="col"><?= e(t('plan.websites')) ?></th>
                        <th scope="col"><?= e(t('plan.databases')) ?></th>
                        <th scope="col"><?= e(t('plan.disk')) ?></th>
                        <th scope="col"><?= e(t('plans.users')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('common.actions')) ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($plans as $plan): ?>
                    <?php $pid = (int) $plan['id']; ?>
                    <tr>
                        <td>
                            <a class="text-decoration-none fw-medium" href="/plans/<?= $pid ?>">
                                <?= e($plan['name']) ?>
                            </a>
                            <?php if ((string) $plan['description'] !== ''): ?>
                                <div class="small text-secondary"><?= e($plan['description']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php $m = (int) ($plan['price_monthly_cents'] ?? 0); ?>
                            <?php if ($m > 0): ?>
                                <span class="sv-mono"><?= e(\Sernuvio\Core\Money::format($m, (string) $plan['currency'])) ?></span>
                                <span class="small text-secondary"><?= e(t('plans.per_month')) ?></span>
                                <?php if ((int) ($plan['purchasable'] ?? 0) !== 1): ?>
                                    <span class="badge text-bg-light border ms-1"><?= e(t('plans.not_purchasable')) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="small text-secondary"><?= e(t('plans.free')) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= e(plan_limit_text((int) $plan['max_websites'])) ?></td>
                        <td><?= e(plan_limit_text((int) $plan['max_databases'])) ?></td>
                        <td><?= e(plan_limit_text((int) $plan['max_disk_mb'], true)) ?></td>
                        <td><span class="badge text-bg-light border"><?= (int) $plan['user_count'] ?></span></td>
                        <td class="text-end">
                            <div class="d-inline-flex gap-1">
                                <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                   href="/plans/<?= $pid ?>" aria-label="<?= e(t('common.edit') . ': ' . $plan['name']) ?>">
                                    <?= icon('edit') ?>
                                    <span class="d-none d-xl-inline"><?= e(t('common.edit')) ?></span>
                                </a>
                                <button type="button" class="btn btn-sm btn-outline-danger"
                                        data-bs-toggle="modal" data-bs-target="#svPlanDel<?= $pid ?>"
                                        aria-label="<?= e(t('common.delete')) ?>: <?= e($plan['name']) ?>">
                                    <?= icon('delete') ?>
                                </button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php foreach ($plans as $plan): ?>
    <?php $pid = (int) $plan['id']; $anzahl = (int) $plan['user_count']; ?>
    <div class="modal fade" id="svPlanDel<?= $pid ?>" tabindex="-1"
         aria-labelledby="svPlanDel<?= $pid ?>Title" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" action="/plans/<?= $pid ?>/delete">
                <?= csrf_field() ?>
                <div class="modal-header">
                    <h2 class="modal-title h5" id="svPlanDel<?= $pid ?>Title"><?= e(t('plans.delete_title')) ?></h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"
                            aria-label="<?= e(t('common.close')) ?>"></button>
                </div>
                <div class="modal-body">
                    <p><?= e(t('plans.delete_warning', ['name' => (string) $plan['name']])) ?></p>
                    <?php if ($anzahl > 0): ?>
                        <p class="text-warning-emphasis">
                            <?= e(t('plans.delete_users', ['count' => $anzahl])) ?>
                        </p>
                    <?php endif; ?>
                    <label class="form-label" for="plan-del-<?= $pid ?>">
                        <?= e(t('plans.delete_typed', ['name' => (string) $plan['name']])) ?>
                    </label>
                    <input type="text" class="form-control sv-mono" id="plan-del-<?= $pid ?>"
                           name="confirm" autocomplete="off" required>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn sv-chip" data-bs-dismiss="modal">
                        <?= e(t('common.cancel')) ?>
                    </button>
                    <button type="submit" class="btn btn-danger"><?= e(t('common.delete')) ?></button>
                </div>
            </form>
        </div>
    </div>
<?php endforeach; ?>


<section class="card mt-4">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('billing', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('plans.payment_methods')) ?></span>
    </div>
    <div class="card-body">
        <?php if (!$billingEnabled): ?>
            <p class="small text-secondary mb-3"><?= e(t('plans.billing_off')) ?></p>
        <?php endif; ?>

        <ul class="list-group list-group-flush">
            <?php foreach ($providers as $anbieter): ?>
                <li class="list-group-item px-0">
                    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span class="fw-medium"><?= e($anbieter['label']) ?></span>
                        <span class="badge border <?= $anbieter['ready']
                            ? 'bg-success-subtle text-success-emphasis border-success-subtle'
                            : 'bg-secondary-subtle text-secondary-emphasis border-secondary-subtle' ?>">
                            <?= e(t($anbieter['ready'] ? 'plans.provider_ready' : 'plans.provider_missing')) ?>
                        </span>
                    </div>
                    <?php if ($anbieter['ready']): ?>
                        <div class="small text-secondary mt-1"><?= e(t('plans.webhook_hint')) ?></div>
                        <div class="input-group input-group-sm mt-1">
                            <input type="text" class="form-control sv-mono" readonly
                                   value="<?= e($anbieter['webhook']) ?>"
                                   aria-label="<?= e(t('plans.webhook_url')) ?>">
                            <button class="btn sv-chip" type="button"
                                    data-sv-copy="<?= e($anbieter['webhook']) ?>"
                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                        </div>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <p class="small text-secondary mb-0 mt-3"><?= e(t('plans.credentials_hint')) ?></p>
    </div>
</section>

<div class="modal fade" id="svNewPlan" tabindex="-1" aria-labelledby="svNewPlanTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" action="/plans" novalidate>
            <?= csrf_field() ?>
            <div class="modal-header">
                <h2 class="modal-title h5" id="svNewPlanTitle"><?= e(t('plans.add')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal"
                        aria-label="<?= e(t('common.close')) ?>"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="plan-name"><?= e(t('plans.name')) ?></label>
                    <input type="text" class="form-control" id="plan-name" name="name" maxlength="60" required>
                </div>
                <div class="mb-0">
                    <label class="form-label" for="plan-desc"><?= e(t('plans.description')) ?></label>
                    <input type="text" class="form-control" id="plan-desc" name="description" maxlength="200">
                    <div class="form-text"><?= e(t('plans.add_hint')) ?></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn sv-chip" data-bs-dismiss="modal">
                    <?= e(t('common.cancel')) ?>
                </button>
                <button type="submit" class="btn btn-primary"><?= e(t('plans.add')) ?></button>
            </div>
        </form>
    </div>
</div>
