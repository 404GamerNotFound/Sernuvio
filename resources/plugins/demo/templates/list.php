<h1 class="h4 mb-4"><?= e($plugin->t('title')) ?></h1>
<div class="card">
    <?php if ($notes === []): ?><div class="card-body text-secondary"><?= e($plugin->t('none')) ?></div><?php endif; ?>
    <ul class="list-group list-group-flush">
        <?php foreach ($notes as $n): ?>
            <li class="list-group-item">
                <a class="fw-medium" href="<?= e($plugin->websiteUrl((int) $n['website_id'], 'notes')) ?>"><?= e($n['domain']) ?></a>
                <div class="demo-note small"><?= e($n['text']) ?></div>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
