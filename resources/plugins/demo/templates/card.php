<div class="card mb-4">
    <div class="card-header bg-transparent fw-medium"><?= e($plugin->t('title')) ?></div>
    <ul class="list-group list-group-flush">
        <?php foreach ($notes as $n): ?>
            <li class="list-group-item"><span class="fw-medium"><?= e($n['domain']) ?></span>
                <div class="demo-note small text-secondary"><?= e(mb_substr($n['text'], 0, 200)) ?></div></li>
        <?php endforeach; ?>
    </ul>
</div>
