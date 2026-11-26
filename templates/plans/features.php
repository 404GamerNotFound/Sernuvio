<?php
/**
 * Zuschaltbare Funktionen eines Kontos.
 *
 * Drei Stände je Funktion, und der mittlere ist der wichtigste: „wie im
 * Paket" ist kein Synonym für „aus". Wer einem Kunden etwas ausdrücklich
 * wegnimmt, soll das auch dann noch sehen, wenn das Paket später umgestellt
 * wird — und wer nur mitläuft, soll beim Hochstufen des Pakets automatisch
 * dazubekommen.
 *
 * Freigeschaltet heißt ansehen, nicht bedienen: der Kunde sieht den Reiter
 * und seine Daten, jede Änderung bleibt beim Administrator.
 *
 * @var array<string, mixed> $user
 * @var array<string, bool> $overrides      Abweichungen am Konto
 * @var list<string> $planFeatures          was das Paket mitbringt
 * @var list<string> $effective             was unter dem Strich gilt
 */
$userId = (int) $user['id'];
?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('toggle', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('feature.heading')) ?></span>
    </div>

    <div class="card-body">
        <p class="small text-secondary"><?= e(t('feature.intro')) ?></p>

        <form method="post" action="/users/<?= $userId ?>/features">
            <?= csrf_field() ?>
            <div class="row g-3">
                <?php foreach (\Sernuvio\Core\FeatureAccess::FEATURES as $kennung): ?>
                    <?php
                    $imPaket = in_array($kennung, $planFeatures, true);
                    $stand = array_key_exists($kennung, $overrides) ? ($overrides[$kennung] ? 'on' : 'off') : 'plan';
                    $aktiv = in_array($kennung, $effective, true);
                    ?>
                    <div class="col-12 col-xl-6">
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2">
                            <label class="form-label mb-0 me-2" for="feat-<?= e($kennung) ?>">
                                <span class="d-flex align-items-center gap-2">
                                    <span class="fw-medium"><?= e(t('feature.' . $kennung)) ?></span>
                                    <?php if ($aktiv): ?>
                                        <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle">
                                            <?= e(t('feature.state_on')) ?>
                                        </span>
                                    <?php endif; ?>
                                </span>
                                <span class="d-block small text-secondary"><?= e(t('feature.' . $kennung . '_hint')) ?></span>
                            </label>
                            <select class="form-select w-auto" id="feat-<?= e($kennung) ?>"
                                    name="feature[<?= e($kennung) ?>]">
                                <option value="plan"<?= $stand === 'plan' ? ' selected' : '' ?>>
                                    <?= e($imPaket ? t('feature.from_plan_on') : t('feature.from_plan_off')) ?>
                                </option>
                                <option value="on"<?= $stand === 'on' ? ' selected' : '' ?>>
                                    <?= e(t('feature.force_on')) ?>
                                </option>
                                <option value="off"<?= $stand === 'off' ? ' selected' : '' ?>>
                                    <?= e(t('feature.force_off')) ?>
                                </option>
                            </select>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="d-flex justify-content-end mt-3">
                <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('assign') ?><span><?= e(t('common.save')) ?></span>
                </button>
            </div>
        </form>
    </div>
</section>
