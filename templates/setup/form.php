<?php
declare(strict_types=1);

/**
 * Knopfzeile und versteckte Felder eines Schritts.
 *
 * @var string $step
 * @var string $csrf
 * @var string $reached
 */
use Sernuvio\Core\WebSetup;

$nr = (int) array_search($step, WebSetup::STEPS, true);
$skip ??= false;
?>
<input type="hidden" name="_token" value="<?= e($csrf) ?>">
<input type="hidden" name="step" value="<?= e($step) ?>">
<div class="d-flex flex-wrap align-items-center gap-2 mt-4">
    <button class="btn btn-primary" type="submit"><?= e(t($reached === 'review' ? 'setup.save' : 'setup.next')) ?></button>
    <?php if ($skip): ?>
        <button class="btn sv-chip" type="submit" name="skip" value="1" formnovalidate><?= e(t('setup.skip')) ?></button>
    <?php endif; ?>
    <?php if ($nr > 0): ?>
        <a class="btn btn-link ms-auto" href="/?step=<?= e(WebSetup::STEPS[$nr - 1]) ?>"><?= e(t('setup.back')) ?></a>
    <?php endif; ?>
</div>
