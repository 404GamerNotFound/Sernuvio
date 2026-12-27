<?php
/**
 * @var bool $ready @var string $unsupported @var string $setupProblem
 * @var ?array<string, mixed> $job Einrichtung
 * @var ?array<string, mixed> $state siehe SteamManager::normalize()
 * @var ?string $error
 * @var list<array<string, mixed>> $servers
 */
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

$laeuft = !$ready && $job !== null && in_array($job['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);
$beschaeftigt = $laeuft || array_filter($state['servers'] ?? [], static fn (array $m): bool => $m['busy'] || in_array($m['status'], ['starting', 'stopping'], true)) !== [];
$protokoll = $job === null ? '' : implode("\n", array_slice(explode("\n", rtrim((string) $job['log'])), -20));
?>
<div class="mb-4"<?= $beschaeftigt ? ' data-sv-poll="5"' : '' ?>>
    <h1 class="h4 mb-1"><?= e(t('steam.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('steam.subtitle')) ?></p>
</div>

<?php if ($error !== null): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($unsupported !== '' && !$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e(t('steam.unsupported_' . $unsupported)) ?></div>
<?php elseif ($laeuft): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('steam.setup_running')) ?></h2></div>
    <div class="card-body">
        <p class="d-flex gap-2"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('steam.setup_running_hint')) ?></span></p>
        <?php if ($protokoll !== ''): ?><pre class="sv-job-log mb-0"><?= e($protokoll) ?></pre><?php endif; ?>
    </div>
</section>
<?php elseif (!$ready): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('steam.setup_heading')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('steam.setup_intro')) ?></p>
        <?php if ($job !== null && $job['status'] === UpdateManager::JOB_FAILED): ?>
            <div class="alert alert-danger" role="alert"><p class="mb-1"><?= e(t('steam.setup_failed')) ?></p><pre class="sv-job-log mb-0"><?= e($protokoll) ?></pre></div>
        <?php endif; ?>
        <?php if ($setupProblem !== ''): ?>
            <div class="alert alert-warning mb-0" role="alert"><?= e($setupProblem) ?></div>
        <?php else: ?>
        <form method="post" action="/steam/setup">
            <?= csrf_field() ?>
            <p class="small"><?= e(t('steam.license')) ?> <a href="https://store.steampowered.com/subscriber_agreement/" target="_blank" rel="noopener noreferrer"><?= e(t('steam.license_link')) ?></a></p>
            <button class="btn btn-primary" type="submit"><?= e(t('steam.setup_button')) ?></button>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($servers !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('steam.list')) ?></h2></div>
    <div class="list-group list-group-flush">
        <?php foreach ($servers as $s): $m = $state['servers'][(int) $s['id']] ?? null; ?>
            <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="/steam/<?= (int) $s['id'] ?>">
                <span class="min-w-0 flex-grow-1">
                    <span class="fw-medium d-block text-truncate"><?= e($s['name']) ?></span>
                    <span class="small text-secondary d-block"><?= e(SteamCatalog::name((string) $s['game'])) ?><?= $m !== null && $m['port'] > 0 ? ' · ' . e($state['address'] . ':' . $m['port']) : '' ?></span>
                </span>
                <?= View::partial('steam/status', ['m' => $m]) ?>
                <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($ready): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('steam.choose')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('steam.choose_intro')) ?></p>
        <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-3 g-2">
            <?php foreach (SteamCatalog::GAMES as $kennung => $spiel): ?>
                <div class="col"><a class="sv-steam-game" href="/steam/new?game=<?= e($kennung) ?>">
                    <span class="fw-medium d-block"><?= e(SteamCatalog::name($kennung)) ?></span>
                    <span class="small text-secondary"><?= e($kennung === SteamCatalog::CUSTOM ? t('steam.custom_hint') : t('steam.needs', ['disk' => $spiel['disk'], 'memory' => intdiv($spiel['memory'], 1024)])) ?></span>
                </a></div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>
