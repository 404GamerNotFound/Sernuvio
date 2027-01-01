<?php
/**
 * @var bool $ready @var string $setupProblem @var array<string, mixed>|null $job Einrichtung
 * @var array<string, mixed>|null $state siehe DockerApps::overview() @var string $error
 * @var list<array<string, mixed>> $rows eigene Container @var list<string> $images für Webseiten freigegeben
 */
use Sernuvio\Core\Containers;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\DockerCatalog;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;

$laeuft = $job !== null && in_array($job['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);
$protokoll = $job === null ? '' : implode("\n", array_slice(explode("\n", rtrim((string) $job['log'])), -20));
$eigene = array_map(static fn (array $r): array => ['row' => $r, 'z' => Containers::state($r, $state)], $rows);
$warten = $laeuft || array_filter($eigene, static fn (array $x): bool => $x['z']['busy']) !== [];
$andere = array_filter($state['containers'] ?? [], static fn (array $c): bool => ($c['own'] ?? 0) === 0);
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4"<?= $warten ? ' data-sv-poll="5"' : '' ?>>
    <div>
        <h1 class="h4 mb-1"><?= e(t('docker.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('docker.server_intro')) ?></p>
    </div>
    <?php if ($ready): ?><a class="btn btn-primary d-inline-flex align-items-center gap-2" href="/containers/new"><?= icon('add') ?><?= e(t('ct.new')) ?></a><?php endif; ?>
</div>

<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if (!$ready): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('docker.setup_title')) ?></h2></div>
    <div class="card-body">
        <?php if ($laeuft): ?>
            <p class="d-flex gap-2"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('secaudit.tool_running')) ?></span></p>
            <?php if ($protokoll !== ''): ?><pre class="sv-job-log mb-0"><?= e($protokoll) ?></pre><?php endif; ?>
        <?php else: ?>
            <p class="text-secondary"><?= e(t('docker.setup_hint')) ?></p>
            <?php if ($job !== null && $job['status'] === UpdateManager::JOB_FAILED): ?>
                <div class="alert alert-danger" role="alert"><p class="mb-1"><?= e(t('secaudit.tool_failed')) ?></p><pre class="sv-job-log mb-0"><?= e($protokoll) ?></pre></div>
            <?php endif; ?>
            <?php if ($setupProblem !== ''): ?>
                <div class="alert alert-warning mb-0" role="alert"><?= e($setupProblem) ?><br><code>sudo sernuvio-docker --setup</code></div>
            <?php else: ?>
                <form method="post" action="/containers/setup"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= e(t('docker.setup_title')) ?></button></form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($ready): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('ct.own')) ?></h2></div>
    <?php if ($eigene === []): ?>
        <div class="card-body">
            <p class="text-secondary"><?= e(t('ct.none')) ?></p>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach (Containers::PRESETS as $kennung => $x): ?><a class="btn btn-sm sv-chip" href="/containers/new?preset=<?= e($kennung) ?>"><?= e($x['name']) ?></a><?php endforeach; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($eigene as ['row' => $r, 'z' => $z]): ?>
                <a class="list-group-item list-group-item-action d-flex align-items-center gap-3 py-3" href="/containers/<?= (int) $r['id'] ?>">
                    <?= icon('package', 'text-secondary flex-shrink-0') ?>
                    <span class="min-w-0 flex-grow-1"><span class="fw-medium d-block text-break"><?= e($r['name']) ?></span><span class="small text-secondary sv-mono d-block text-break"><?= e($r['image']) ?></span></span>
                    <?php if ($z['state'] === 'running'): ?><span class="small text-secondary text-end d-none d-sm-block"><?= e($z['live']['cpu']) ?><br><?= e(explode(' / ', (string) $z['live']['memory'])[0]) ?></span><?php endif; ?>
                    <?= View::partial('containers/status', ['state' => $z['state']]) ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if ($andere !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('ct.others')) ?></h2></div>
    <div class="list-group list-group-flush">
        <?php foreach ($andere as $c): ?>
            <?php
            $ziel = $c['website'] > 0 ? '/websites/' . (int) $c['website'] . '/docker' : (($c['manage'] ?? false) ? '/containers/other?name=' . rawurlencode((string) $c['name']) : '');
            $wer = $c['website'] > 0 ? (string) $c['domain'] : (DockerApps::isGameServer((string) $c['name']) ? t('docker.game_server') : (string) $c['name']);
            $bild = DockerCatalog::keyOf((string) $c['image']);
            $tag = $ziel === '' ? 'div' : 'a';
            ?>
            <<?= $tag ?> class="list-group-item d-flex align-items-center gap-3<?= $ziel === '' ? '' : ' list-group-item-action' ?>"<?= $ziel === '' ? '' : ' href="' . e($ziel) . '"' ?>>
                <span class="min-w-0 flex-grow-1"><span class="fw-medium d-block text-break"><?= e($wer) ?></span><span class="small text-secondary d-block text-break"><?= e($bild !== null ? DockerCatalog::apps()[$bild]['name'] : (string) $c['image']) ?></span></span>
                <span class="small text-secondary text-end d-none d-sm-block"><?= e($c['cpu']) ?><br><?= e(explode(' / ', (string) $c['memory'])[0]) ?></span>
                <?= View::partial('containers/status', ['state' => in_array($c['state'], ['running', 'restarting', 'paused'], true) ? $c['state'] : 'stopped']) ?>
            </<?= $tag ?>>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($state !== null && $state['size'] !== ''): ?>
<section class="card mb-4"><div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
    <div><div class="fw-medium"><?= e(t('docker.images_size', ['count' => $state['images'], 'size' => $state['size']])) ?></div><div class="small text-secondary"><?= e(t('ct.prune_hint')) ?></div></div>
    <form method="post" action="/containers/prune" data-sv-confirm="<?= e(t('ct.prune_confirm')) ?>"><?= csrf_field() ?><button class="btn btn-sm sv-chip" type="submit"><?= e(t('ct.prune')) ?></button></form>
</div></section>
<?php endif; ?>

<details class="card mb-4">
    <summary class="card-header bg-transparent fw-medium"><?= e(t('docker.allowed')) ?></summary>
    <ul class="list-group list-group-flush">
        <?php foreach ($images as $bild): ?>
            <?php $kennung = DockerCatalog::keyOf($bild); ?>
            <li class="list-group-item"><?php if ($kennung !== null): ?><span class="fw-medium"><?= e(DockerCatalog::apps()[$kennung]['name']) ?></span><?php endif; ?><span class="sv-mono small text-secondary text-break d-block"><?= e($bild) ?></span></li>
        <?php endforeach; ?>
    </ul>
    <div class="card-footer bg-transparent small text-secondary"><?= e(t('docker.allow_hint')) ?><br><code>sudo sernuvio-docker --allow ghcr.io/example/app:1.0</code></div>
</details>
<?php endif; ?>
