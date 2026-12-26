<?php
declare(strict_types=1);

/**
 * Docker auf diesem Server: Einrichtung, freigegebene Apps, alle Container.
 *
 * @var bool $ready
 * @var list<string> $images
 * @var array{containers: list<array<string, mixed>>, images: string, size: string, reclaimable: string}|null $overview
 * @var string $error
 */
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\DockerCatalog;

$ton = ['running' => 'success', 'restarting' => 'warning', 'paused' => 'warning', 'dead' => 'danger'];
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('docker.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('docker.server_intro')) ?></p>
</div>

<?php if (!$ready): ?>
    <section class="card mb-3">
        <div class="card-body">
            <h2 class="h6"><?= e(t('docker.setup_title')) ?></h2>
            <p><?= e(t('docker.setup_text')) ?></p>
            <pre class="sv-job-log mb-2">sudo sernuvio-docker --setup</pre>
            <p class="small text-secondary mb-0"><?= e(t('docker.setup_hint')) ?></p>
        </div>
    </section>
<?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert-warning" role="alert"><?= e($error) ?></div><?php endif; ?>

<?php if ($overview !== null): ?>
    <section class="card mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
            <span class="fw-medium"><?= e(t('docker.containers')) ?></span>
            <?php if ($overview['size'] !== ''): ?>
                <span class="small text-secondary"><?= e(t('docker.images_size', ['count' => $overview['images'], 'size' => $overview['size']])) ?></span>
            <?php endif; ?>
        </div>
        <?php if ($overview['containers'] === []): ?>
            <div class="card-body text-secondary"><?= e(t('docker.no_containers')) ?></div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead><tr>
                        <th scope="col"><?= e(t('docker.container')) ?></th>
                        <th scope="col"><?= e(t('docker.state')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('monitor.cpu')) ?></th>
                        <th scope="col" class="text-end"><?= e(t('monitor.memory')) ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($overview['containers'] as $c): ?>
                            <?php $kennung = DockerCatalog::keyOf((string) $c['image']); ?>
                            <tr>
                                <td>
                                    <?php if ($c['website'] > 0): ?>
                                        <a class="fw-medium text-break" href="/websites/<?= (int) $c['website'] ?>/docker"><?= e((string) $c['domain']) ?></a>
                                    <?php else: ?>
                                        <span class="fw-medium text-break"><?= e(DockerApps::isGameServer((string) $c['name']) ? t('docker.game_server') : (string) $c['name']) ?></span>
                                    <?php endif; ?>
                                    <span class="d-block small text-secondary text-break"><?= e($kennung !== null ? DockerCatalog::apps()[$kennung]['name'] : (string) $c['image']) ?></span>
                                </td>
                                <td>
                                    <span class="text-<?= $ton[$c['state']] ?? 'secondary' ?>-emphasis"><?= e(t('docker.is_' . ($c['state'] === 'running' ? 'running' : ($c['state'] === 'restarting' ? 'restarting' : 'stopped')))) ?></span>
                                    <span class="d-block small text-secondary"><?= e((string) $c['status']) ?></span>
                                </td>
                                <td class="text-end text-nowrap"><?= e((string) $c['cpu'] ?: '—') ?></td>
                                <td class="text-end text-nowrap"><?= e((string) $c['memory'] ?: '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($ready): ?>
    <section class="card mb-3">
        <div class="card-header bg-transparent fw-medium"><?= e(t('docker.allowed')) ?></div>
        <ul class="list-group list-group-flush">
            <?php foreach ($images as $bild): ?>
                <?php $kennung = DockerCatalog::keyOf($bild); ?>
                <li class="list-group-item">
                    <?php if ($kennung !== null): ?><span class="fw-medium"><?= e(DockerCatalog::apps()[$kennung]['name']) ?></span><?php endif; ?>
                    <span class="sv-mono small text-secondary text-break d-block"><?= e($bild) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <div class="card-footer bg-transparent small text-secondary">
            <?= e(t('docker.allow_hint')) ?><br>
            <code>sudo sernuvio-docker --allow ghcr.io/example/app:1.0</code>
        </div>
    </section>
<?php endif; ?>
