<?php
/**
 * @var array{enabled: bool, base_url: string, owner_user_id: int, location_id: int, port_range: string, key_set: bool, client_key_set: bool} $settings
 * @var list<array{id: int, short: string}> $locations
 * @var list<array{id: int, name: string, nest_id: int, nest: string}> $eggs
 * @var list<array<string, mixed>> $servers
 * @var ?array $inventory
 * @var ?string $opsError
 * @var ?string $error
 * @var ?array<string, mixed> $setup nur für Administratoren, siehe games/setup.php
 */
// Vor der Einrichtung gibt es nichts zu verwalten: Dann steht nur die Installation da
$eigenes = ($setup['mode'] ?? '') === \Sernuvio\Core\GameSetup::NEW;
$leer = $eigenes && $servers === [];
$nests = [];
foreach ($eggs as $egg) {
    $nests[$egg['nest']][] = $egg;
}
$fits = \Sernuvio\Core\GameQuota::form($quota, $admin)['fits'];
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('games.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t($admin ? 'games.subtitle' : 'games.customer_subtitle')) ?></p>
    </div>
</div>

<?php if ($error !== null): ?>
    <div class="alert alert-warning" role="alert"><?= e($admin ? t('games.panel_unreachable', ['error' => $error]) : t('games.customer_unavailable')) ?></div>
<?php endif; ?>

<?php if ($setup !== null): ?><?= \Sernuvio\Core\View::partial('games/setup', $setup) ?><?php endif; ?>

<?php if (!$leer): ?><?= \Sernuvio\Core\View::partial('games/inventory', ['inventory' => $inventory, 'servers' => $servers, 'opsError' => $opsError, 'clientConfigured' => $settings['enabled'] && $settings['client_key_set'], 'admin' => $admin]) ?><?php endif; ?>

<?php if (!$admin): ?>
    <section class="card mb-4">
        <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.quota_heading')) ?></h2></div>
        <dl class="card-body row mb-0">
            <?php foreach ($quota as $field => $entry): ?>
                <div class="col-6 col-lg-3 mb-2">
                    <dt class="small text-secondary"><?= e(t('games.quota_' . $field)) ?></dt>
                    <dd class="mb-0"><?= $entry['used'] ?> / <?= e($entry['limit'] === 0 ? t('plan.unlimited') : $entry['limit']) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    </section>
<?php endif; ?>

<?php if ($canCreate && !$leer): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.create_heading')) ?></h2></div>
    <div class="card-body">
        <?php if (!$settings['enabled'] || !$settings['key_set']): ?>
            <p class="text-secondary mb-0"><?= e(t($admin ? 'games.not_configured' : 'games.customer_unavailable')) ?></p>
        <?php elseif ($pending): ?>
            <p><?= e(t('games.provision_pending')) ?></p>
            <form method="post" action="/games/retry">
                <?= csrf_field() ?>
                <button class="btn btn-primary" type="submit"><?= e(t('games.provision_retry')) ?></button>
            </form>
        <?php elseif (!$fits): ?>
            <p class="text-secondary mb-0"><?= e(t('games.capacity_exhausted')) ?></p>
        <?php elseif ($eggs === []): ?>
            <p class="text-secondary mb-0"><?= e(t('games.no_eggs')) ?><?php if ($admin): ?> <a href="/games/eggs"><?= e(t('eggs.manage')) ?></a><?php endif; ?></p>
        <?php else: ?>
            <form method="get" action="/games/new" class="row g-3 align-items-end">
                <div class="col-md-6">
                    <label class="form-label" for="egg"><?= e(t('games.egg')) ?></label>
                    <select class="form-select" id="egg" name="egg" required>
                        <?php foreach ($nests as $nest => $liste): ?>
                            <optgroup label="<?= e($nest) ?>">
                                <?php foreach ($liste as $egg): ?>
                                    <option value="<?= (int) $egg['id'] ?>"><?= e($egg['name']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <button class="btn btn-primary" type="submit"><?= e(t('games.next')) ?></button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($admin): ?>
<?php if ($eigenes): ?><details class="mb-4"><summary class="mb-3"><?= e(t('games.setup_existing')) ?></summary><?php endif; ?>
<form method="post" action="/games/settings" class="card mb-4" id="game-connection">
    <?= csrf_field() ?>
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('games.settings_heading')) ?></h2></div>
    <div class="card-body">
        <div class="form-check form-switch mb-4">
            <input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1"
                   <?= $settings['enabled'] ? 'checked' : '' ?>>
            <label class="form-check-label" for="enabled"><?= e(t('games.enabled')) ?></label>
        </div>
        <div class="row g-3 mb-3">
            <div class="col-md-8">
                <label class="form-label" for="base_url"><?= e(t('games.base_url')) ?></label>
                <input class="form-control" id="base_url" name="base_url" type="url" value="<?= e($settings['base_url']) ?>"
                       placeholder="https://panel.example.com">
            </div>
            <div class="col-md-4">
                <label class="form-label" for="owner_user_id"><?= e(t('games.owner')) ?></label>
                <input class="form-control" id="owner_user_id" name="owner_user_id" type="number" min="1"
                       value="<?= (int) $settings['owner_user_id'] ?>">
                <div class="form-text"><?= e(t('games.owner_hint')) ?></div>
            </div>
            <div class="col-12">
                <label class="form-label" for="api_key"><?= e(t('games.api_key')) ?></label>
                <input class="form-control" id="api_key" name="api_key" type="password" autocomplete="new-password"
                       placeholder="<?= e($settings['key_set'] ? t('games.key_keep') : '') ?>">
                <div class="form-text"><?= e(t('games.api_key_hint')) ?></div>
            </div>
            <div class="col-12">
                <label class="form-label" for="client_api_key"><?= e(t('games.client_api_key')) ?></label>
                <input class="form-control" id="client_api_key" name="client_api_key" type="password" autocomplete="new-password"
                       placeholder="<?= e($settings['client_key_set'] ? t('games.key_keep') : 'ptlc_…') ?>">
                <div class="form-text"><?= e(t('games.client_api_key_hint')) ?></div>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="location_id"><?= e(t('games.location')) ?></label>
                <?php if ($locations !== []): ?>
                    <select class="form-select" id="location_id" name="location_id">
                        <?php foreach ($locations as $location): ?>
                            <option value="<?= (int) $location['id'] ?>" <?= $settings['location_id'] === $location['id'] ? 'selected' : '' ?>>
                                <?= e($location['short']) ?> (#<?= (int) $location['id'] ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                <?php else: ?>
                    <input class="form-control" id="location_id" name="location_id" type="number" min="0"
                           value="<?= (int) $settings['location_id'] ?>">
                <?php endif; ?>
            </div>
            <div class="col-md-6">
                <label class="form-label" for="port_range"><?= e(t('games.port_range')) ?></label>
                <input class="form-control" id="port_range" name="port_range" value="<?= e($settings['port_range']) ?>">
                <div class="form-text"><?= e(t('games.port_range_hint')) ?></div>
            </div>
        </div>
    </div>
    <div class="card-footer bg-transparent d-flex flex-wrap gap-2">
        <button class="btn btn-primary" type="submit"><?= e(t('games.save')) ?></button>
    </div>
</form>

<form method="post" action="/games/test" class="card mb-4">
    <?= csrf_field() ?>
    <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
        <p class="mb-0 text-secondary"><?= e(t('games.test_hint')) ?></p>
        <button class="btn sv-chip" type="submit"><?= e(t('games.test')) ?></button>
    </div>
</form>
<?php if ($eigenes): ?></details><?php endif; ?>
<?php endif; ?>
