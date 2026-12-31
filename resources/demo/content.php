<?php
/** All forms submit exclusively to the inert demo endpoint; JS previews the result locally. */
$actionButton = static function (string $key, bool $primary = false): void { ?>
    <button type="button" class="btn btn-sm <?= $primary ? 'btn-primary' : 'sv-chip' ?>" data-demo-action><?= e(t($key)) ?></button>
<?php };
$formFields = static function (array $fields): void { foreach ($fields as $i => $field): ?>
    <div class="mb-3"><label class="form-label" for="demo-field-<?= $i ?>"><?= e(t($field[0])) ?></label>
    <?php if (isset($field[2])): ?><select class="form-select" id="demo-field-<?= $i ?>"><?php foreach ($field[2] as $choice): ?><option<?= $choice === $field[1] ? ' selected' : '' ?>><?= e($choice) ?></option><?php endforeach; ?></select>
    <?php else: ?><input class="form-control" id="demo-field-<?= $i ?>" value="<?= e($field[1]) ?>" autocomplete="off"><?php endif; ?></div>
<?php endforeach; };
$table = static function (array $data, string $tableTitle) use ($actionButton, $formFields): void { ?>
    <div class="card mb-3">
        <div class="card-header bg-transparent d-flex flex-wrap justify-content-between align-items-center gap-2"><span class="fw-medium"><?= e($tableTitle) ?></span>
            <?php if ($data['actions'] !== []): ?><div class="d-flex flex-wrap gap-2"><?php foreach ($data['actions'] as $i => $action): ?>
                <?php if ($i === 0 && $data['fields'] !== []): ?><button class="btn btn-primary btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#demo-form"><?= icon('add') ?> <?= e(t($action)) ?></button><?php else: $actionButton($action, $i === 0); endif; ?>
            <?php endforeach; ?></div><?php endif; ?>
        </div>
        <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><?php foreach ($data['columns'] as $key): ?><th scope="col" class="small text-secondary"><?= e(t($key)) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($data['rows'] as $row): ?><tr data-demo-search-row><?php foreach ($row as $i => $cell): ?><td class="<?= $i === 0 ? 'fw-medium' : '' ?> text-break"><?= e($cell) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
                <?php if ($data['rows'] === []): ?><tr><td class="text-secondary py-4 text-center" colspan="<?= count($data['columns']) ?>"><?= e(t('demo.empty')) ?></td></tr><?php endif; ?></tbody>
        </table></div>
    </div>
    <?php if ($data['preview'] !== ''): ?><div class="card mb-3"><div class="card-header fw-medium bg-transparent"><?= e($data['previewTitle']) ?></div><div class="card-body"><pre class="sv-mono mb-0 text-break"><?= e($data['preview']) ?></pre></div></div><?php endif; ?>
    <?php if ($data['fields'] !== []): ?>
        <div class="modal fade" id="demo-form" tabindex="-1" aria-labelledby="demo-form-title" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="post" action="/demo-action" autocomplete="off">
                <div class="modal-header"><h2 class="modal-title h5" id="demo-form-title"><?= e(t($data['actions'][0])) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button></div>
                <div class="modal-body"><p class="small text-secondary"><?= e(t('demo.form_hint')) ?></p><?php $formFields($data['fields']); ?></div>
                <div class="modal-footer"><button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button><button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button></div>
            </form>
        </div></div></div>
    <?php endif; ?>
<?php };
$siteCard = static function (int $id, array $w): void { ?>
    <div class="col-12 col-md-6 col-xxl-4" data-demo-search-row><div class="card sv-site-card">
        <div class="card-body">
            <div class="d-flex align-items-center gap-3 mb-3"><span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('websites') ?></span><div class="min-w-0"><a class="fw-semibold text-decoration-none text-break" href="<?= e(url('/websites/' . $id)) ?>"><?= e($w['name']) ?></a><span class="d-block small text-secondary text-break"><?= e($w['domain']) ?></span></div></div>
            <div class="d-flex flex-wrap gap-2 mb-3"><span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('website.status_active')) ?></span><span class="badge text-bg-light border">PHP <?= e($w['php']) ?></span><span class="badge text-bg-<?= $w['ssl'] ? 'success' : 'warning' ?>"><?= e(t($w['ssl'] ? 'cert.https_on' : 'cert.https_off')) ?></span><span class="badge text-bg-light border"><?= e($w['type']) ?></span></div>
            <div class="small text-secondary d-flex justify-content-between"><span><?= e(t('demo.disk')) ?></span><span><?= e($w['disk']) ?> / 10 GB</span></div><div class="progress mb-2" style="height: 6px"><div class="progress-bar" style="width: <?= (int) $w['used'] ?>%"></div></div>
            <div class="small text-secondary"><?= e(t('demo.traffic')) ?>: <?= e($w['traffic']) ?></div>
        </div>
        <div class="card-footer bg-transparent d-flex gap-2"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('/websites/' . $id)) ?>"><?= icon('settings') ?> <?= e(t('websites.manage')) ?></a><button type="button" class="btn btn-sm sv-chip" data-demo-action><?= icon('external') ?> <?= e(t('websites.open')) ?></button></div>
    </div></div>
<?php };
?>
<?php if ($type === 'notice'): ?>
    <div class="card"><div class="card-body"><h1 class="h4"><?= e($title) ?></h1><p><?= e($notice) ?></p><a class="btn btn-primary" href="<?= e(url('/')) ?>"><?= e(t('nav.dashboard')) ?></a></div></div>
<?php elseif ($type === 'dashboard'): ?>
    <div class="mb-4"><h1 class="h3 mb-1"><?= e(t('dashboard.title')) ?></h1><p class="text-secondary mb-0"><?= e(t('demo.welcome')) ?></p></div>
    <div class="row g-3 mb-4">
        <?php foreach ([[3, 'nav.websites', 'websites', 'primary', '/websites'], [5, 'nav.credentials', 'credentials', 'warning', '/websites/1/access'], [2, 'dashboard.ssl_active', 'ssl', 'success', '/websites/1/ssl'], [3, 'nav.users', 'users', 'info', '/users']] as [$count, $label, $symbol, $tone, $href]): ?>
            <div class="col-6 col-xl-3"><div class="card sv-site-card"><div class="card-body d-flex align-items-center gap-3"><span class="sv-icon-box bg-<?= e($tone) ?>-subtle text-<?= e($tone) ?>"><?= icon($symbol) ?></span><div><div class="sv-stat-value"><?= $count ?></div><a class="small text-decoration-none" href="<?= e(url($href)) ?>"><?= e(t($label)) ?></a></div></div></div></div>
        <?php endforeach; ?>
    </div>
    <div class="row g-3 mb-4"><div class="col-lg-7"><div class="card h-100"><div class="card-header bg-transparent fw-medium"><?= e(t('alerts.title')) ?></div><div class="list-group list-group-flush"><a class="list-group-item list-group-item-action d-flex align-items-center gap-3" href="<?= e(url('/websites/3/ssl')) ?>"><span class="sv-light bg-warning"></span><div><div class="fw-medium"><?= e(t('cert.https_pending_title')) ?></div><div class="small text-secondary">portfolio.example</div></div></a><a class="list-group-item list-group-item-action d-flex align-items-center gap-3" href="<?= e(url('/security-audit')) ?>"><span class="sv-light bg-warning"></span><div><div class="fw-medium"><?= e(t('demo.updates')) ?> · 2</div><div class="small text-secondary">Hosting 01</div></div></a></div></div></div>
        <div class="col-lg-5"><div class="card h-100"><div class="card-header bg-transparent d-flex justify-content-between"><span class="fw-medium"><?= e(t('nav.servers')) ?></span><a class="small" href="<?= e(url('/servers')) ?>"><?= e(t('common.show_all')) ?></a></div><div class="card-body"><div class="small text-success mb-2"><?= icon('ok') ?> <?= e(t('demo.all_online')) ?></div><?php foreach (['CPU' => 18, 'RAM' => 30, t('demo.disk') => 43] as $k => $v): ?><div class="d-flex justify-content-between small"><span><?= e($k) ?></span><span><?= $v ?>%</span></div><div class="progress mb-2" style="height: 6px"><div class="progress-bar" style="width: <?= $v ?>%"></div></div><?php endforeach; ?></div></div></div>
    </div>
    <div class="d-flex justify-content-between align-items-center mb-3"><h2 class="h5 mb-0"><?= e(t('dashboard.recent_websites')) ?></h2><a class="btn btn-sm btn-outline-primary" href="<?= e(url('/websites')) ?>"><?= e(t('common.show_all')) ?></a></div>
    <div class="row g-3"><?php foreach ($sites as $id => $w) { $siteCard($id, $w); } ?></div>
<?php elseif ($type === 'websites'): ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4"><div><h1 class="h3 mb-1"><?= e(t('nav.websites')) ?></h1><p class="small text-secondary mb-0"><?= e(t('demo.sample_sites')) ?></p></div><button class="btn btn-primary" type="button" data-bs-toggle="modal" data-bs-target="#demo-new-site"><?= icon('add') ?> <?= e(t('websites.add')) ?></button></div>
    <div class="mb-3"><input class="form-control" id="demo-search" type="search" placeholder="<?= e(t('demo.search')) ?>" aria-label="<?= e(t('demo.search')) ?>" style="max-width: 24rem"></div>
    <div class="row g-3"><?php foreach ($sites as $id => $w) { $siteCard($id, $w); } ?></div>
    <div class="modal fade" id="demo-new-site" tabindex="-1" aria-labelledby="demo-new-site-title"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post" action="/demo-action" autocomplete="off"><div class="modal-header"><h2 class="modal-title h5" id="demo-new-site-title"><?= e(t('websites.add')) ?></h2><button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="<?= e(t('common.close')) ?>"></button></div><div class="modal-body"><p class="small text-secondary"><?= e(t('demo.form_hint')) ?></p><?php $formFields([['demo.name', 'Example Website'], ['demo.domain', 'new.example'], ['PHP', '8.4', ['8.2', '8.3', '8.4', '8.5']], ['demo.type', 'WordPress', ['WordPress', 'PHP', 'Static HTML']]]); ?></div><div class="modal-footer"><button class="btn sv-chip" type="button" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button><button class="btn btn-primary" type="submit"><?= e(t('websites.add')) ?></button></div></form></div></div></div>
<?php elseif ($type === 'website'): ?>
    <div class="d-flex flex-wrap justify-content-between gap-3 mb-4"><div class="d-flex align-items-start gap-3"><span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('websites') ?></span><div><h1 class="h3 mb-1"><?= e($site['name']) ?></h1><div class="small text-secondary mb-1"><?= e($site['domain']) ?></div><div class="d-flex gap-2 flex-wrap"><span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('website.status_active')) ?></span><span class="badge text-bg-light border">PHP <?= e($site['php']) ?></span><span class="badge text-bg-<?= $site['ssl'] ? 'success' : 'warning' ?>"><?= e(t($site['ssl'] ? 'cert.https_on' : 'cert.https_off')) ?></span></div></div></div><div class="d-flex flex-wrap align-items-start gap-2"><a class="btn btn-sm sv-chip" href="<?= e(url('/websites/' . $siteId)) ?>"><?= e(t('nav.dashboard')) ?></a><?php $actionButton('common.delete'); ?></div></div>
    <?php if ($tab === 'overview'): ?>
        <?php foreach (['files', 'dev', 'security', 'admin'] as $group): ?><section class="mb-4"><h2 class="h5 mb-3"><?= e(t($group === 'admin' ? 'nav.group_admin' : 'website.group_' . $group)) ?></h2><div class="row g-2"><?php foreach ($sections as $slug => [$g, $sym, $key, $note]): if ($g !== $group) { continue; } ?>
            <div class="col-12 col-sm-6 col-xl-4"><a class="sv-tile" href="<?= e(url('/websites/' . $siteId . '/' . $slug)) ?>"><span class="sv-icon-box bg-primary-subtle text-primary"><?= icon($sym) ?></span><div><span class="sv-tile-title"><?= e(t($key)) ?></span><span class="sv-tile-note"><?= e($slug === 'ssl' ? t($site['ssl'] ? 'cert.https_on' : 'cert.https_off') : ($slug === 'databases' ? (string) $site['db'] . ' · ' . t($note) : t($note))) ?></span></div></a></div>
        <?php endforeach; ?></div></section><?php endforeach; ?>
    <?php else: ?>
        <?php if ($tab === 'ssl' && !$site['ssl']): ?><div class="alert alert-warning"><strong><?= e(t('cert.https_pending_title')) ?></strong><p class="small mb-2"><?= e(t('cert.https_pending_hint')) ?></p><?php $actionButton('cert.activate', true); ?></div><?php endif; ?>
        <?php $table($data, t($sections[$tab][2])); ?>
    <?php endif; ?>
<?php elseif ($type === 'table'): ?>
    <h1 class="h3 mb-4"><?= e($title) ?></h1>
    <?php $table($data, $title); ?>
<?php endif; ?>
