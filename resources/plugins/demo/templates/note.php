<h1 class="h4 mb-1"><?= e($plugin->t('title')) ?></h1>
<p class="text-secondary"><?= e($website['domain']) ?></p>
<form method="post" class="card card-body">
    <?= csrf_field() ?>
    <label class="form-label" for="demo-text"><?= e($plugin->t('label')) ?></label>
    <textarea class="form-control mb-3" id="demo-text" name="text" rows="8"><?= e($text) ?></textarea>
    <div><button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
</form>
