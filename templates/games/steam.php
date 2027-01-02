<?php
/** SteamCMD auf der Seite der Spieleserver, auch wenn es noch nicht eingerichtet ist. @var bool $ready @var list<array<string, mixed>> $servers @var array<int, string> $states */
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\View;
?>
<section class="card mb-4" id="steam">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <h2 class="h5 mb-0"><?= e(t('steam.title')) ?></h2>
        <a class="btn btn-sm sv-chip" href="/steam"><?= e(t($ready ? 'steam.open' : 'steam.setup_heading')) ?></a>
    </div>
    <?php if ($servers === []): ?>
        <p class="card-body mb-0 text-secondary"><?= e(t('steam.subtitle')) ?></p>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($servers as $s): ?>
                <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="/steam/<?= (int) $s['id'] ?>">
                    <span class="min-w-0 flex-grow-1">
                        <span class="fw-medium d-block text-truncate text-body"><?= e($s['name']) ?></span>
                        <span class="small text-secondary d-block"><?= e(SteamCatalog::name((string) $s['game'])) ?></span>
                    </span>
                    <?php if (isset($states[(int) $s['id']])): ?><?= View::partial('steam/status', ['m' => ['busy' => false, 'installed' => true, 'status' => $states[(int) $s['id']]]]) ?><?php endif; ?>
                    <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
