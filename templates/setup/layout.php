<?php
declare(strict_types=1);

/**
 * Rahmen der Web-Einrichtung (SetupServer), ohne Sitzung und ohne Datenbank.
 *
 * @var string $content
 * @var string $step
 * @var string $reached
 */
use Sernuvio\Core\Translator;
use Sernuvio\Core\View;
use Sernuvio\Core\WebSetup;

$nummer = array_search($step, WebSetup::STEPS, true);
$offen = array_search($reached, WebSetup::STEPS, true);
?>
<!doctype html>
<html lang="<?= e(Translator::locale()) ?>">
<head>
    <?= View::partial('partials/head', ['title' => $title]) ?>
</head>
<body>
<div class="sv-setup">
    <header class="d-flex align-items-center gap-2 mb-4">
        <span class="sv-brand-mark"><?= icon('stack') ?></span>
        <span class="fw-semibold flex-grow-1"><?= e($title) ?></span>
        <?= View::partial('partials/theme-menu') ?>
        <?= View::partial('partials/language-menu') ?>
    </header>
    <?php if ($nummer !== false): ?>
        <nav class="mb-4" aria-label="<?= e(t('setup.steps')) ?>">
            <ol class="sv-setup-steps">
                <?php foreach (WebSetup::STEPS as $i => $name): ?>
                    <li class="<?= $i === $nummer ? 'is-current' : ($i <= $offen ? 'is-open' : '') ?>">
                        <?php if ($i <= $offen && $i !== $nummer): ?>
                            <a href="/?step=<?= e($name) ?>"><?= e(t('setup.step_' . $name)) ?></a>
                        <?php else: ?>
                            <span<?= $i === $nummer ? ' aria-current="step"' : '' ?>><?= e(t('setup.step_' . $name)) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ol>
        </nav>
    <?php endif; ?>
    <main class="card"><div class="card-body p-4"><?= $content ?></div></main>
</div>
<script src="<?= e(asset('/assets/vendor/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(asset('/assets/app.js')) ?>"></script>
<script src="<?= e(asset('/assets/setup.js')) ?>"></script>
</body>
</html>
