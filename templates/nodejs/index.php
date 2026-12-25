<?php
/**
 * Node.js an einer Webseite.
 *
 * Vier Teile: der Dienst (läuft er, auf welchem Port), die Einstellungen der
 * Anwendung, npm (installieren, bauen — mit laufendem Protokoll) und das
 * Journal des Dienstes.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $reason
 * @var array<string, mixed> $info
 * @var array<string, mixed>|null $job
 * @var string $log
 * @var int $offset
 * @var string $error
 * @var array<string, mixed>|null $status
 * @var string $statusError
 */
$id = (int) $website['id'];
$base = '/websites/' . $id . '/nodejs';
$laeuft = in_array((string) ($job['state'] ?? ''), ['queued', 'running', 'delegated'], true);
$config = is_array($info['config'] ?? null) ? $info['config'] : \Sernuvio\Core\NodeApps::defaults();
$eingerichtet = (bool) ($config['configured'] ?? false);
$skripte = is_array($info['scripts'] ?? null) ? $info['scripts'] : [];
$bereich = is_array($info['range'] ?? null) ? $info['range'] : [31000, 31999];
$speicherMax = (int) ($info['memory_max'] ?? 1024);
$aktiv = (string) ($status['active'] ?? '');
[$ton, $zustand] = match (true) {
    !$eingerichtet => ['secondary', t('nodejs.state_new')],
    $aktiv === 'active' => ['success', t('nodejs.state_running')],
    in_array($aktiv, ['activating', 'reloading'], true) => ['warning', t('nodejs.state_starting')],
    $aktiv === 'failed' => ['danger', t('nodejs.state_failed')],
    $status === null && $statusError !== '' => ['warning', t('nodejs.state_unknown')],
    default => ['secondary', t('nodejs.state_stopped')],
};
$speicher = isset($status['memory']) && is_int($status['memory']) ? $status['memory'] : null;
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('nodejs.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <a class="btn sv-chip" href="/websites/<?= $id ?>">
        <?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span>
    </a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif (!$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e($reason) ?></div>
<?php else: ?>

<section class="card mb-3" id="sv-node-service">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('nodejs', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('nodejs.service')) ?></span>
            <span class="badge text-bg-<?= e($ton) ?>"><?= e($zustand) ?></span>
        </span>
        <?php if ($eingerichtet): ?>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach ($aktiv === 'active' ? ['restart', 'stop'] : ['start'] as $aktion): ?>
                    <form method="post" action="<?= e($base) ?>/service">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= e($aktion) ?>">
                        <button type="submit" class="btn btn-sm <?= $aktion === 'start' ? 'btn-primary' : 'sv-chip' ?>"
                                <?= $laeuft ? 'disabled' : '' ?>><?= e(t('nodejs.action_' . $aktion)) ?></button>
                    </form>
                <?php endforeach; ?>
                <form method="post" action="<?= e($base) ?>/service"
                      data-sv-confirm="<?= e(t('nodejs.disable_confirm')) ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="disable">
                    <button type="submit" class="btn btn-sm btn-outline-danger" <?= $laeuft ? 'disabled' : '' ?>>
                        <?= e(t('nodejs.action_disable')) ?>
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <?php if (!$eingerichtet): ?>
            <p class="mb-0 text-secondary"><?= e(t('nodejs.intro')) ?></p>
        <?php else: ?>
            <?php if ($statusError !== ''): ?>
                <div class="alert alert-warning small mb-3" role="alert"><?= e($statusError) ?></div>
            <?php endif; ?>
            <div class="row g-3 small">
                <div class="col-6 col-md-3">
                    <div class="text-secondary"><?= e(t('nodejs.port')) ?></div>
                    <div class="sv-mono">127.0.0.1:<?= (int) ($config['port'] ?? 0) ?></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="text-secondary"><?= e(t('nodejs.memory_used')) ?></div>
                    <div><?= $speicher === null ? '–' : e(number_format($speicher / 1048576, 1, ',', '.')) . ' MB' ?>
                        <span class="text-secondary">/ <?= (int) ($config['memory'] ?? 0) ?> MB</span></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="text-secondary"><?= e(t('nodejs.pid')) ?></div>
                    <div class="sv-mono"><?= (int) ($status['pid'] ?? 0) ?: '–' ?></div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="text-secondary"><?= e(t('nodejs.restarts')) ?></div>
                    <div><?= (int) ($status['restarts'] ?? 0) ?></div>
                </div>
            </div>
            <p class="small text-secondary mb-0 mt-3">
                <?= e(($config['enabled'] ?? false)
                    ? t('nodejs.proxy_on', ['domain' => (string) $website['domain'], 'port' => (int) $config['port']])
                    : t('nodejs.proxy_off')) ?>
            </p>
        <?php endif; ?>
    </div>
</section>

<div class="row g-3 mb-3">
    <div class="col-12 col-xl-7">
        <section class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('settings', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('nodejs.settings')) ?></span>
            </div>
            <form method="post" action="<?= e($base) ?>/config" class="card-body">
                <?= csrf_field() ?>
                <div class="row g-3">
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-node-dir"><?= e(t('nodejs.app_dir')) ?></label>
                        <div class="input-group input-group-sm">
                            <span class="input-group-text sv-mono">/</span>
                            <input type="text" class="form-control sv-mono" id="sv-node-dir" name="app_dir"
                                   value="<?= e((string) $config['app_dir']) ?>" placeholder="app" maxlength="200">
                        </div>
                        <div class="form-text"><?= e(t('nodejs.app_dir_hint')) ?></div>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-node-memory"><?= e(t('nodejs.memory')) ?></label>
                        <div class="input-group input-group-sm">
                            <input type="number" class="form-control" id="sv-node-memory" name="memory" min="64"
                                   max="<?= $speicherMax ?>" step="64" value="<?= (int) $config['memory'] ?>">
                            <span class="input-group-text">MB</span>
                        </div>
                        <div class="form-text"><?= e(t('nodejs.memory_hint', ['max' => $speicherMax])) ?></div>
                    </div>
                    <div class="col-12">
                        <span class="form-label small d-block"><?= e(t('nodejs.start_mode')) ?></span>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="mode" id="sv-node-mode-file" value="file"
                                   <?= $config['mode'] === 'file' ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="sv-node-mode-file"><?= e(t('nodejs.mode_file')) ?></label>
                        </div>
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="mode" id="sv-node-mode-npm" value="npm"
                                   <?= $config['mode'] === 'npm' ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="sv-node-mode-npm"><?= e(t('nodejs.mode_npm')) ?></label>
                        </div>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-node-entry"><?= e(t('nodejs.entry')) ?></label>
                        <input type="text" class="form-control form-control-sm sv-mono" id="sv-node-entry" name="entry"
                               value="<?= e((string) $config['entry']) ?>" placeholder="server.js" maxlength="200">
                        <div class="form-text"><?= e(t('nodejs.entry_hint')) ?></div>
                    </div>
                    <div class="col-12 col-md-6">
                        <label class="form-label small" for="sv-node-script"><?= e(t('nodejs.script')) ?></label>
                        <input type="text" class="form-control form-control-sm sv-mono" id="sv-node-script" name="script"
                               value="<?= e((string) $config['script']) ?>" placeholder="start" maxlength="40"
                               list="sv-node-scripts">
                        <datalist id="sv-node-scripts">
                            <?php foreach (array_keys($skripte) as $name): ?>
                                <option value="<?= e((string) $name) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <div class="form-text"><?= e(t('nodejs.script_hint')) ?></div>
                    </div>
                    <div class="col-12">
                        <label class="form-label small" for="sv-node-env"><?= e(t('nodejs.env')) ?></label>
                        <textarea class="form-control form-control-sm sv-mono" id="sv-node-env" name="env" rows="5"
                                  spellcheck="false" autocomplete="off"
                                  placeholder="DATABASE_URL=mysql://…&#10;SESSION_SECRET=…"><?= e(\Sernuvio\Core\NodeApps::envText((array) $config['env'])) ?></textarea>
                        <div class="form-text"><?= e(t('nodejs.env_hint')) ?></div>
                    </div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-3 mt-3">
                    <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
                    <span class="small text-secondary"><?= e(($config['enabled'] ?? false)
                        ? t('nodejs.save_restarts') : t('nodejs.port_hint', ['min' => (int) $bereich[0], 'max' => (int) $bereich[1]])) ?></span>
                </div>
            </form>
        </section>
    </div>

    <div class="col-12 col-xl-5">
        <section class="card h-100">
            <div class="card-header bg-transparent d-flex align-items-center gap-2">
                <?= icon('package', 'text-secondary') ?>
                <span class="fw-medium"><?= e(t('nodejs.project')) ?></span>
            </div>
            <?php if (!($info['has_package'] ?? false)): ?>
                <div class="sv-empty">
                    <?= icon('files', 'mb-2') ?>
                    <p class="mb-0"><?= e(t('nodejs.no_package', ['dir' => '/' . (string) $config['app_dir']])) ?></p>
                </div>
            <?php elseif (!($info['readable'] ?? true)): ?>
                <div class="card-body small text-secondary"><?= e(t('nodejs.package_unreadable')) ?></div>
            <?php else: ?>
                <ul class="list-group list-group-flush small">
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="text-secondary"><?= e(t('nodejs.package_name')) ?></span>
                        <span class="sv-mono text-truncate"><?= e(trim((string) $info['name'] . ' ' . (string) $info['version']) ?: '–') ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="text-secondary"><?= e(t('nodejs.engine')) ?></span>
                        <span class="sv-mono"><?= e((string) ($info['engine'] ?: '–')) ?></span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="text-secondary"><?= e(t('nodejs.dependencies')) ?></span>
                        <span><?= (int) $info['dependencies'] ?> + <?= (int) $info['dev_dependencies'] ?> dev</span>
                    </li>
                    <li class="list-group-item d-flex justify-content-between gap-2">
                        <span class="text-secondary"><?= e(t('nodejs.installed')) ?></span>
                        <span><?= e(($info['node_modules'] ?? false) ? t('nodejs.modules_yes') : t('nodejs.modules_no')) ?>
                            · <?= e(($info['lock'] ?? false) ? 'package-lock.json' : t('nodejs.no_lock')) ?></span>
                    </li>
                    <?php if ($skripte !== []): ?>
                        <li class="list-group-item">
                            <div class="text-secondary mb-1"><?= e(t('nodejs.scripts')) ?></div>
                            <?php foreach ($skripte as $name => $befehl): ?>
                                <div class="d-flex gap-2"><span class="sv-mono fw-medium"><?= e((string) $name) ?></span>
                                    <span class="sv-mono text-secondary text-truncate" title="<?= e((string) $befehl) ?>"><?= e((string) $befehl) ?></span></div>
                            <?php endforeach; ?>
                        </li>
                    <?php endif; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>

<section class="card mb-3" data-sv-job data-sv-job-url="<?= e($base) ?>/status"
         data-sv-job-running="<?= $laeuft ? '1' : '0' ?>"
         data-sv-job-offset="<?= $offset ?>"
         data-sv-text-done="<?= e(t('nodejs.done')) ?>"
         data-sv-text-failed="<?= e(t('nodejs.failed')) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('ssh', 'text-secondary') ?>
            <span class="fw-medium">npm</span>
        </span>
        <span class="small" data-sv-job-status>
            <?php if ($laeuft): ?>
                <span class="text-secondary"><?= e(t('nodejs.running', ['action' => (string) ($job['action'] ?? '')])) ?></span>
            <?php elseif (($job['state'] ?? '') === 'done'): ?>
                <span class="text-success"><?= e(t('nodejs.done')) ?></span>
            <?php elseif (($job['state'] ?? '') === 'failed'): ?>
                <span class="text-danger"><?= e(t('nodejs.failed')) ?></span>
            <?php endif; ?>
        </span>
    </div>
    <div class="card-body">
        <div class="d-flex flex-wrap gap-2">
            <?php foreach (['install', 'build'] as $aktion): ?>
                <?php if ($aktion === 'build' && !isset($skripte['build'])) { continue; } ?>
                <form method="post" action="<?= e($base) ?>/run">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="<?= e($aktion) ?>">
                    <button type="submit" class="btn btn-sm <?= $aktion === 'install' ? 'btn-primary' : 'sv-chip' ?>"
                            <?= $laeuft || !($info['has_package'] ?? false) ? 'disabled' : '' ?>>
                        <?= e(t('nodejs.action_' . $aktion . (($aktion === 'install' && ($info['lock'] ?? false)) ? '_ci' : ''))) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
        <div class="form-text"><?= e(t('nodejs.npm_hint')) ?></div>
    </div>
    <?php if ($log !== '' || $laeuft): ?>
        <div class="card-body border-top">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="small text-secondary"><?= e(t('nodejs.log')) ?></span>
                <?php if (!$laeuft): ?>
                    <form method="post" action="<?= e($base) ?>/forget">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('nodejs.clear')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
            <pre class="sv-job-log" data-sv-job-log><?= e($log) ?></pre>
        </div>
    <?php endif; ?>
</section>

<?php if ($eingerichtet): ?>
<section class="card" data-sv-node-journal data-sv-node-journal-url="<?= e($base) ?>/journal"
         data-sv-text-empty="<?= e(t('nodejs.journal_empty')) ?>"
         data-sv-text-error="<?= e(t('nodejs.journal_error')) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('logs', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t('nodejs.journal')) ?></span>
        </span>
        <button type="button" class="btn btn-sm sv-chip" data-sv-node-journal-load><?= e(t('nodejs.journal_load')) ?></button>
    </div>
    <div class="card-body">
        <pre class="sv-job-log mb-0" data-sv-node-journal-log hidden></pre>
        <p class="small text-secondary mb-0" data-sv-node-journal-hint><?= e(t('nodejs.journal_hint')) ?></p>
    </div>
</section>
<?php endif; ?>

<?php endif; ?>
