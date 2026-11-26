<?php
$id = (int) $website['id'];
$remote = $website['hosting_server_id'] !== null;
?>
<section class="card mb-3">
    <div class="card-body">
        <h2 class="h5"><?= e(t('hosting.placement')) ?></h2>
        <div><?= e($node['name'] ?? t($remote ? 'hosting.unavailable' : 'hosting.primary')) ?></div>
        <?= \Sernuvio\Core\View::partial('websites/hosting-address', ['address' => $address, 'domain' => $website['domain']]) ?>
        <?php if ($pending): ?>
            <p class="text-body-secondary mt-3"><?= e(t('hosting.pending')) ?></p>
            <form method="post" action="/websites/<?= $id ?>/hosting/retry">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= e(t('hosting.retry')) ?></button>
            </form>
        <?php endif; ?>
    </div>
</section>
