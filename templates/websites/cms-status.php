<?php
declare(strict_types=1);

use Sernuvio\Core\CmsCatalog;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\View;

$product = CmsCatalog::entries()[$job['cms']] ?? null;
if ($product === null) {
    return;
}
$working = in_array($job['state'], ['queued', 'installing'], true);
?>
<div class="card mb-4" <?= $working ? 'data-sv-poll="5"' : '' ?>>
    <div class="card-body">
        <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
            <div>
                <h2 class="h5 mb-1"><?= e($product['name']) ?><?= isset($job['version']) ? ' ' . e($job['version']) : '' ?></h2>
                <?php if ($working): ?>
                    <p class="text-body-secondary mb-0" role="status"><?= e(t('cms.working')) ?></p>
                <?php elseif ($job['state'] === 'installed'): ?>
                    <p class="text-body-secondary mb-0"><?= e(t('cms.installed')) ?></p>
                <?php elseif ($job['state'] === 'interrupted'): ?>
                    <p class="text-warning-emphasis mb-0"><?= e(t('cms.interrupted')) ?></p>
                <?php else: ?>
                    <?php $reason = [
                        'download' => t('cms.error_download'), 'release' => t('cms.error_release'),
                        'archive' => t('cms.error_archive'), 'files' => t('cms.error_files'),
                        'php' => t('cms.error_php'), 'mysql' => t('cms.error_mysql'),
                        'setup' => t('cms.error_setup'), 'webserver' => t('cms.error_webserver'),
                        'quota' => t('cms.error_quota'),
                    ][$job['error'] ?? ''] ?? t('cms.error_setup'); ?>
                    <p class="text-danger-emphasis mb-0"><?= e($reason) ?></p>
                <?php endif; ?>
            </div>
            <?php if ($job['state'] === 'installed'): ?>
                <a class="btn sv-chip" target="_blank" rel="noopener noreferrer"
                   href="<?= e(((bool) $website['ssl_enabled'] ? 'https://' : 'http://') . $website['domain'] . $product['login']) ?>">
                    <?= icon('external') ?> <?= e(t('cms.open_admin')) ?>
                </a>
            <?php endif; ?>
        </div>
        <?php if ($job['state'] === 'failed' && (!empty($website['hosted_cms']) || CmsInstaller::available((string) $job['cms']))): ?>
            <details class="mt-3">
                <summary><?= e(t('cms.retry')) ?></summary>
                <form method="post" action="/websites/<?= (int) $website['id'] ?>/cms/retry" class="mt-3">
                    <?= csrf_field() ?>
                    <?= View::partial('websites/cms-account') ?>
                    <button class="btn btn-primary mt-3" type="submit"><?= e(t('cms.retry')) ?></button>
                </form>
            </details>
        <?php endif; ?>
    </div>
</div>
