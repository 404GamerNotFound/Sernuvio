<?php
declare(strict_types=1);

/**
 * Plugins: was auf dem Server liegt, ein- und ausschalten.
 *
 * @var list<array<string, mixed>> $plugins
 * @var list<array<string, mixed>> $bundled
 * @var string $command
 */
$da = array_column($plugins, 'key');
$bundled = array_filter($bundled, static fn (array $m): bool => !in_array($m['key'], $da, true));
?>
<div class="mb-4">
    <h1 class="h4 mb-1"><?= e(t('plugins.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('plugins.intro')) ?></p>
</div>

<section class="card mb-3">
    <?php if ($plugins === []): ?>
        <div class="card-body text-secondary"><?= e(t('plugins.none')) ?></div>
    <?php endif; ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($plugins as $p): ?>
            <?php
            [$ton, $zustand] = match (true) {
                !$p['enabled'] => ['secondary', 'off'],
                $p['problem'] !== '' || $p['crashed'] !== null || !$p['running'] => ['danger', 'stopped'],
                default => ['success', 'on'],
            };
            $fehler = $p['problem'] !== '' ? $p['problem'] : (string) (($p['crashed'] ?? $p['failure'])['text'] ?? '');
            ?>
            <li class="list-group-item py-3">
                <div class="d-flex flex-wrap align-items-start gap-3">
                    <div class="flex-grow-1 min-w-0">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-medium"><?= e($p['name'] ?: $p['key']) ?></span>
                            <span class="badge text-bg-<?= $ton ?>"><?= e(t('plugins.state_' . $zustand)) ?></span>
                            <span class="small text-secondary"><?= e($p['version']) ?><?= $p['author'] === '' ? '' : ' · ' . e($p['author']) ?></span>
                        </div>
                        <div class="small text-secondary"><?= e($p['description']) ?></div>
                        <?php if ($fehler !== ''): ?>
                            <div class="small text-danger-emphasis text-break mt-1"><?= e($fehler) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex gap-2">
                        <?php if ($p['settings'] && $p['running']): ?>
                            <a class="btn btn-sm sv-chip" href="/settings/system/plugins/<?= e($p['key']) ?>"><?= e(t('plugins.settings')) ?></a>
                        <?php endif; ?>
                        <?php if (!$p['enabled'] || $zustand === 'stopped'): ?>
                            <?php if ($p['problem'] === ''): ?>
                                <form method="post" action="/settings/system/plugins/<?= e($p['key']) ?>/toggle"
                                      data-sv-confirm="<?= e(t('plugins.enable_confirm', ['name' => $p['name']])) ?>"><?= csrf_field() ?>
                                    <input type="hidden" name="enabled" value="1">
                                    <button type="submit" class="btn btn-sm btn-primary"><?= e(t('plugins.enable')) ?></button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($p['enabled']): ?>
                            <form method="post" action="/settings/system/plugins/<?= e($p['key']) ?>/toggle"><?= csrf_field() ?>
                                <input type="hidden" name="enabled" value="0">
                                <button type="submit" class="btn btn-sm sv-chip"><?= e(t('plugins.disable')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent fw-medium"><?= e(t('plugins.install')) ?></div>
    <div class="card-body">
        <p><?= e(t('plugins.install_text')) ?></p>
        <pre class="sv-job-log mb-0"><?= e($command) ?> install mein-plugin.zip</pre>
    </div>
    <?php if ($bundled !== []): ?>
        <ul class="list-group list-group-flush border-top">
            <?php foreach ($bundled as $m): ?>
                <li class="list-group-item">
                    <span class="fw-medium"><?= e($m['name']) ?></span>
                    <span class="d-block small text-secondary"><?= e($m['description']) ?></span>
                    <code class="small text-break"><?= e($command) ?> install <?= e($m['key']) ?></code>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
