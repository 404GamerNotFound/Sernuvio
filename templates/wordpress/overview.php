<?php
/**
 * Alle WordPress-Installationen auf einen Blick, mit Sammelaktionen.
 *
 * Erkannt wird aus den Dateien (wp-includes/version.php), der genaue Stand
 * kommt aus dem letzten Prüflauf je Webseite.
 *
 * @var list<array{website: array<string, mixed>, info: array<string, mixed>, summary: array<string, mixed>, job: ?array<string, mixed>, allowed: bool}> $sites
 * @var bool $ready
 */
$offen = array_sum(array_map(static fn (array $s): int => (int) $s['summary']['updates'], $sites));
$kern = count(array_filter($sites, static fn (array $s): bool => $s['summary']['core'] !== ''));
$ungeprueft = count(array_filter($sites, static fn (array $s): bool => (int) ($s['info']['scanned'] ?? 0) === 0));
?>
<div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4">
    <div>
        <h1 class="h3 mb-1"><?= e(t('wordpress.overview_title')) ?></h1>
        <p class="text-secondary mb-0"><?= e(t('wordpress.overview_intro')) ?></p>
    </div>
</div>

<?php if (!$ready): ?>
    <div class="alert alert-warning"><?= e(t('wordpress.not_installed')) ?></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <?php foreach ([['wordpress.stat_sites', count($sites), 'secondary'], ['wordpress.stat_updates', $offen, $offen > 0 ? 'warning' : 'success'],
                     ['wordpress.stat_core', $kern, $kern > 0 ? 'danger' : 'success'], ['wordpress.stat_unscanned', $ungeprueft, $ungeprueft > 0 ? 'warning' : 'success']] as [$schluessel, $zahl, $ton]): ?>
        <div class="col-6 col-lg-3">
            <div class="card h-100"><div class="card-body">
                <div class="small text-secondary"><?= e(t($schluessel)) ?></div>
                <div class="h3 mb-0 text-<?= $ton ?>-emphasis"><?= (int) $zahl ?></div>
            </div></div>
        </div>
    <?php endforeach; ?>
</div>

<?php if ($sites === []): ?>
    <div class="card sv-empty"><?= icon('wordpress', 'mb-2') ?><p class="mb-0"><?= e(t('wordpress.overview_empty')) ?></p></div>
<?php else: ?>
<form method="post" action="/wordpress/bulk" class="card">
    <?= csrf_field() ?>
    <div class="table-responsive">
        <table class="table table-sm mb-0 align-middle">
            <thead>
                <tr>
                    <th style="width:2rem"><input class="form-check-input" type="checkbox" data-sv-check-all="ids[]" aria-label="<?= e(t('wordpress.select_all')) ?>"></th>
                    <th><?= e(t('wordpress.site')) ?></th>
                    <th><?= e(t('wordpress.version')) ?></th>
                    <th><?= e(t('wordpress.plugins')) ?></th>
                    <th><?= e(t('wordpress.themes')) ?></th>
                    <th><?= e(t('wordpress.updates')) ?></th>
                    <th><?= e(t('wordpress.security_title')) ?></th>
                    <th><?= e(t('wordpress.scanned')) ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sites as $eintrag):
                    $w = $eintrag['website'];
                    $s = $eintrag['summary'];
                    $info = $eintrag['info'];
                    $pruefung = \Sernuvio\Core\WordPress::checks($info);
                    $wichtig = count(array_filter($pruefung, static fn (array $p): bool => $p['level'] !== 'low'));
                    $laeuft = in_array((string) ($eintrag['job']['state'] ?? ''), ['queued', 'running'], true); ?>
                    <tr>
                        <td><input class="form-check-input" type="checkbox" name="ids[]" value="<?= (int) $w['id'] ?>"
                                   <?= $eintrag['allowed'] ? '' : 'disabled' ?> aria-label="<?= e((string) $w['domain']) ?>"></td>
                        <td>
                            <a href="/websites/<?= (int) $w['id'] ?>/wordpress" class="text-decoration-none"><?= e((string) $w['name']) ?></a>
                            <?php if ($eintrag['allowed'] && $ready): ?>
                                <button type="submit" class="btn btn-link btn-sm p-0 ms-1 align-baseline" formaction="/websites/<?= (int) $w['id'] ?>/wordpress/login"
                                        formtarget="_blank" title="<?= e(t('wordpress.login')) ?>"><?= icon('external') ?></button>
                            <?php endif; ?>
                            <div class="small text-secondary"><?= e((string) $w['domain']) ?></div>
                        </td>
                        <td class="sv-mono small">
                            <?= e((string) $info['version']) ?>
                            <?php if ($s['core'] !== ''): ?><span class="badge text-bg-danger">→ <?= e((string) $s['core']) ?></span><?php endif; ?>
                        </td>
                        <td><?= (int) $s['plugins'] ?><?php if ((int) $s['inactive'] > 0): ?> <span class="small text-secondary">(<?= e(t('wordpress.inactive_count', ['count' => (int) $s['inactive']])) ?>)</span><?php endif; ?></td>
                        <td><?= (int) $s['themes'] ?></td>
                        <td>
                            <?php if ($laeuft): ?>
                                <span class="badge text-bg-info"><?= e(t('wordpress.busy_short')) ?></span>
                            <?php elseif ((int) $s['updates'] > 0): ?>
                                <span class="badge text-bg-warning"><?= (int) $s['updates'] ?></span>
                            <?php elseif ((int) ($info['scanned'] ?? 0) > 0): ?>
                                <span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('wordpress.up_to_date')) ?></span>
                            <?php else: ?>–<?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int) ($info['scanned'] ?? 0) === 0): ?>–
                            <?php elseif ($wichtig === 0): ?><span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('wordpress.checks_short_ok')) ?></span>
                            <?php else: ?><a class="badge text-bg-warning text-decoration-none" href="/websites/<?= (int) $w['id'] ?>/wordpress#sv-wp-security"><?= e(t('wordpress.checks_short', ['count' => $wichtig])) ?></a><?php endif; ?>
                        </td>
                        <td class="small text-secondary"><?= (int) ($info['scanned'] ?? 0) > 0 ? e(date('d.m.Y H:i', (int) $info['scanned'])) : '–' ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-body border-top d-flex flex-wrap align-items-center gap-2">
        <span class="small text-secondary me-1"><?= e(t('wordpress.bulk_selected')) ?></span>
        <?php foreach (['scan' => 'btn-primary', 'update' => 'sv-chip', 'update-plugins' => 'sv-chip', 'verify' => 'sv-chip', 'harden' => 'sv-chip'] as $aktion => $klasse): ?>
            <button type="submit" name="bulk" value="<?= $aktion ?>" class="btn btn-sm <?= $klasse ?>" <?= $ready ? '' : 'disabled' ?>><?= e(t('wordpress.bulk_' . $aktion)) ?></button>
        <?php endforeach; ?>
    </div>
    <div class="card-footer bg-transparent small text-secondary"><?= e(t('wordpress.bulk_hint')) ?></div>
</form>
<?php endif; ?>
