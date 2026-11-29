<?php
/**
 * Statistik: Einrichtung und Stand auf diesem Server.
 *
 * @var array<string, mixed>|null $config   Analytics::config()
 * @var array<string, mixed> $state         storage/analytics-state.json
 * @var string|null $version                Matomo-Version, nur auf dem Hauptserver
 * @var array{result: string, message: string, version: string, checked_at: int}|null $update
 * @var bool $sso                            Anmeldung in Matomo mit dem Sernuvio-Konto
 * @var string|null $connectCommand
 */
$zeit = static fn (mixed $ts): string => is_numeric($ts) ? date('d.m.Y H:i', (int) $ts) : '–';
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div>
        <h1 class="h4 mb-1"><?= e(t('analytics.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('analytics.settings_subtitle')) ?></p>
    </div>
    <?php if (($config['role'] ?? '') === 'primary'): ?>
        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1" href="<?= e((string) $config['public_path']) ?>" target="_blank" rel="noopener">
                <?= icon('external') ?><span><?= e(t('analytics.open_matomo')) ?></span>
            </a>
            <form method="post" action="/settings/system/analytics/sync">
                <?= csrf_field() ?>
                <button class="btn btn-sm btn-primary" type="submit"><?= e(t('analytics.sync_now')) ?></button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if ($config === null): ?>
    <div class="alert alert-secondary"><?= e(t('analytics.not_configured_hint')) ?></div>
<?php else: ?>
    <div class="card mb-3">
        <div class="card-body">
            <dl class="sv-kv mb-0">
                <dt><?= e(t('analytics.role')) ?></dt>
                <dd><?= e(t($config['role'] === 'primary' ? 'analytics.role_primary' : 'analytics.role_node')) ?></dd>
                <dt><?= e(t('analytics.target')) ?></dt>
                <dd class="sv-mono"><?= e((string) $config['import_url']) ?></dd>
                <?php if ($version !== null): ?>
                    <dt><?= e(t('analytics.version')) ?></dt>
                    <dd>Matomo <?= e($version) ?></dd>
                <?php endif; ?>
                <?php if ($config['role'] === 'primary'): ?>
                    <dt><?= e(t('analytics.update')) ?></dt>
                    <dd>
                        <?php if ($update === null): ?>
                            <span class="text-secondary"><?= e(t('analytics.update_never')) ?></span>
                        <?php else: ?>
                            <span class="<?= $update['result'] === 'ok' ? 'text-success' : 'text-danger' ?>"><?= e($update['message']) ?></span>
                            · <?= e($zeit($update['checked_at'])) ?>
                        <?php endif; ?>
                        <div class="small text-secondary"><?= e(t('analytics.update_hint')) ?></div>
                    </dd>
                    <dt><?= e(t('analytics.sso')) ?></dt>
                    <dd><?= e(t($sso ? 'analytics.sso_on' : 'analytics.sso_off')) ?></dd>
                <?php endif; ?>
                <?php if ($config['role'] === 'primary'): ?>
                    <dt><?= e(t('analytics.last_sync')) ?></dt>
                    <dd><?= e($zeit($state['last_sync'] ?? null)) ?>
                        <?php if (isset($state['sync'])): ?>
                            · <?= e(t('analytics.sync_result', ['sites' => (int) $state['sync']['sites'], 'created' => (int) $state['sync']['created']])) ?>
                        <?php endif; ?>
                    </dd>
                <?php endif; ?>
                <dt><?= e(t('analytics.last_import')) ?></dt>
                <dd><?= e($zeit($state['last_import'] ?? null)) ?>
                    <?php if (isset($state['import'])): ?>
                        · <?= e(t('analytics.import_result', ['sites' => (int) $state['import']['sites'], 'lines' => (int) $state['import']['lines'], 'tracked' => (int) $state['import']['tracked']])) ?>
                    <?php endif; ?>
                </dd>
            </dl>
        </div>
    </div>

    <?php foreach (array_filter([$state['sync_error'] ?? null, $state['import_error'] ?? null]) as $meldung): ?>
        <div class="alert alert-warning small"><?= e((string) $meldung) ?></div>
    <?php endforeach; ?>
    <?php foreach (array_merge($state['sync']['errors'] ?? [], $state['import']['errors'] ?? []) as $meldung): ?>
        <div class="alert alert-warning small mb-2"><?= e((string) $meldung) ?></div>
    <?php endforeach; ?>

    <?php if (($state['nodes'] ?? []) !== []): ?>
        <div class="card mb-3">
            <div class="card-header bg-transparent fw-medium"><?= e(t('analytics.nodes')) ?></div>
            <ul class="list-group list-group-flush">
                <?php foreach ((array) $state['nodes'] as $name => $ergebnis): ?>
                    <li class="list-group-item d-flex justify-content-between gap-2 small">
                        <span><?= e((string) $name) ?></span>
                        <span class="<?= $ergebnis === 'ok' ? 'text-success-emphasis' : 'text-warning-emphasis' ?>"><?= e($ergebnis === 'ok' ? t('analytics.node_ok') : (string) $ergebnis) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($connectCommand !== null): ?>
        <div class="card">
            <div class="card-header bg-transparent fw-medium"><?= e(t('analytics.connect_heading')) ?></div>
            <div class="card-body small">
                <p class="text-secondary"><?= e(t('analytics.connect_hint')) ?></p>
                <pre class="sv-mono mb-0 text-break" style="white-space: pre-wrap"><?= e($connectCommand) ?></pre>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>
