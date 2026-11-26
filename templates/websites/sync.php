<?php
declare(strict_types=1);

$sourceAddress ??= null;
?>
<section class="card mt-3" id="website-sync">
    <div class="card-body">
        <h2 class="h5"><?= e(t('website_sync.title')) ?></h2>
        <?php if ($servers === [] && $sourceAddress !== null): ?>
            <p class="small text-body-secondary mb-0">
                <?= e(t('website_sync.configure_on_source', ['address' => $sourceAddress])) ?>
            </p>
        <?php elseif ($servers === []): ?>
            <p class="small text-body-secondary"><?= e(t('website_sync.no_targets')) ?></p>
            <a class="btn sv-chip" href="/settings/system/sync"><?= e(t('website_sync.server_setup')) ?></a>
        <?php else: ?>
            <p class="text-secondary small"><?= e(t('website_sync.site_hint', ['minutes' => \Sernuvio\Core\WebsiteSync::INTERVAL_MINUTES])) ?></p>
            <form method="post" action="/websites/<?= (int) $websiteId ?>/sync">
                <?= csrf_field() ?>
                <fieldset class="mb-3">
                    <legend class="h6"><?= e(t('website_sync.targets')) ?></legend>
                    <?php foreach ($servers as $server): ?>
                        <?php
                        $id = (int) $server['id'];
                        $target = $targets[$id] ?? null;
                        $state = match ($target['status'] ?? null) {
                            'running' => t('website_sync.running'),
                            'ok' => t('website_sync.ok'),
                            'warning' => t('website_sync.warning'),
                            'snapshot' => t('website_sync.snapshot_failed'),
                            'failed' => t('website_sync.failed'),
                            'pending' => t('website_sync.pending'),
                            default => '',
                        };
                        ?>
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="checkbox" name="sync_servers[]" id="sync-target-<?= $id ?>"
                                   value="<?= $id ?>"<?= $target === null ? '' : ' checked' ?>>
                            <label class="form-check-label" for="sync-target-<?= $id ?>">
                                <?= e($server['name']) ?> <span class="text-secondary sv-mono"><?= e($server['address']) ?></span>
                            </label>
                            <?php if ($state !== ''): ?>
                                <div class="small text-secondary">
                                    <?= e($state) ?>
                                    <?php if ((int) $target['last_success'] > 0): ?>
                                        · <?= e(t('website_sync.last_success', ['time' => date('Y-m-d H:i', (int) $target['last_success'])])) ?>
                                    <?php endif; ?>
                                    <?php if ((int) ($target['last_return'] ?? 0) > 0): ?>
                                        · <a href="/websites/<?= (int) $websiteId ?>#sv-backups">
                                                <?= e(t('website_sync.return_received', ['time' => date('Y-m-d H:i', (int) $target['last_return'])])) ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
                <button class="btn btn-primary" type="submit"><?= e(t('common.save')) ?></button>
                <button class="btn sv-chip" type="submit" name="intent" value="sync_now"><?= e(t('website_sync.sync_now')) ?></button>
                <a class="btn sv-chip" href="/settings/system/sync"><?= e(t('website_sync.server_setup')) ?></a>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php if (($mirrorLink ?? null) !== null): ?>
    <section class="card mt-3" id="website-mirror">
        <div class="card-body">
            <h2 class="h5"><?= e(t('website_sync.editable_mirror')) ?></h2>
            <p class="small text-secondary"><?= e(t('website_sync.return_hint')) ?></p>
            <?php if ((int) $mirrorLink['last_return'] > 0): ?>
                <p class="small"><?= e(t('website_sync.return_sent', ['time' => date('Y-m-d H:i', (int) $mirrorLink['last_return'])])) ?></p>
            <?php endif; ?>
            <form method="post" action="/websites/<?= (int) $websiteId ?>/sync/mirror">
                <?= csrf_field() ?>
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" name="return_enabled" id="return-enabled"
                        <?= (bool) $mirrorLink['return_enabled'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="return-enabled"><?= e(t('website_sync.return_enabled')) ?></label>
                </div>
                <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                <?php if ($mirrorLink['status'] === 'repair'): ?>
                    <button type="submit" class="btn sv-chip" name="intent" value="resume"><?= e(t('website_sync.mirror_resume')) ?></button>
                <?php else: ?>
                    <button type="submit" class="btn sv-chip" name="intent" value="sync_now"><?= e(t('website_sync.return_now')) ?></button>
                <?php endif; ?>
            </form>
        </div>
    </section>
<?php endif; ?>
