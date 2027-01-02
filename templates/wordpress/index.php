<?php
/**
 * WordPress an einer Webseite (Core\WordPress).
 *
 * Oben Stand und Protokoll, darunter Aktualisieren, Plugins, Themes,
 * Sicherheit, wp-cron und Staging. Alles, was etwas ausführt, geht als
 * Vorgang an den Helfer; die Seite lädt neu, wenn er fertig ist.
 *
 * @var array<string, mixed> $website
 * @var bool $ready
 * @var string $reason
 * @var array<string, mixed> $info
 * @var array<string, mixed>|null $job
 * @var string $log
 * @var int $offset
 * @var string $error
 * @var array{plugins: int, themes: int, core: string, updates: int, inactive: int} $summary
 * @var list<array{key: string, level: string}> $checks
 * @var array<string, string> $fixable
 * @var list<array<string, mixed>> $vulnerabilities
 * @var bool $vulndbReady
 * @var bool $cronActive
 * @var list<string> $snapshots
 */
$id = (int) $website['id'];
$base = '/websites/' . $id . '/wordpress';
$laeuft = in_array((string) ($job['state'] ?? ''), ['queued', 'running', 'delegated'], true);
$aus = $laeuft ? 'disabled' : '';
$scan = (array) ($info['scan'] ?? []);
$einstellungen = (array) ($info['settings'] ?? []);
$plugins = (array) ($scan['plugins'] ?? []);
$themes = (array) ($scan['themes'] ?? []);
$ergebnis = (array) ($info['result'] ?? []);
$farbe = ['high' => 'danger', 'medium' => 'warning', 'low' => 'secondary'];
$beheben = static function (string $punkt, array $schritte, string $text, string $klasse) use ($base, $aus): string {
    $frage = \Sernuvio\Core\WordPress::fixWarning($schritte);

    return '<form method="post" action="' . e($base . '/fix') . '" class="' . ($punkt === '' ? 'ms-auto' : 'ms-sm-auto') . ' flex-shrink-0"'
        . ($frage === '' ? '' : ' data-sv-confirm="' . e($frage) . '"') . '>' . csrf_field()
        . '<input type="hidden" name="check" value="' . e($punkt) . '">'
        . '<button type="submit" class="btn btn-sm ' . $klasse . '" ' . $aus . '>' . e($text) . '</button></form>';
};
$siteHost = (string) (parse_url((string) ($scan['siteurl'] ?? ''), PHP_URL_HOST) ?? '');
$datum = static fn (int $zeit): string => $zeit > 0 ? date('d.m.Y H:i', $zeit) : '–';
$knopf = static function (string $aktion, string $text, string $klasse = 'sv-chip', array $felder = []) use ($base, $aus): string {
    $html = '<form method="post" action="' . e($base . '/run') . '">' . csrf_field()
        . '<input type="hidden" name="action" value="' . e($aktion) . '">';
    foreach ($felder as $name => $wert) {
        $html .= '<input type="hidden" name="' . e($name) . '" value="' . e($wert) . '">';
    }

    return $html . '<button type="submit" class="btn btn-sm ' . e($klasse) . '" ' . $aus . '>' . e($text) . '</button></form>';
};
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('wordpress.title')) ?></h1>
        <p class="text-secondary mb-0"><?= e($website['domain']) ?></p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($ready && ($info['installed'] ?? false)): ?>
            <form method="post" action="<?= e($base) ?>/login" target="_blank">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-primary"><?= icon('external') ?><span class="ms-1"><?= e(t('wordpress.login')) ?></span></button>
            </form>
        <?php endif; ?>
        <a class="btn sv-chip" href="/wordpress"><?= icon('wordpress') ?><span class="ms-1"><?= e(t('wordpress.overview_title')) ?></span></a>
        <a class="btn sv-chip" href="/websites/<?= $id ?>"><?= icon('back') ?><span class="ms-1"><?= e(t('common.back')) ?></span></a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-warning" role="alert"><?= e($error) ?></div>
<?php elseif (!$ready): ?>
    <div class="alert alert-warning" role="alert"><?= e($reason) ?></div>
<?php elseif (!($info['installed'] ?? false)): ?>
    <div class="sv-empty card">
        <?= icon('wordpress', 'mb-2') ?>
        <p class="mb-0"><?= e(t('wordpress.not_found')) ?></p>
    </div>
<?php else: ?>

<section class="card mb-3" data-sv-job data-sv-job-url="<?= e($base) ?>/status"
         data-sv-job-running="<?= $laeuft ? '1' : '0' ?>"
         data-sv-job-offset="<?= $offset ?>"
         data-sv-text-done="<?= e(t('wordpress.done')) ?>"
         data-sv-text-failed="<?= e(t('wordpress.failed')) ?>">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex flex-wrap align-items-center gap-2">
            <?= icon('wordpress', 'text-secondary') ?>
            <span class="fw-medium">WordPress <?= e((string) $info['version']) ?></span>
            <?php if ($summary['core'] !== ''): ?>
                <span class="badge text-bg-warning"><?= e(t('wordpress.core_available', ['version' => $summary['core']])) ?></span>
            <?php endif; ?>
            <?php if ($summary['updates'] > 0): ?>
                <span class="badge text-bg-warning"><?= e(t('wordpress.updates_count', ['count' => $summary['updates']])) ?></span>
            <?php elseif ($scan !== []): ?>
                <span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('wordpress.up_to_date')) ?></span>
            <?php endif; ?>
            <?php if (($scan['maintenance'] ?? false) === true): ?>
                <span class="badge text-bg-secondary"><?= e(t('wordpress.maintenance_on')) ?></span>
            <?php endif; ?>
        </span>
        <span class="small" data-sv-job-status>
            <?php if ($laeuft): ?>
                <span class="text-secondary"><?= e(t('wordpress.running', ['action' => t('wordpress.action_' . (string) ($job['action'] ?? ''))])) ?></span>
            <?php elseif (($job['state'] ?? '') === 'done'): ?>
                <span class="text-success"><?= e(t('wordpress.done')) ?></span>
            <?php elseif (($job['state'] ?? '') === 'failed'): ?>
                <span class="text-danger"><?= e(t('wordpress.failed')) ?></span>
            <?php endif; ?>
        </span>
    </div>
    <div class="card-body">
        <p class="small text-secondary mb-3">
            <?= e(t('wordpress.scanned_at', ['date' => $datum((int) ($info['scanned'] ?? 0))])) ?>
            <?php if ($info['stale'] ?? false): ?> · <span class="text-warning-emphasis"><?= e(t('wordpress.stale')) ?></span><?php endif; ?>
            <?php if ($siteHost !== ''): ?> · <?= e(t('wordpress.siteurl', ['url' => (string) $scan['siteurl']])) ?><?php endif; ?>
        </p>
        <?php if (($ergebnis['rolled_back'] ?? null) !== null): ?>
            <div class="alert alert-<?= ($ergebnis['rolled_back'] ?? false) ? 'warning' : 'danger' ?> small">
                <?= e(t(($ergebnis['rolled_back'] ?? false) ? 'wordpress.rolled_back' : 'wordpress.rollback_partial')) ?>
            </div>
        <?php endif; ?>
        <?php if (isset($ergebnis['verified']) && ($ergebnis['action'] ?? '') === 'wp-verify'): ?>
            <div class="alert alert-<?= $ergebnis['verified'] ? 'success' : 'warning' ?> small">
                <?= e(t($ergebnis['verified'] ? 'wordpress.verify_ok' : 'wordpress.verify_bad')) ?>
            </div>
        <?php endif; ?>
        <div class="d-flex flex-wrap gap-2">
            <?= $knopf('wp-scan', t('wordpress.action_wp-scan'), 'btn-primary') ?>
            <?= $knopf('wp-verify', t('wordpress.action_wp-verify')) ?>
            <?php if (($scan['maintenance'] ?? false) === true): ?>
                <?= $knopf('wp-maintenance-off', t('wordpress.action_wp-maintenance-off')) ?>
            <?php else: ?>
                <?= $knopf('wp-maintenance-on', t('wordpress.action_wp-maintenance-on')) ?>
            <?php endif; ?>
            <?php if (\Sernuvio\Core\MalwareScan::allowedOnWebsite($website)): ?>
                <a class="btn btn-sm sv-chip" href="/websites/<?= $id ?>/malware"><?= e(t('malware.title')) ?></a>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($log !== '' || $laeuft): ?>
        <div class="card-body border-top">
            <div class="d-flex align-items-center justify-content-between mb-2">
                <span class="small text-secondary"><?= e(t('wordpress.log')) ?></span>
                <?php if (!$laeuft): ?>
                    <form method="post" action="<?= e($base) ?>/forget">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('wordpress.clear')) ?></button>
                    </form>
                <?php endif; ?>
            </div>
            <pre class="sv-job-log" data-sv-job-log><?= e($log) ?></pre>
        </div>
    <?php endif; ?>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('refresh', 'text-secondary') ?><span class="fw-medium"><?= e(t('wordpress.update_title')) ?></span>
    </div>
    <form class="card-body" method="post" action="<?= e($base) ?>/run">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="wp-update">
        <div class="d-flex flex-wrap gap-3 mb-2">
            <?php foreach (['core', 'plugins', 'themes'] as $teil): ?>
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" name="parts[]" value="<?= $teil ?>" id="sv-wp-part-<?= $teil ?>" checked>
                    <label class="form-check-label" for="sv-wp-part-<?= $teil ?>"><?= e(t('wordpress.part_' . $teil)) ?></label>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="form-check">
            <input class="form-check-input" type="checkbox" name="smart" value="1" id="sv-wp-smart" checked>
            <label class="form-check-label" for="sv-wp-smart"><?= e(t('wordpress.smart')) ?></label>
            <div class="form-text mt-0"><?= e(t('wordpress.smart_hint')) ?></div>
        </div>
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" name="minor" value="1" id="sv-wp-minor">
            <label class="form-check-label" for="sv-wp-minor"><?= e(t('wordpress.minor')) ?></label>
        </div>
        <button type="submit" class="btn btn-sm btn-primary" <?= $aus ?>><?= e(t('wordpress.update_now')) ?></button>
    </form>
    <?php if ($snapshots !== []): ?>
        <div class="card-body border-top">
            <div class="small text-secondary mb-2"><?= e(t('wordpress.snapshots')) ?></div>
            <div class="d-flex flex-wrap gap-2">
                <?php foreach (array_reverse($snapshots) as $stand): ?>
                    <form method="post" action="<?= e($base) ?>/run" data-sv-confirm="<?= e(t('wordpress.rollback_confirm', ['snapshot' => $stand])) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="wp-rollback">
                        <input type="hidden" name="snapshot" value="<?= e($stand) ?>">
                        <button type="submit" class="btn btn-sm sv-chip sv-mono" <?= $aus ?>><?= icon('back') ?> <?= e($stand) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('upload', 'text-secondary') ?><span class="fw-medium"><?= e(t('wordpress.install_title')) ?></span>
    </div>
    <form class="card-body row g-2 align-items-end" method="post" action="<?= e($base) ?>/run">
        <?= csrf_field() ?>
        <div class="col-12 col-md-6">
            <label class="form-label small" for="sv-wp-install"><?= e(t('wordpress.install_slugs')) ?></label>
            <input type="text" class="form-control form-control-sm sv-mono" id="sv-wp-install" name="packages"
                   placeholder="wordfence contact-form-7" autocomplete="off" spellcheck="false" <?= $aus ?>>
        </div>
        <div class="col-auto">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" name="activate" value="1" id="sv-wp-install-activate" checked>
                <label class="form-check-label small" for="sv-wp-install-activate"><?= e(t('wordpress.install_activate')) ?></label>
            </div>
        </div>
        <div class="col-auto d-flex gap-2">
            <button type="submit" name="action" value="wp-plugin-install" class="btn btn-sm btn-primary" <?= $aus ?>><?= e(t('wordpress.install_plugin')) ?></button>
            <button type="submit" name="action" value="wp-theme-install" class="btn btn-sm sv-chip" <?= $aus ?>><?= e(t('wordpress.install_theme')) ?></button>
        </div>
        <div class="col-12"><div class="form-text mt-0"><?= e(t('wordpress.install_hint')) ?></div></div>
    </form>
</section>

<?php foreach (['plugins' => $plugins, 'themes' => $themes] as $art => $liste): ?>
<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('package', 'text-secondary') ?>
        <span class="fw-medium"><?= e(t('wordpress.' . $art)) ?></span>
        <span class="badge border bg-secondary-subtle text-secondary-emphasis border-secondary-subtle"><?= count($liste) ?></span>
    </div>
    <?php if ($liste === []): ?>
        <div class="sv-empty"><p class="mb-0"><?= e(t($scan === [] ? 'wordpress.scan_first' : 'wordpress.none_' . $art)) ?></p></div>
    <?php else: ?>
        <form method="post" action="<?= e($base) ?>/run">
            <?= csrf_field() ?>
            <input type="hidden" name="parts[]" value="<?= $art ?>">
            <input type="hidden" name="smart" value="1">
            <div class="table-responsive">
                <table class="table table-sm mb-0 align-middle">
                    <thead>
                        <tr>
                            <th style="width:2rem"></th>
                            <th><?= e(t('wordpress.name')) ?></th>
                            <th><?= e(t('wordpress.status')) ?></th>
                            <th><?= e(t('wordpress.version')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($liste as $eintrag): ?>
                            <tr>
                                <td><input class="form-check-input" type="checkbox" name="slugs[]" value="<?= e((string) $eintrag['name']) ?>"
                                           aria-label="<?= e((string) $eintrag['title']) ?>"></td>
                                <td>
                                    <div><?= e((string) $eintrag['title']) ?></div>
                                    <div class="small text-secondary sv-mono"><?= e((string) $eintrag['name']) ?></div>
                                </td>
                                <td><span class="badge text-bg-<?= in_array($eintrag['status'], ['active', 'parent', 'must-use'], true) ? 'success-subtle text-success-emphasis' : 'secondary' ?>">
                                    <?= e(t('wordpress.state_' . preg_replace('/[^a-z-]/', '', (string) $eintrag['status']))) ?></span></td>
                                <td class="sv-mono small">
                                    <?= e((string) $eintrag['version']) ?>
                                    <?php if (($eintrag['update'] ?? false) === true): ?>
                                        <span class="badge text-bg-warning">→ <?= e((string) $eintrag['update_version']) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-body border-top d-flex flex-wrap gap-2">
                <button type="submit" name="action" value="wp-update" class="btn btn-sm btn-primary" <?= $aus ?>><?= e(t('wordpress.update_selected')) ?></button>
                <?php if ($art === 'plugins'): ?>
                    <button type="submit" name="action" value="wp-plugin-activate" class="btn btn-sm sv-chip" <?= $aus ?>><?= e(t('wordpress.activate')) ?></button>
                    <button type="submit" name="action" value="wp-plugin-deactivate" class="btn btn-sm sv-chip" <?= $aus ?>><?= e(t('wordpress.deactivate')) ?></button>
                    <button type="submit" name="action" value="wp-plugin-delete" class="btn btn-sm btn-outline-danger ms-auto" <?= $aus ?>
                            data-sv-confirm="<?= e(t('wordpress.delete_confirm')) ?>"><?= e(t('wordpress.delete')) ?></button>
                <?php else: ?>
                    <button type="submit" name="action" value="wp-theme-activate" class="btn btn-sm sv-chip" <?= $aus ?>><?= e(t('wordpress.theme_activate')) ?></button>
                    <button type="submit" name="action" value="wp-theme-delete" class="btn btn-sm btn-outline-danger ms-auto" <?= $aus ?>
                            data-sv-confirm="<?= e(t('wordpress.delete_confirm')) ?>"><?= e(t('wordpress.delete')) ?></button>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php endforeach; ?>

<section class="card mb-3" id="sv-wp-security">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('security', 'text-secondary') ?><span class="fw-medium"><?= e(t('wordpress.security_title')) ?></span>
        <?php if (count($fixable) > 1): ?>
            <?= $beheben('', $fixable, t('wordpress.fix_all'), 'btn-primary') ?>
        <?php endif; ?>
    </div>
    <?php if ($checks === []): ?>
        <div class="card-body d-flex align-items-start gap-2"><?= icon('ok', 'text-success mt-1') ?><div><?= e(t('wordpress.checks_ok')) ?></div></div>
    <?php else: ?>
        <ul class="list-group list-group-flush">
            <?php foreach ($checks as $punkt): ?>
                <li class="list-group-item d-flex flex-column flex-sm-row align-items-start gap-2 gap-sm-3">
                    <span class="badge text-bg-<?= e($farbe[$punkt['level']] ?? 'secondary') ?> mt-1"><?= e(t('websec.level_' . $punkt['level'])) ?></span>
                    <div class="text-break">
                        <div class="fw-medium"><?= e(t('wordpress.check_' . $punkt['key'] . '_title')) ?></div>
                        <div class="small text-secondary"><?= e(t('wordpress.check_' . $punkt['key'])) ?></div>
                    </div>
                    <?php if (isset($fixable[$punkt['key']])): ?>
                        <?= $beheben($punkt['key'], [$fixable[$punkt['key']]], t($punkt['key'] === 'wp_not_scanned' ? 'wordpress.action_wp-scan' : 'wordpress.fix'), 'sv-chip') ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($vulnerabilities !== []): ?>
        <div class="card-body border-top">
            <div class="fw-medium mb-2"><?= e(t('vulndb.found', ['count' => (string) count($vulnerabilities)])) ?></div>
            <ul class="list-unstyled small mb-0">
                <?php foreach (array_slice($vulnerabilities, 0, 30) as $fund): ?>
                    <li class="mb-2 d-flex gap-2">
                        <span class="badge text-bg-<?= ($fund['score'] ?? 0) >= 7 ? 'danger' : (($fund['score'] ?? 0) >= 4 ? 'warning' : 'secondary') ?> align-self-start"><?= e($fund['score'] === null ? '?' : number_format((float) $fund['score'], 1)) ?></span>
                        <div>
                            <div><span class="fw-medium"><?= e((string) $fund['name']) ?></span> <span class="sv-mono text-secondary"><?= e((string) $fund['version']) ?></span></div>
                            <div class="text-secondary"><?= e((string) $fund['title']) ?></div>
                            <?php if ($fund['patched'] !== ''): ?><div><?= e(t('vulndb.patched_in', ['version' => (string) $fund['patched']])) ?></div><?php else: ?><div class="text-danger"><?= e(t('vulndb.no_patch')) ?></div><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php elseif (!$vulndbReady && \Sernuvio\Core\Auth::isAdmin()): ?>
        <div class="card-body border-top small text-secondary"><?= e(t('vulndb.hint_setup')) ?> <a href="/settings/system/extras#sv-extras-vulndb"><?= e(t('vulndb.setup_link')) ?></a></div>
    <?php endif; ?>
    <?php
    $debugAn = in_array(strtolower((string) (($scan['constants'] ?? [])['WP_DEBUG'] ?? '')), ['1', 'true'], true);
    $sichtbar = ($scan['blog_public'] ?? true) === true;
    ?>
    <?php if ($scan !== []): ?>
        <div class="card-body border-top d-flex flex-wrap align-items-center gap-2">
            <span class="small text-secondary me-1"><?= e(t($sichtbar ? 'wordpress.index_on' : 'wordpress.index_off')) ?></span>
            <?= $knopf($sichtbar ? 'wp-index-off' : 'wp-index-on', t($sichtbar ? 'wordpress.action_wp-index-off' : 'wordpress.action_wp-index-on')) ?>
            <?php if ($debugAn): ?>
                <?= $knopf('wp-debug-off', t('wordpress.action_wp-debug-off')) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <div class="card-body border-top">
        <form method="post" action="<?= e($base) ?>/settings" class="mb-3">
            <?= csrf_field() ?>
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" role="switch" name="harden" value="1" id="sv-wp-harden"
                       <?= (int) $einstellungen['harden'] === 1 ? 'checked' : '' ?>>
                <label class="form-check-label" for="sv-wp-harden"><?= e(t('wordpress.harden_web')) ?></label>
                <div class="form-text mt-0"><?= e(t('wordpress.harden_web_hint')) ?></div>
            </div>
            <div class="form-check form-switch mb-3">
                <input class="form-check-input" type="checkbox" role="switch" name="xmlrpc" value="1" id="sv-wp-xmlrpc"
                       <?= (int) $einstellungen['xmlrpc'] === 1 ? 'checked' : '' ?>>
                <label class="form-check-label" for="sv-wp-xmlrpc"><?= e(t('wordpress.block_xmlrpc')) ?></label>
                <div class="form-text mt-0"><?= e(t('wordpress.block_xmlrpc_hint')) ?></div>
            </div>
            <div class="row g-2 align-items-end mb-2">
                <div class="col-12 col-md-6">
                    <label class="form-label small" for="sv-wp-auto"><?= e(t('wordpress.auto_update')) ?></label>
                    <select class="form-select form-select-sm" name="auto_update" id="sv-wp-auto">
                        <?php foreach (\Sernuvio\Core\WordPress::AUTO_MODES as $modus): ?>
                            <option value="<?= $modus ?>" <?= $einstellungen['auto_update'] === $modus ? 'selected' : '' ?>><?= e(t('wordpress.auto_' . $modus)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-12 col-md-6">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="smart" value="1" id="sv-wp-auto-smart"
                               <?= (int) $einstellungen['smart'] === 1 ? 'checked' : '' ?>>
                        <label class="form-check-label small" for="sv-wp-auto-smart"><?= e(t('wordpress.smart')) ?></label>
                    </div>
                </div>
            </div>
            <div class="form-text mt-0 mb-2"><?= e(t('wordpress.auto_hint')) ?></div>
            <button type="submit" class="btn btn-sm btn-primary"><?= e(t('common.save')) ?></button>
        </form>
        <form method="post" action="<?= e($base) ?>/run" class="d-flex flex-wrap align-items-center gap-3">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="wp-harden">
            <button type="submit" class="btn btn-sm sv-chip" <?= $aus ?>><?= e(t('wordpress.action_wp-harden')) ?></button>
            <div class="form-check mb-0">
                <input class="form-check-input" type="checkbox" name="salts" value="1" id="sv-wp-salts">
                <label class="form-check-label small" for="sv-wp-salts"><?= e(t('wordpress.salts')) ?></label>
            </div>
        </form>
        <div class="form-text"><?= e(t('wordpress.harden_config_hint')) ?></div>
    </div>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('cron', 'text-secondary') ?><span class="fw-medium"><?= e(t('wordpress.cron_title')) ?></span>
        <?php if ($cronActive): ?><span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('wordpress.cron_panel')) ?></span><?php endif; ?>
    </div>
    <div class="card-body">
        <p class="small text-secondary"><?= e(t($cronActive ? 'wordpress.cron_on_hint' : 'wordpress.cron_off_hint')) ?></p>
        <form method="post" action="<?= e($base) ?>/cron">
            <?= csrf_field() ?>
            <input type="hidden" name="enable" value="<?= $cronActive ? '0' : '1' ?>">
            <button type="submit" class="btn btn-sm <?= $cronActive ? 'sv-chip' : 'btn-primary' ?>" <?= $aus ?>>
                <?= e(t($cronActive ? 'wordpress.cron_return' : 'wordpress.cron_take')) ?>
            </button>
        </form>
    </div>
</section>

<section class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <?= icon('copy', 'text-secondary') ?><span class="fw-medium"><?= e(t('wordpress.staging_title')) ?></span>
    </div>
    <div class="card-body">
        <p class="small text-secondary"><?= e(t('wordpress.staging_hint')) ?></p>
        <form method="post" action="<?= e($base) ?>/run" class="row g-2 align-items-end"
              data-sv-confirm="<?= e(t('wordpress.replace_confirm')) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="wp-search-replace">
            <div class="col-12 col-md-5">
                <label class="form-label small" for="sv-wp-from"><?= e(t('wordpress.replace_from')) ?></label>
                <input type="text" class="form-control form-control-sm sv-mono" name="from" id="sv-wp-from"
                       value="<?= e($siteHost !== (string) $website['domain'] ? $siteHost : '') ?>" placeholder="alt.example.de">
            </div>
            <div class="col-12 col-md-5">
                <label class="form-label small" for="sv-wp-to"><?= e(t('wordpress.replace_to')) ?></label>
                <input type="text" class="form-control form-control-sm sv-mono" name="to" id="sv-wp-to"
                       value="<?= e((string) $website['domain']) ?>">
            </div>
            <div class="col-12 col-md-2">
                <button type="submit" class="btn btn-sm btn-primary w-100" <?= $aus ?>><?= e(t('wordpress.replace')) ?></button>
            </div>
        </form>
        <?php if (\Sernuvio\Core\Auth::isAdmin()): ?>
            <a class="btn btn-sm sv-chip mt-3" href="/websites/<?= $id ?>/copy"><?= icon('copy') ?> <?= e(t('wordpress.staging_copy')) ?></a>
        <?php endif; ?>
    </div>
</section>

<?php endif; ?>
