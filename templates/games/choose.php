<?php
/** Erster Schritt der Anlage: das Spiel. @var list<array{id: int, name: string, nest: string}> $eggs @var bool $admin */
$nests = [];
foreach ($eggs as $egg) {
    $nests[$egg['nest']][] = $egg;
}
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('games.create_heading')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('games.choose_intro')) ?></p>
</div>
<?php if ($admin): ?>
    <a class="sv-steam-game h-auto d-flex align-items-center gap-3 mb-4" href="/steam">
        <?= icon('play', 'text-secondary flex-shrink-0') ?>
        <span class="min-w-0 flex-grow-1"><span class="fw-medium d-block"><?= e(t('steam.title')) ?></span><span class="small text-secondary d-block"><?= e(t('steam.hub')) ?></span></span>
        <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
    </a>
<?php endif; ?>
<?php if ($eggs === []): ?>
    <div class="alert alert-info"><?= e(t('games.no_eggs')) ?><?php if ($admin): ?> <a class="alert-link" href="/games/eggs"><?= e(t('eggs.manage')) ?></a><?php endif; ?></div>
<?php else: ?>
    <?php if (count($eggs) > 12): ?>
        <label class="visually-hidden" for="game-filter"><?= e(t('games.choose_filter')) ?></label>
        <input class="form-control mb-4" type="search" id="game-filter" placeholder="<?= e(t('games.choose_filter')) ?>" autocomplete="off" data-sv-filter="[data-game]">
    <?php endif; ?>
    <?php foreach ($nests as $nest => $liste): ?>
        <section class="mb-4" data-sv-filter-group>
            <h2 class="h6 text-secondary mb-2"><?= e($nest) ?></h2>
            <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-3 g-2">
                <?php foreach ($liste as $egg): ?>
                    <div class="col" data-game><a class="sv-steam-game fw-medium text-break" href="/games/new?egg=<?= (int) $egg['id'] ?>"><?= e($egg['name']) ?></a></div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
