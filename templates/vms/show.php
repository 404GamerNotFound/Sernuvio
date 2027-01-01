<?php
/**
 * @var bool $admin
 * @var array<string, mixed> $vm Eintrag im Panel
 * @var ?array<string, mixed> $m Stand auf dem Server
 * @var ?array<string, mixed> $state
 * @var ?string $error
 * @var string $tab
 * @var list<array<string, mixed>> $users
 * @var bool $windows darf Windows neu aufsetzen @var string $myAddress
 */
use Sernuvio\Core\View;
use Sernuvio\Core\VmCatalog;
use Sernuvio\Core\VmManager;

$id = (int) $vm['id'];
$base = '/vms/' . $id;
$da = $m !== null && $m['created'];
$frei = $da && !$m['busy'];
$laeuft = $da && $m['status'] === 'running';
$istWindows = VmCatalog::isWindows((string) $vm['image']);
$richtetEin = $istWindows && $m !== null && $m['busy'] && in_array($m['job']['action'], ['create', 'rebuild'], true);
$zugang = $istWindows ? 3389 : 22;
$adresse = $m === null ? '' : ($m['address'] ?: $state['address']);
$ssh = null;
foreach ($m['ports'] ?? [] as $p) {
    $ssh ??= $p['target'] === $zugang && $p['protocol'] === 'tcp' ? $p['listen'] : null;
}
$ssh = ($m['address'] ?? '') !== '' ? $zugang : $ssh;
// Scheiterte das Anlegen, gibt es nichts, womit man sich verbinden könnte
$erreichbar = $m !== null && $m['created'];
$gescheitert = $m !== null && ($m['job']['state'] ?? '') === 'failed';
$tabs = ['overview' => 'info', ...($istWindows ? ['screen' => 'dashboard'] : ['console' => 'ssh']), 'network' => 'link', 'snapshots' => 'clock', 'settings' => 'settings'];
$knopf = static fn (string $aktion, string $klasse, string $symbol, string $frage = ''): string => '<form method="post" action="' . e($base) . '/power"' . ($frage === '' ? '' : ' data-sv-confirm="' . e($frage) . '"') . '>' . csrf_field()
    . '<input type="hidden" name="action" value="' . $aktion . '"><button class="btn btn-sm ' . $klasse . ' d-inline-flex align-items-center gap-2" type="submit">' . icon($symbol) . e(t('vms.action_' . $aktion)) . '</button></form>';
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-3"<?= $m !== null && $m['busy'] && !in_array($tab, ['console', 'screen'], true) ? ' data-sv-poll="' . ($istWindows ? 15 : 4) . '"' : '' ?>>
    <div>
        <h1 class="h4 mb-1 d-flex flex-wrap align-items-center gap-2"><?= e($vm['name']) ?> <span class="fs-6"><?= View::partial('vms/status', ['m' => $m]) ?></span></h1>
        <p class="text-secondary mb-0"><?= e(VmCatalog::name((string) $vm['image'])) ?> · <?= e(t('vms.type_' . $vm['type'])) ?></p>
    </div>
    <?php if ($frei): ?>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($laeuft): ?>
            <?= $knopf('restart', 'sv-chip', 'refresh') ?>
            <?= $knopf('stop', 'sv-chip', 'pause') ?>
            <?= $knopf('kill', 'btn-outline-danger', 'close', t('vms.kill_confirm')) ?>
        <?php else: ?>
            <?= $knopf('start', 'btn-primary', 'play') ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php if ($error !== null || $m === null): ?>
    <div class="alert alert-danger" role="alert"><?= e($error !== null && $admin ? $error : t($error !== null ? 'vms.unavailable' : 'vms.gone')) ?></div>
<?php endif; ?>
<?php if ($gescheitert): ?>
    <div class="alert alert-danger" role="alert">
        <p class="fw-medium mb-1"><?= e(t('vms.job_failed', ['action' => t('vms.status_job_' . str_replace('-', '_', $m['job']['action']))])) ?></p>
        <p class="mb-0 small text-break"><?= e(match ($m['job']['error']) { 'interrupted' => t('vms.interrupted'), 'windows_timeout' => t('vms.windows_timeout'), 'windows_missing' => t('vms.error.windows_missing'), default => $m['job']['error'] }) ?></p>
        <?php if (!$m['created']): ?><p class="mb-0 mt-2"><?= e(t('vms.create_failed_hint')) ?></p><?php endif; ?>
    </div>
<?php endif; ?>

<ul class="nav nav-tabs flex-nowrap overflow-auto mb-3">
    <?php foreach ($tabs as $name => $symbol): ?>
        <li class="nav-item"><a class="nav-link d-inline-flex align-items-center gap-2 text-nowrap<?= $name === $tab ? ' active' : '' ?>"<?= $name === $tab ? ' aria-current="page"' : '' ?> href="<?= e($base . ($name === 'overview' ? '' : '?tab=' . $name)) ?>"><?= icon($symbol) ?><?= e(t('vms.tab_' . $name)) ?></a></li>
    <?php endforeach; ?>
</ul>

<?php if ($tab === 'overview'): ?>
<?php if ($m !== null && $m['busy'] && in_array($m['job']['action'], ['create', 'rebuild'], true)): ?><div class="alert alert-info" role="status"><?= e(t($istWindows ? 'vms.windows_creating_hint' : 'vms.creating_hint')) ?></div><?php endif; ?>
<div class="row g-3 mb-4">
    <?php
    $kacheln = [['vms.cpu', (string) (int) $vm['cpu'], ''],
        ['vms.memory_short', bytes_text((int) $vm['memory_mb'] * 1048576), $laeuft && $m['memory_used'] > 0 ? t('vms.used', ['value' => bytes_text($m['memory_used'])]) : ''],
        ['vms.disk_short', (int) $vm['disk_gb'] . ' GB', $da && $m['disk_used'] > 0 ? t('vms.used', ['value' => bytes_text($m['disk_used'])]) : ''],
        ['vms.traffic', $laeuft ? bytes_text($m['received'] + $m['sent']) : '–', $laeuft ? t('vms.traffic_hint') : '']];
    foreach ($kacheln as [$text, $wert, $dazu]): ?>
        <div class="col-6 col-lg-3"><div class="card h-100"><div class="card-body"><div class="small text-secondary"><?= e(t($text)) ?></div><div class="fs-5 fw-medium"><?= e($wert) ?></div><div class="small text-secondary"><?= e($dazu) ?></div></div></div></div>
    <?php endforeach; ?>
</div>
<?php if ($erreichbar): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.reach')) ?></h2></div>
    <div class="card-body">
        <?php if ($istWindows): ?>
            <?php if ($ssh !== null && $adresse !== ''): $ziel = $adresse . ($ssh === 3389 ? '' : ':' . $ssh); ?>
            <p class="mb-2"><?= e(t('vms.reach_desktop')) ?></p>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3"><code class="fs-6 text-break"><?= e($ziel) ?></code>
                <button class="btn btn-sm sv-chip" type="button" data-sv-copy="<?= e($ziel) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button></div>
            <?php endif; ?>
            <p class="small mb-2"><?= e($m['rdp_from'] === [] ? t('vms.desktop_closed') : t('vms.desktop_open', ['addresses' => implode(', ', $m['rdp_from'])])) ?> <a href="<?= e($base) ?>?tab=network"><?= e(t('vms.desktop_change')) ?></a></p>
        <?php elseif ($ssh !== null && $adresse !== ''): $befehl = 'ssh ' . ($ssh === 22 ? '' : '-p ' . $ssh . ' ') . 'root@' . $adresse; ?>
            <p class="mb-2"><?= e(t('vms.reach_ssh')) ?></p>
            <div class="d-flex flex-wrap align-items-center gap-2 mb-3"><code class="fs-6 text-break"><?= e($befehl) ?></code>
                <button class="btn btn-sm sv-chip" type="button" data-sv-copy="<?= e($befehl) ?>" data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button></div>
        <?php endif; ?>
        <p class="small text-secondary mb-0"><?= e(t($istWindows ? 'vms.reach_screen' : 'vms.reach_console')) ?></p>
    </div>
</section>
<?php endif; ?>
<section class="card mb-4"><div class="card-body d-flex gap-3"><?= icon('info', 'text-secondary flex-shrink-0 mt-1') ?><p class="mb-0 small text-secondary"><?= e(t('vms.responsibility')) ?></p></div></section>

<?php elseif ($tab === 'console'): ?>
<section class="card mb-4"><div class="card-body">
    <?= View::partial('partials/terminal', ['openUrl' => $base . '/console/open', 'hint' => t('vms.console_hint'), 'ready' => $laeuft, 'notReady' => t('vms.console_off')]) ?>
</div></section>

<?php elseif ($tab === 'screen'): ?>
<section class="card mb-4"><div class="card-body">
    <?php if (!$laeuft && !$richtetEin): ?><div class="alert alert-warning mb-0" role="alert"><?= e(t('vms.console_off')) ?></div>
    <?php else: ?>
    <?php if ($richtetEin): ?><div class="alert alert-info" role="status"><?= e(t('vms.windows_creating_hint')) ?></div><?php endif; ?>
    <div data-sv-screen="<?= e($base) ?>/screen" data-sv-screen-csrf="<?= e(\Sernuvio\Core\Csrf::token()) ?>" data-sv-screen-wait="<?= e(t('vms.screen_waiting')) ?>">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <span class="small text-secondary" role="status" data-sv-screen-text><?= e(t('vms.screen_waiting')) ?></span>
            <span class="d-flex flex-wrap gap-2">
                <button class="btn btn-sm sv-chip" type="button" data-sv-screen-keys="ControlLeft AltLeft Delete">Ctrl+Alt+Del</button>
                <button class="btn btn-sm sv-chip" type="button" data-sv-screen-keys="MetaLeft"><?= e(t('vms.screen_start_key')) ?></button>
            </span>
        </div>
        <img class="sv-vm-screen" alt="<?= e(t('vms.screen_alt')) ?>" tabindex="0" width="1280" height="800" draggable="false">
        <p class="small text-secondary mt-2 mb-0"><?= e(t('vms.screen_hint')) ?></p>
    </div>
    <?php endif; ?>
</div></section>

<?php elseif ($tab === 'network'): ?>
<?php if ($istWindows && $m !== null): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.desktop')) ?></h2></div>
    <div class="card-body">
        <?php if (in_array('0.0.0.0/0', $m['rdp_from'], true)): ?><div class="alert alert-warning" role="alert"><?= e(t('vms.desktop_all')) ?></div><?php endif; ?>
        <form method="post" action="<?= e($base) ?>/desktop"><?= csrf_field() ?>
            <label class="form-label" for="desktop-from"><?= e(t('vms.desktop_from')) ?></label>
            <div class="d-flex flex-wrap gap-2"><input class="form-control font-monospace flex-grow-1 w-auto" id="desktop-from" name="rdp_from" value="<?= e(implode(', ', $m['rdp_from'])) ?>" autocapitalize="none" spellcheck="false">
                <button class="btn btn-primary" type="submit"<?= $m['busy'] ? ' disabled' : '' ?>><?= e(t('common.save')) ?></button></div>
            <div class="form-text"><?= e(t('vms.desktop_from_hint')) ?><?= $myAddress === '' ? '' : ' ' . e(t('vms.desktop_mine', ['address' => $myAddress])) ?></div>
        </form>
    </div>
</section>
<?php endif; ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.ports')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.ports_intro', ['address' => $state['address'] ?? ''])) ?></p>
        <?php if (($m['ports'] ?? []) !== []): ?>
        <div class="table-responsive"><table class="table align-middle">
            <thead><tr><th scope="col"><?= e(t('vms.port_outside')) ?></th><th scope="col"><?= e(t('vms.port_inside')) ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($m['ports'] as $p): ?>
                <tr><td class="font-monospace"><?= e(($state['address'] ?? '') . ':' . $p['listen']) ?></td><td><?= $p['target'] ?> <span class="text-secondary small"><?= e(strtoupper($p['protocol'])) ?><?= $p['target'] === 22 ? ' · SSH' : ($p['target'] === 3389 ? ' · ' . e(t('vms.desktop')) : '') ?></span></td>
                    <td class="text-end"><form method="post" action="<?= e($base) ?>/ports/delete" data-sv-confirm="<?= e(t('vms.port_delete_confirm')) ?>"><?= csrf_field() ?><input type="hidden" name="protocol" value="<?= e($p['protocol']) ?>"><input type="hidden" name="listen" value="<?= $p['listen'] ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><?= e(t('common.delete')) ?></button></form></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
        <?php if ($frei): ?>
        <form method="post" action="<?= e($base) ?>/ports" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <div class="col-6 col-sm-3"><label class="form-label small" for="port-target"><?= e(t('vms.port_inside')) ?></label><input class="form-control" type="number" id="port-target" name="target" min="1" max="65535" placeholder="80" required></div>
            <div class="col-6 col-sm-2"><label class="form-label small" for="port-protocol"><?= e(t('vms.port_protocol')) ?></label><select class="form-select" id="port-protocol" name="protocol"><option value="tcp">TCP</option><option value="udp">UDP</option></select></div>
            <div class="col-8 col-sm-4"><label class="form-label small" for="port-listen"><?= e(t('vms.port_outside')) ?></label><input class="form-control" type="number" id="port-listen" name="listen" min="<?= $state['ports'][0] ?? 0 ?>" max="<?= $state['ports'][1] ?? 0 ?>" placeholder="<?= e(t('vms.port_auto')) ?>"></div>
            <div class="col-4 col-sm-3"><button class="btn btn-primary w-100" type="submit"><?= e(t('vms.port_add')) ?></button></div>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php if ($m !== null && ($admin || $m['address'] !== '')): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.address')) ?></h2></div>
    <div class="card-body">
        <?php if (!$admin): ?><p class="mb-0"><?= e(t('vms.address_own', ['address' => $m['address']])) ?></p>
        <?php elseif ($state['extra'] === [] && $m['address'] === ''): ?><p class="text-secondary mb-0"><?= e(t('vms.address_none')) ?></p>
        <?php else: ?>
        <p class="text-secondary"><?= e(t('vms.address_intro')) ?></p>
        <form method="post" action="<?= e($base) ?>/address" class="d-flex flex-wrap gap-2">
            <?= csrf_field() ?>
            <select class="form-select w-auto" name="address" aria-label="<?= e(t('vms.address')) ?>">
                <option value=""><?= e(t('vms.address_shared')) ?></option>
                <?php foreach (array_unique([...array_filter([$m['address']]), ...$state['extra']]) as $ip): $weg = $ip !== $m['address'] && in_array($ip, array_column($state['machines'], 'address'), true); ?>
                    <option value="<?= e($ip) ?>"<?= $ip === $m['address'] ? ' selected' : '' ?><?= $weg ? ' disabled' : '' ?>><?= e($ip) ?></option>
                <?php endforeach; ?>
            </select>
            <button class="btn sv-chip" type="submit"><?= e(t('common.save')) ?></button>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php elseif ($tab === 'snapshots'): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between gap-3"><h2 class="h5 mb-0"><?= e(t('vms.tab_snapshots')) ?></h2>
        <?php if ($frei): ?><form method="post" action="<?= e($base) ?>/snapshots"><?= csrf_field() ?><input type="hidden" name="action" value="snapshot"><button class="btn btn-primary btn-sm" type="submit"><?= e(t('vms.snapshot_create')) ?></button></form><?php endif; ?></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.snapshots_intro')) ?></p>
        <?php if (($m['snapshots'] ?? []) === []): ?><p class="mb-0"><?= e(t('vms.snapshots_empty')) ?></p>
        <?php else: ?>
        <ul class="list-group">
            <?php foreach (array_reverse($m['snapshots']) as $s): ?>
                <li class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2"><span><span class="fw-medium"><?= e($s['created'] > 0 ? date(t('vms.date_format'), $s['created']) : $s['name']) ?></span> <span class="small text-secondary"><?= e(str_starts_with($s['name'], 'auto-') ? t('vms.snapshot_auto') : $s['name']) ?></span></span>
                    <?php if ($frei): ?><span class="d-flex gap-2">
                        <?php foreach (['restore' => ['sv-chip', 'vms.snapshot_restore', 'vms.snapshot_restore_confirm'], 'snapshot-delete' => ['btn-outline-danger', 'common.delete', 'vms.snapshot_delete_confirm']] as $aktion => [$klasse, $text, $frage]): ?>
                            <form method="post" action="<?= e($base) ?>/snapshots" data-sv-confirm="<?= e(t($frage)) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $aktion ?>"><input type="hidden" name="snapshot" value="<?= e($s['name']) ?>"><button class="btn btn-sm <?= $klasse ?>" type="submit"><?= e(t($text)) ?></button></form>
                        <?php endforeach; ?></span><?php endif; ?></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
    <?php if ($da): ?>
    <div class="card-footer bg-transparent"><form method="post" action="<?= e($base) ?>/snapshots/auto" class="d-flex flex-wrap align-items-center justify-content-between gap-2"><?= csrf_field() ?>
        <input type="hidden" name="enabled" value="<?= $m['auto'] ? '0' : '1' ?>">
        <span class="small"><?= e(t($m['auto'] ? 'vms.auto_on' : 'vms.auto_off')) ?></span><button class="btn btn-sm sv-chip" type="submit"><?= e(t($m['auto'] ? 'vms.auto_disable' : 'vms.auto_enable')) ?></button></form></div>
    <?php endif; ?>
</section>

<?php else: ?>
<?php if ($da): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.resize')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.resize_intro_' . $vm['type'])) ?></p>
        <form method="post" action="<?= e($base) ?>/size" class="row g-3 align-items-end">
            <?= csrf_field() ?>
            <?php foreach (['cpu' => ['vms.cpu', 1, (int) $vm['cpu']], 'memory_mb' => ['vms.memory', 256, (int) $vm['memory_mb']], 'disk_gb' => ['vms.disk', (int) $vm['disk_gb'], (int) $vm['disk_gb']]] as $feld => [$text, $min, $wert]): ?>
                <div class="col-12 col-sm-4"><label class="form-label" for="size-<?= $feld ?>"><?= e(t($text)) ?></label><input class="form-control" type="number" id="size-<?= $feld ?>" name="<?= $feld ?>" min="<?= $min ?>" value="<?= $wert ?>" required></div>
            <?php endforeach; ?>
            <div class="col-12"><button class="btn btn-primary" type="submit"<?= !$frei || ($laeuft && $vm['type'] === 'vm') ? ' disabled' : '' ?>><?= e(t('common.save')) ?></button>
                <?php if ($laeuft && $vm['type'] === 'vm'): ?><span class="small text-secondary ms-2"><?= e(t('vms.error.must_stop')) ?></span><?php endif; ?></div>
        </form>
    </div>
</section>
<?php if (!$istWindows): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.password_heading')) ?></h2></div>
    <div class="card-body">
        <?php if (!$laeuft): ?><p class="text-secondary mb-0"><?= e(t('vms.password_off')) ?></p><?php else: ?>
        <form method="post" action="<?= e($base) ?>/password" class="d-flex flex-wrap gap-2"><?= csrf_field() ?>
            <input class="form-control" style="max-width: 20rem" type="password" name="password" aria-label="<?= e(t('vms.root_password')) ?>" minlength="<?= VmManager::MIN_PASSWORD ?>" autocomplete="new-password" required>
            <button class="btn sv-chip" type="submit"><?= e(t('common.save')) ?></button></form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php if ($admin): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.assign')) ?></h2></div>
    <div class="card-body"><form method="post" action="<?= e($base) ?>/assign" class="row g-3 align-items-end"><?= csrf_field() ?>
        <div class="col-12 col-md-5"><label class="form-label" for="assign-name"><?= e(t('vms.name')) ?></label><input class="form-control" id="assign-name" name="name" maxlength="40" value="<?= e($vm['name']) ?>" required></div>
        <div class="col-12 col-md-5"><label class="form-label" for="assign-owner"><?= e(t('vms.owner')) ?></label><?= View::partial('vms/owner', ['id' => 'assign-owner', 'users' => $users, 'selected' => (int) ($vm['owner_id'] ?? 0)]) ?></div>
        <div class="col-12 col-md-2"><button class="btn sv-chip w-100" type="submit"><?= e(t('common.save')) ?></button></div></form></div>
</section>
<?php endif; ?>
<?php if ($m !== null && !$m['busy'] && (!$istWindows || $admin)): $isos = $windows ? $state['windows']['isos'] : []; ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.rebuild')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.rebuild_intro')) ?></p>
        <form method="post" action="<?= e($base) ?>/rebuild" class="row g-3" data-sv-vm-form><?= csrf_field() ?>
            <div class="col-12 col-md-6"><label class="form-label" for="rebuild-image"><?= e(t('vms.image')) ?></label><select class="form-select" id="rebuild-image" name="image"><?php foreach (VmCatalog::IMAGES as $kennung => $name): ?><option value="<?= e($kennung) ?>"<?= $kennung === $vm['image'] ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?><?php foreach ($isos as $kennung => $i): ?><option value="<?= e($kennung) ?>"<?= $kennung === $vm['image'] ? ' selected' : '' ?>><?= e(VmCatalog::name($kennung) . ' (' . $i['language'] . ')') ?></option><?php endforeach; ?></select></div>
            <div class="w-100 m-0"></div>
            <?= View::partial('vms/access', ['id' => 'rebuild', 'keys' => '']) ?>
            <?php if ($isos !== []): ?><?= View::partial('vms/windows-fields', ['id' => 'rebuild', 'isos' => $isos, 'from' => $m['rdp_from'] === [] ? $myAddress : implode(', ', $m['rdp_from'])]) ?><?php endif; ?>
            <div class="col-12 col-md-6"><label class="form-label" for="rebuild-confirm"><?= e(t('vms.confirm_name', ['name' => $vm['name']])) ?></label><input class="form-control" id="rebuild-confirm" name="confirm" autocomplete="off" autocapitalize="none" required></div>
            <div class="col-12"><button class="btn btn-outline-danger" type="submit"><?= e(t('vms.rebuild_button')) ?></button></div>
        </form>
    </div>
</section>
<?php endif; ?>
<section class="card mb-4 border-danger-subtle">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.delete')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.delete_intro')) ?></p>
        <form method="post" action="<?= e($base) ?>/delete" class="d-flex flex-wrap align-items-end gap-2"><?= csrf_field() ?>
            <div><label class="form-label" for="delete-confirm"><?= e(t('vms.confirm_name', ['name' => $vm['name']])) ?></label><input class="form-control" id="delete-confirm" name="confirm" autocomplete="off" autocapitalize="none" required></div>
            <button class="btn btn-danger" type="submit"<?= $m !== null && $m['busy'] && !$richtetEin ? ' disabled' : '' ?>><?= e(t('vms.delete')) ?></button>
        </form>
    </div>
</section>
<?php endif; ?>
