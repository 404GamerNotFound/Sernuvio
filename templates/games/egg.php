<?php
declare(strict_types=1);

/** @var array<string, mixed> $egg siehe GameEggs::egg() */
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
    <h1 class="h4 mb-1"><?= e($egg['name']) ?></h1>
    <a class="btn btn-primary" href="/games/new?egg=<?= (int) $egg['id'] ?>"><?= e(t('games.create_heading')) ?></a>
</div>
<p class="text-secondary"><?= e($egg['author']) ?></p>
<?php if ($egg['description'] !== ''): ?><p class="text-break"><?= nl2br(e($egg['description'])) ?></p><?php endif; ?>

<section class="card mb-4">
    <div class="card-body">
        <h2 class="h6"><?= e(t('eggs.startup')) ?></h2>
        <pre class="sv-job-log"><?= e($egg['startup']) ?></pre>
        <h2 class="h6 mt-3"><?= e(t('eggs.images')) ?></h2>
        <ul class="mb-0"><?php foreach ($egg['images'] as $bild): ?><li><code><?= e($bild) ?></code></li><?php endforeach; ?></ul>
    </div>
</section>

<?php if ($egg['variables'] !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('eggs.variables')) ?></h2>
        <p class="small text-secondary mb-0 mt-1"><?= e(t('eggs.variables_hint')) ?></p></div>
    <div class="table-responsive">
        <table class="table mb-0 align-middle">
            <thead><tr><th><?= e(t('eggs.var_name')) ?></th><th><?= e(t('eggs.var_env')) ?></th><th><?= e(t('eggs.var_default')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($egg['variables'] as $v): ?>
                <tr><td><?= e($v['name']) ?><span class="d-block small text-secondary"><?= e($v['description']) ?></span></td>
                    <td><code><?= e($v['env']) ?></code></td><td class="text-break"><?= e($v['default']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if ($egg['script'] !== ''): ?>
<details class="mb-4">
    <summary class="mb-2"><?= e(t('eggs.script')) ?> <code><?= e($egg['container']) ?></code></summary>
    <pre class="sv-job-log"><?= e($egg['script']) ?></pre>
</details>
<?php endif; ?>
