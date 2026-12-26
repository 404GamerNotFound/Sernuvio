<?php
/**
 * Docker-Container einer Webseite: Zustand und Steuerung, Einstellungen, Journal.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $reason
 * @var array{image: string, internal_port: int, port: ?int, memory: int, cpus: float, env: array<string, string>, enabled: bool, configured: bool} $config
 * @var list<string> $images
 * @var int $memoryMax
 * @var float $cpuMax
 * @var array<string, mixed>|null $status
 * @var string $statusError
 * @var string|null $journal
 * @var string $state siehe DockerApps::state()
 * @var array<string, array<string, mixed>> $apps freigegebene Apps aus dem Katalog
 */
use Sernuvio\Core\DockerCatalog;

$id = (int) $website['id'];
$base = '/websites/' . $id . '/docker';
$ton = ['running' => 'success', 'loading' => 'info', 'updating' => 'info', 'starting' => 'warning', 'failed' => 'danger'][$state] ?? 'secondary';
$zustand = t('docker.state_' . $state);
$arbeitet = in_array($state, ['loading', 'updating', 'starting'], true);
$app = $config['configured'] ? DockerCatalog::keyOf($config['image']) : null;
$https = (bool) $website['ssl_enabled'];
$knopf = static function (string $aktion, string $klasse = 'sv-chip', string $frage = '') use ($base): string {
    return '<form method="post" action="' . e($base) . '/service"' . ($frage !== '' ? ' data-sv-confirm="' . e($frage) . '"' : '') . '>'
        . csrf_field() . '<input type="hidden" name="action" value="' . e($aktion) . '">'
        . '<button type="submit" class="btn btn-sm ' . e($klasse) . '">' . e(t('docker.action_' . $aktion)) . '</button></form>';
};
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('docker.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= $id ?>"><?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span></a>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e($reason) ?></div>
<?php else: ?>

<?php if (!$config['configured'] && $apps !== []): ?>
    <section class="mb-4">
        <h2 class="h6 mb-1"><?= e(t('docker.apps')) ?></h2>
        <p class="small text-secondary"><?= e(t('docker.apps_intro', ['domain' => (string) $website['domain']])) ?></p>
        <div class="row row-cols-1 row-cols-md-2 row-cols-xl-3 g-3">
            <?php foreach ($apps as $kennung => $a): ?>
                <div class="col">
                    <div class="card h-100"><div class="card-body d-flex flex-column gap-2">
                        <div class="fw-medium"><?= e($a['name']) ?></div>
                        <p class="small text-secondary mb-0"><?= e(t('docker.app_' . $kennung)) ?></p>
                        <?php if ($a['https'] && !$https): ?>
                            <p class="small mb-0 mt-auto"><?= e(t('docker.https_first')) ?> <a href="/websites/<?= $id ?>?tab=ssl"><?= e(t('docker.https_link')) ?></a></p>
                        <?php else: ?>
                            <form method="post" action="<?= e($base) ?>/app" class="mt-auto"><?= csrf_field() ?>
                                <input type="hidden" name="app" value="<?= e($kennung) ?>">
                                <button type="submit" class="btn btn-sm btn-primary" aria-label="<?= e(t('docker.app_install_named', ['name' => $a['name']])) ?>"><?= e(t('docker.app_install')) ?></button>
                            </form>
                        <?php endif; ?>
                    </div></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
<?php endif; ?>

<?php if ($config['configured'] || $images !== []): ?>
<div class="row g-3">
    <div class="col-12 col-xl-7">
        <section class="card mb-3"<?= $arbeitet ? ' data-sv-poll="5"' : '' ?>>
            <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
                <?= icon('stack', 'text-secondary') ?><span class="fw-medium"><?= e($app !== null ? DockerCatalog::apps()[$app]['name'] : t('docker.container')) ?></span>
                <span class="badge text-bg-<?= e($ton) ?>"><?= e($zustand) ?></span>
                <?php if ($config['configured']): ?>
                    <span class="small text-secondary ms-auto sv-mono"><?= e($config['image']) ?> → 127.0.0.1:<?= (int) $config['port'] ?></span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if ($statusError !== ''): ?><div class="alert alert-warning py-2 small"><?= e($statusError) ?></div><?php endif; ?>
                <?php if (!$config['configured']): ?>
                    <p class="small text-secondary mb-0"><?= e(t('docker.configure_first')) ?></p>
                <?php else: ?>
                    <?php if ($state === 'loading'): ?>
                        <p class="mb-3"><?= e(t('docker.loading_hint')) ?></p>
                    <?php elseif ($app !== null && $state === 'running'): ?>
                        <p class="mb-3"><?= e(t('docker.app_' . $app . '_after')) ?>
                            <a href="<?= $https ? 'https' : 'http' ?>://<?= e((string) $website['domain']) ?>" target="_blank" rel="noopener"><?= e((string) $website['domain']) ?></a></p>
                    <?php endif; ?>
                    <div class="d-flex flex-wrap gap-2">
                        <?php if (in_array($state, ['running', 'loading', 'updating'], true)): ?>
                            <?= $knopf('restart') ?><?= $knopf('stop', 'btn-outline-warning') ?>
                        <?php else: ?>
                            <?= $knopf('start', 'btn-primary') ?>
                        <?php endif; ?>
                        <?= $arbeitet ? '' : $knopf('pull') ?>
                        <?= $knopf('disable', 'btn-outline-danger ms-auto', t('docker.disable_confirm')) ?>
                    </div>
                    <p class="form-text mb-0 mt-2"><?= e(t($app !== null ? 'docker.app_data_hint' : 'docker.data_hint')) ?></p>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($config['configured']): ?>
        <section class="card mb-3">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('logs', 'text-secondary') ?><span class="fw-medium"><?= e(t('docker.journal')) ?></span>
                <?php if ($journal === null): ?>
                    <a class="btn btn-sm sv-chip ms-auto" href="<?= e($base) ?>?journal=1#sv-docker-journal"><?= e(t('phpapp.journal_show')) ?></a>
                <?php endif; ?>
            </div>
            <?php if ($journal !== null): ?>
                <pre class="sv-job-log mb-0" id="sv-docker-journal"><?= e($journal !== '' ? $journal : t('phpapp.journal_empty')) ?></pre>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>

    <div class="col-12 col-xl-5">
        <form class="card mb-3" method="post" action="<?= e($base) ?>/config">
            <?= csrf_field() ?>
            <div class="card-header bg-transparent fw-medium"><?= e(t($config['configured'] ? 'docker.settings' : 'docker.by_hand')) ?></div>
            <div class="card-body small">
                <label class="form-label" for="sv-docker-image"><?= e(t('docker.image')) ?></label>
                <select class="form-select form-select-sm sv-mono mb-1" id="sv-docker-image" name="image">
                    <?php foreach ($images as $bild): ?>
                        <option value="<?= e($bild) ?>" <?= $bild === $config['image'] ? 'selected' : '' ?>><?= e($bild) ?></option>
                    <?php endforeach; ?>
                </select>
                <div class="form-text mb-2"><?= e(t('docker.image_hint')) ?></div>
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label" for="sv-docker-port"><?= e(t('docker.internal_port')) ?></label>
                        <input type="number" class="form-control form-control-sm" id="sv-docker-port" name="internal_port" min="1" max="65535" value="<?= (int) $config['internal_port'] ?>">
                    </div>
                    <div class="col-4">
                        <label class="form-label" for="sv-docker-memory"><?= e(t('docker.memory')) ?></label>
                        <input type="number" class="form-control form-control-sm" id="sv-docker-memory" name="memory" min="64" max="<?= (int) $memoryMax ?>" value="<?= (int) $config['memory'] ?>">
                    </div>
                    <div class="col-4">
                        <label class="form-label" for="sv-docker-cpus"><?= e(t('docker.cpus')) ?></label>
                        <input type="number" class="form-control form-control-sm" id="sv-docker-cpus" name="cpus" min="0.1" max="<?= e((string) $cpuMax) ?>" step="0.1" value="<?= e((string) $config['cpus']) ?>">
                    </div>
                </div>
                <div class="form-text mb-2"><?= e(t('docker.port_hint')) ?></div>
                <label class="form-label" for="sv-docker-env"><?= e(t('docker.env')) ?></label>
                <textarea class="form-control form-control-sm sv-mono mb-1" id="sv-docker-env" name="env" rows="5" spellcheck="false"
                          placeholder="APP_ENV=production"><?= e(\Sernuvio\Core\NodeApps::envText($config['env'])) ?></textarea>
                <div class="form-text mb-3"><?= e(t('docker.env_hint')) ?></div>
                <button type="submit" class="btn btn-primary btn-sm"><?= e(t('docker.save')) ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php endif; ?>
