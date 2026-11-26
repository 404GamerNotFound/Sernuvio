<?php
/**
 * Vorschaubild einer Webseite, mit Platzhalter.
 *
 * @var array<string, mixed> $website
 * @var bool $exists
 * @var bool $running
 * @var bool $link      Bild auf die Detailseite verlinken
 * @var bool $klein    Kleine Fassung (Liste) statt der Detailgröße
 */
$id = (int) $website['id'];
$running = $running ?? false;
$link = $link ?? false;
$klein = $klein ?? false;
?>
<div class="sv-shot<?= $exists ? '' : ' sv-shot-empty' ?>">
    <?php if ($exists): ?>
        <?php if ($link): ?><a href="/websites/<?= $id ?>" class="d-block"><?php endif; ?>
            <img src="/websites/<?= $id ?>/screenshot<?= $klein ? '?size=klein' : '' ?>" alt="<?= e(t('shot.alt', ['domain' => (string) $website['domain']])) ?>"
                 loading="lazy" decoding="async">
        <?php if ($link): ?></a><?php endif; ?>
    <?php else: ?>
        <div class="sv-shot-placeholder">
            <?= icon('websites') ?>
            <span class="sv-mono small"><?= e((string) $website['domain']) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($running): ?>
        <span class="sv-shot-badge">
            <span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span>
            <?= e(t('shot.running')) ?>
        </span>
    <?php endif; ?>
</div>
