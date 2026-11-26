<?php
/**
 * Das Paket eines Kontos: Zuweisung und was davon belegt ist.
 *
 * Die Balken zählen über alle Webseiten, die diesem Konto gehören. Eine
 * Webseite ohne Besitzer zählt nirgends mit — Bestandswebseiten bleiben
 * damit genau so, wie sie vor der Einführung der Pakete waren.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed>|null $plan
 * @var list<array<string, mixed>> $plans      alle Pakete, für die Auswahl
 * @var array<string, array{used: int, limit: int, percent: ?float, over: bool, warn: bool}> $state
 * @var list<array<string, mixed>> $ownedSites
 */
$userId = (int) $user['id'];

$zeilen = [
    ['websites', 'plan.websites', false],
    ['databases', 'plan.databases', false],
    ['credentials', 'plan.credentials', false],
    ['tasks', 'plan.tasks', false],
    ['disk', 'plan.disk', true],
    ['traffic', 'plan.traffic', true],
];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('package', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('plan.heading')) ?></span>
        </span>
        <?php if ($plan !== null): ?>
            <a class="small text-decoration-none" href="/plans/<?= (int) $plan['id'] ?>">
                <?= e(t('plan.edit_plan')) ?>
            </a>
        <?php endif; ?>
    </div>

    <div class="card-body">
        <form method="post" action="/users/<?= $userId ?>/plan" class="row g-3 align-items-end mb-0">
            <?= csrf_field() ?>
            <div class="col-12 col-md-8">
                <label class="form-label" for="sv-user-plan"><?= e(t('plan.select')) ?></label>
                <select class="form-select" id="sv-user-plan" name="plan_id">
                    <option value="0"><?= e(t('plan.none')) ?></option>
                    <?php foreach ($plans as $option): ?>
                        <option value="<?= (int) $option['id'] ?>"
                            <?= $plan !== null && (int) $option['id'] === (int) $plan['id'] ? ' selected' : '' ?>>
                            <?= e($option['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <?php if ($plans === []): ?>
                    <div class="form-text"><?= e(t('plan.none_exist')) ?></div>
                <?php endif; ?>
            </div>
            <div class="col-12 col-md-4">
                <button type="submit" class="btn sv-chip w-100 d-inline-flex align-items-center gap-2 justify-content-center">
                    <?= icon('assign') ?><span><?= e(t('plan.assign')) ?></span>
                </button>
            </div>
        </form>
    </div>

    <?php if ($plan !== null): ?>
        <div class="card-body border-top">
            <?php foreach ($zeilen as [$feld, $schluessel, $bytes]): ?>
                <?php
                $eintrag = $state[$feld];
                $anteil = $eintrag['percent'];
                $ton = $eintrag['over'] ? ' is-over' : ($eintrag['warn'] ? ' is-warn' : '');
                $wert = $bytes ? bytes_text($eintrag['used']) : (string) $eintrag['used'];
                $grenze = $eintrag['limit'] > 0
                    ? ($bytes ? bytes_text($eintrag['limit']) : (string) $eintrag['limit'])
                    : t('plan.unlimited');
                ?>
                <div class="mb-3">
                    <div class="d-flex flex-wrap align-items-baseline justify-content-between gap-2">
                        <span class="fw-medium"><?= e(t($schluessel)) ?></span>
                        <span class="small text-secondary">
                            <?= e($wert) ?> / <?= e($grenze) ?><?= $anteil === null ? '' : ' · ' . e(round($anteil) . ' %') ?>
                        </span>
                    </div>
                    <?php if ($anteil !== null): ?>
                        <div class="sv-quota mt-1">
                            <div class="sv-quota-fill<?= $ton ?>"
                                 style="width: <?= max(1, (int) round(min(100, $anteil))) ?>%"></div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <p class="small text-secondary mb-0">
                <?= e(t('plan.traffic_note')) ?>
            </p>
        </div>
    <?php endif; ?>

    <div class="card-body border-top">
        <div class="fw-medium mb-2"><?= e(t('plan.owned_sites')) ?></div>
        <?php if ($ownedSites === []): ?>
            <p class="small text-secondary mb-0"><?= e(t('plan.no_owned_sites')) ?></p>
        <?php else: ?>
            <ul class="list-unstyled mb-0 d-flex flex-wrap gap-2">
                <?php foreach ($ownedSites as $site): ?>
                    <li>
                        <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                           href="/websites/<?= (int) $site['id'] ?>">
                            <?= icon('websites') ?><?= e($site['name']) ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>
</section>
