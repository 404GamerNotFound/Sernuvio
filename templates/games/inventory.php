<?php
$known = array_column($servers, null, 'ptero_server_id');
?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.servers_heading')) ?></h2></div>
    <?php if ($admin && ($opsError !== null || !$clientConfigured)): ?>
        <div class="card-body border-bottom">
            <p class="mb-2 text-secondary"><?= e($opsError ?? t('games.ops_not_configured')) ?></p>
            <a href="#game-connection"><?= e(t('games.settings_heading')) ?></a>
        </div>
    <?php endif; ?>
    <?php if ($inventory === [] || ($inventory === null && $servers === [])): ?>
        <p class="card-body mb-0 text-secondary"><?= e(t('games.no_servers')) ?></p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col"><?= e(t('games.server_name')) ?></th>
                        <th scope="col"><?= e(t('games.egg')) ?></th>
                        <th scope="col"><?= e(t($admin ? 'games.node' : 'games.connect_address')) ?></th>
                        <th scope="col"><?= e(t('games.limits')) ?></th>
                        <th scope="col"><span class="visually-hidden"><?= e(t('games.manage')) ?></span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($inventory ?? $servers as $server): ?>
                        <?php $local = $inventory === null ? $server : ($known[$server['internal_id'] ?? 0] ?? []); ?>
                        <tr>
                            <td class="fw-semibold"><?= e($server['name']) ?></td>
                            <td><?= e($local['egg_name'] ?? '—') ?></td>
                            <td><?= e($admin ? ($server['node'] ?? '—') : ($server['address'] ?? '—')) ?></td>
                            <td class="small text-secondary">
                                <?= (int) ($server['limits']['memory'] ?? $local['memory_mb'] ?? 0) ?> MB ·
                                <?= (int) ($server['limits']['disk'] ?? $local['disk_mb'] ?? 0) ?> MB ·
                                <?= (int) ($server['limits']['cpu'] ?? $local['cpu_percent'] ?? 0) ?> %
                            </td>
                            <td class="text-end">
                                <?php if ($inventory !== null): ?>
                                    <a class="btn btn-sm sv-chip" href="/games/<?= e($server['identifier']) ?>"><?= e(t('games.manage')) ?></a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
