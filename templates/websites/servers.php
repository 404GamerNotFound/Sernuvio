<?php
declare(strict_types=1);

$unavailable = array_diff($assignedServers, array_keys($availableServers));
$mode = match (count($assignedServers)) {
    0 => t('cluster.mode_local'),
    1 => t('cluster.mode_single'),
    default => t('cluster.mode_balanced'),
};
?>
<form class="card mt-3" method="post" action="/websites/<?= (int) $websiteId ?>/servers">
    <div class="card-body">
        <?= csrf_field() ?>
        <fieldset>
            <legend class="h5 mb-2"><?= e(t('cluster.placement')) ?></legend>
            <p class="text-secondary small mb-2"><?= e(t('cluster.placement_hint')) ?></p>
            <p class="small mb-3"><?= e($mode) ?></p>
            <?php if ($unavailable !== []): ?>
                <p class="alert alert-warning py-2 small">
                    <?= e(t('cluster.unavailable', ['servers' => implode(', ', $unavailable)])) ?>
                </p>
            <?php endif; ?>
            <?php foreach ($availableServers as $serverId => $serverName): ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="servers[]"
                           id="placement-<?= e($serverId) ?>" value="<?= e($serverId) ?>"
                           <?= in_array($serverId, $assignedServers, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="placement-<?= e($serverId) ?>"><?= e($serverName) ?></label>
                </div>
            <?php endforeach; ?>
        </fieldset>
        <button class="btn btn-primary mt-3" type="submit"><?= e(t('common.save')) ?></button>
    </div>
</form>
