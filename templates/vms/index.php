<?php
/**
 * @var bool $admin @var bool $ready @var bool $mayCreate
 * @var array{level: string, reason: string} $support
 * @var ?array<string, mixed> $state siehe VmManager::normalize()
 * @var ?string $error
 * @var list<array<string, mixed>> $vms
 * @var list<int> $orphans
 * @var ?array{memory_mb: int, disk_gb: int} $free
 * @var array<string, array<string, mixed>> $quota
 * @var list<array<string, mixed>> $users
 * @var ?array<string, mixed> $job Einrichtung
 * @var string $setupProblem @var int $freeGb
 * @var bool $windows darf Windows anlegen @var string $myAddress
 */
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\View;
use Sernuvio\Core\VmCatalog;
use Sernuvio\Core\VmSupport;

$a = $_SESSION['vm_form'] ?? [];
unset($_SESSION['vm_form']);
$a += ['name' => '', 'type' => 'vm', 'image' => 'debian-13', 'cpu' => 1, 'memory_mb' => 1024, 'disk_gb' => 10, 'ssh_keys' => '', 'owner_id' => 0, 'rdp_from' => $myAddress];
$isos = $windows ? $state['windows']['isos'] : [];
$vorbereitung = $windows && $state['windows']['busy'];
$rest = static fn (string $feld): ?int => empty($quota[$feld]['limit']) ? null : max(0, $quota[$feld]['limit'] - $quota[$feld]['used']);
$voll = !$admin && ($rest('max_vms') === 0 || $rest('max_vm_cpu') === 0 || ($rest('max_vm_memory_mb') ?? 256) < 256 || ($rest('max_vm_disk_gb') ?? 5) < 5);
$laeuft = $job !== null && in_array($job['status'], [UpdateManager::JOB_PENDING, UpdateManager::JOB_RUNNING], true);
$beschaeftigt = $laeuft || $vorbereitung || array_filter($vms, static fn (array $v): bool => $state['machines'][(int) $v['id']]['busy'] ?? false) !== [];
$max = static fn (?int $wert): string => $wert === null ? '' : ' max="' . $wert . '"';
?>
<div class="mb-4"<?= $beschaeftigt ? ' data-sv-poll="5"' : '' ?>>
    <h1 class="h4 mb-1"><?= e(t('vms.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('vms.subtitle')) ?></p>
</div>

<?php if ($admin): ?><?= View::partial('vms/support', ['support' => $support]) ?><?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-danger" role="alert"><?= e($admin ? $error : t('vms.unavailable')) ?></div>
<?php elseif ($state !== null && !$state['responding']): ?><div class="alert alert-danger" role="alert"><?= e(t($admin ? 'vms.not_responding' : 'vms.unavailable')) ?></div><?php endif; ?>
<?php if (!$ready && !$admin): ?><div class="alert alert-info" role="alert"><?= e(t('vms.not_set_up')) ?></div><?php endif; ?>

<?php if ($laeuft): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.setup_running')) ?></h2></div>
    <div class="card-body">
        <p class="d-flex gap-2"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('vms.setup_running_hint')) ?></span></p>
        <?php if ($job['log'] !== ''): ?><pre class="sv-job-log mb-0"><?= e(implode("\n", array_slice(explode("\n", rtrim($job['log'])), -20))) ?></pre><?php endif; ?>
    </div>
</section>
<?php elseif ($admin && !$ready && $setupProblem !== '-'): ?>
<section class="card mb-4" id="vm-setup">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.setup_heading')) ?></h2></div>
    <div class="card-body">
        <p class="text-secondary"><?= e(t('vms.setup_intro')) ?></p>
        <?php if ($job !== null && $job['status'] === UpdateManager::JOB_FAILED): ?>
            <div class="alert alert-danger" role="alert">
                <p class="mb-1"><?= e(t('vms.setup_failed')) ?></p>
                <details open><summary class="small"><?= e(t('update.show_log')) ?></summary><pre class="sv-job-log mt-2 mb-0"><?= e(implode("\n", array_slice(explode("\n", rtrim($job['log'])), -20))) ?></pre></details>
            </div>
        <?php endif; ?>
        <?php if ($setupProblem !== ''): ?>
            <div class="alert alert-warning mb-0" role="alert"><?= e($setupProblem) ?></div>
        <?php elseif ($freeGb < 15): ?>
            <div class="alert alert-warning mb-0" role="alert"><?= e(t('vms.setup_no_space', ['free' => $freeGb])) ?></div>
        <?php else: ?>
        <form method="post" action="/vms/setup">
            <?= csrf_field() ?>
            <label class="form-label" for="vm-size"><?= e(t('vms.setup_size')) ?></label>
            <div class="input-group" style="max-width: 14rem">
                <input class="form-control" type="number" id="vm-size" name="size" min="10" max="<?= $freeGb - 5 ?>" value="<?= max(10, (int) floor($freeGb * .6)) ?>" required>
                <span class="input-group-text">GB</span>
            </div>
            <div class="form-text mb-3"><?= e(t('vms.setup_size_hint', ['free' => $freeGb])) ?></div>
            <button class="btn btn-primary" type="submit"><?= e(t('vms.setup_button')) ?></button>
        </form>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($ready || $vms !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent d-flex align-items-center justify-content-between gap-3">
        <h2 class="h5 mb-0"><?= e(t('vms.list')) ?></h2>
        <?php if ($mayCreate && !$voll): ?>
            <button class="btn btn-primary btn-sm d-inline-flex align-items-center gap-2" type="button" data-bs-toggle="collapse" data-bs-target="#vm-create" aria-controls="vm-create" aria-expanded="<?= $a['name'] !== '' ? 'true' : 'false' ?>"><?= icon('add') ?><?= e(t('vms.create')) ?></button>
        <?php endif; ?>
    </div>
    <?php if ($mayCreate && $voll): ?><div class="card-body border-bottom small text-secondary"><?= e(t('vms.quota_full')) ?></div><?php endif; ?>
    <?php if ($mayCreate && !$voll): ?>
    <div class="collapse<?= $a['name'] !== '' ? ' show' : '' ?>" id="vm-create">
        <form method="post" action="/vms" class="card-body border-bottom" data-sv-vm-form>
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-12 col-md-6">
                    <label class="form-label" for="vm-name"><?= e(t('vms.name')) ?></label>
                    <input class="form-control" id="vm-name" name="name" maxlength="40" pattern="[a-z0-9]([a-z0-9\-]*[a-z0-9])?" placeholder="web1" autocapitalize="none" spellcheck="false" value="<?= e($a['name']) ?>" required>
                    <div class="form-text"><?= e(t('vms.name_hint')) ?></div>
                </div>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="vm-image"><?= e(t('vms.image')) ?></label>
                    <select class="form-select" id="vm-image" name="image">
                        <?php foreach (VmCatalog::IMAGES as $kennung => $name): ?><option value="<?= e($kennung) ?>"<?= $kennung === $a['image'] ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?>
                        <?php foreach ($isos as $kennung => $i): ?><option value="<?= e($kennung) ?>"<?= $kennung === $a['image'] ? ' selected' : '' ?>><?= e(VmCatalog::name($kennung) . ' (' . $i['language'] . ')') ?></option><?php endforeach; ?>
                        <?php if ($windows && $isos === []): ?><option value="windows"><?= e(t('vms.windows_option')) ?></option><?php endif; ?>
                    </select>
                </div>
                <?php if ($windows && $isos === []): ?>
                <div class="col-12 d-none" data-sv-os="missing"><div class="alert alert-info mb-0">
                    <p class="fw-medium mb-1"><?= e(t('vms.windows_need_iso')) ?></p>
                    <p><?= e(t('vms.windows_license')) ?></p>
                    <p><a href="https://www.microsoft.com/evalcenter/evaluate-windows-server-2025" target="_blank" rel="noopener noreferrer"><?= e(t('vms.windows_download')) ?></a></p>
                    <?php if ($vorbereitung): ?><p class="mb-0"><?= e(t('vms.windows_preparing')) ?></p><?php else: ?><?= View::partial('vms/windows-upload', ['busy' => false]) ?><?php endif; ?>
                </div></div>
                <?php elseif ($windows): ?>
                <div class="col-12 d-none small text-secondary" data-sv-os="windows"><?= e(t('vms.windows_install_hint')) ?></div>
                <?php endif; ?>
                <?php if ($support['level'] === VmSupport::FULL): ?>
                <fieldset class="col-12" data-sv-os="linux">
                    <legend class="form-label fs-6 mb-1"><?= e(t('vms.type')) ?></legend>
                    <?php foreach (['vm', 'container'] as $typ): ?>
                        <div class="form-check">
                            <input class="form-check-input" type="radio" name="type" id="vm-type-<?= $typ ?>" value="<?= $typ ?>"<?= $a['type'] === $typ ? ' checked' : '' ?>>
                            <label class="form-check-label" for="vm-type-<?= $typ ?>"><?= e(t('vms.type_' . $typ)) ?> <span class="text-secondary small d-block"><?= e(t('vms.type_' . $typ . '_hint')) ?></span></label>
                        </div>
                    <?php endforeach; ?>
                </fieldset>
                <?php else: ?>
                    <input type="hidden" name="type" value="container">
                    <?php if (!$admin): ?><div class="col-12 small text-secondary"><?= e(t('vms.only_containers')) ?></div><?php endif; ?>
                <?php endif; ?>
                <div class="col-12 col-sm-4" data-sv-os="any">
                    <label class="form-label" for="vm-cpu"><?= e(t('vms.cpu')) ?></label>
                    <input class="form-control" type="number" id="vm-cpu" name="cpu" min="1"<?= $max($rest('max_vm_cpu') ?? 128) ?> value="<?= (int) $a['cpu'] ?>" required>
                </div>
                <div class="col-12 col-sm-4" data-sv-os="any">
                    <label class="form-label" for="vm-memory"><?= e(t('vms.memory')) ?></label>
                    <input class="form-control" type="number" id="vm-memory" name="memory_mb" min="256"<?= $max($rest('max_vm_memory_mb') ?? ($free['memory_mb'] ?? null)) ?> value="<?= (int) min($a['memory_mb'], $rest('max_vm_memory_mb') ?? $a['memory_mb']) ?>" required>
                    <?php if ($free !== null): ?><div class="form-text"><?= e(t('vms.free', ['value' => bytes_text($free['memory_mb'] * 1048576)])) ?></div><?php endif; ?>
                </div>
                <div class="col-12 col-sm-4" data-sv-os="any">
                    <label class="form-label" for="vm-disk"><?= e(t('vms.disk')) ?></label>
                    <input class="form-control" type="number" id="vm-disk" name="disk_gb" min="5"<?= $max($rest('max_vm_disk_gb') ?? ($free['disk_gb'] ?? null)) ?> value="<?= (int) min($a['disk_gb'], $rest('max_vm_disk_gb') ?? $a['disk_gb']) ?>" required>
                    <?php if ($free !== null): ?><div class="form-text"><?= e(t('vms.free', ['value' => $free['disk_gb'] . ' GB'])) ?></div><?php endif; ?>
                </div>
                <?= View::partial('vms/access', ['id' => 'vm', 'keys' => (string) $a['ssh_keys']]) ?>
                <?php if ($isos !== []): ?><?= View::partial('vms/windows-fields', ['id' => 'vm', 'isos' => $isos, 'from' => (string) $a['rdp_from']]) ?><?php endif; ?>
                <?php if ($admin): ?>
                <div class="col-12 col-md-6">
                    <label class="form-label" for="vm-owner"><?= e(t('vms.owner')) ?></label>
                    <?= View::partial('vms/owner', ['id' => 'vm-owner', 'users' => $users, 'selected' => (int) $a['owner_id']]) ?>
                </div>
                <?php endif; ?>
                <div class="col-12" data-sv-os="any"><button class="btn btn-primary" type="submit"><?= e(t('vms.create')) ?></button></div>
            </div>
        </form>
    </div>
    <?php endif; ?>
    <?php if ($vms === []): ?>
        <div class="card-body text-secondary"><?= e(t('vms.empty')) ?></div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($vms as $vm): $m = $state['machines'][(int) $vm['id']] ?? null; ?>
                <a class="list-group-item list-group-item-action py-3 d-flex align-items-center gap-3" href="/vms/<?= (int) $vm['id'] ?>">
                    <?= icon($vm['type'] === 'vm' ? 'server' : 'package', 'text-secondary flex-shrink-0') ?>
                    <span class="flex-grow-1 min-w-0">
                        <span class="d-flex flex-wrap align-items-center gap-2"><span class="fw-medium"><?= e($vm['name']) ?></span><?= View::partial('vms/status', ['m' => $m]) ?></span>
                        <span class="small text-secondary d-block"><?= e(VmCatalog::name((string) $vm['image'])) ?> · <?= e(t('vms.size', ['cpu' => (int) $vm['cpu'], 'memory' => bytes_text((int) $vm['memory_mb'] * 1048576), 'disk' => (int) $vm['disk_gb']])) ?><?php if ($admin): ?> · <?= e($vm['owner_email'] ?? t('vms.no_owner')) ?><?php endif; ?></span>
                    </span>
                    <?= icon('chevron', 'text-secondary flex-shrink-0') ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($orphans !== []): ?><div class="card-footer bg-transparent small text-secondary"><?= e(t('vms.orphans', ['names' => implode(', ', array_map(static fn (int $n): string => 'sv' . $n, $orphans))])) ?></div><?php endif; ?>
</section>
<?php endif; ?>

<?php if (!$admin && $ready && $quota !== []): ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.quota_heading')) ?></h2></div>
    <div class="card-body row g-3">
        <?php foreach ($quota as $feld => $wert): ?>
            <div class="col-6 col-lg-3"><div class="small text-secondary"><?= e(t('vms.quota_' . $feld)) ?></div>
                <div class="fw-medium"><?= e($wert['used'] . ($wert['limit'] > 0 ? ' / ' . $wert['limit'] : '')) ?></div></div>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($windows && ($isos !== [] || $vorbereitung || $state['windows']['error'] !== '')): $w = $state['windows']; ?>
<section class="card mb-4" id="vm-windows">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.windows_heading')) ?></h2></div>
    <div class="card-body">
        <?php if ($vorbereitung): ?>
            <p class="d-flex gap-2" role="status"><span class="spinner-border spinner-border-sm mt-1 flex-shrink-0" aria-hidden="true"></span><span><?= e(t('vms.windows_step_' . (in_array($w['step'], ['packages', 'read', 'drivers', 'build'], true) ? $w['step'] : 'prepare'))) ?> <span class="d-block small text-secondary"><?= e(t('vms.windows_preparing')) ?></span></span></p>
        <?php elseif ($w['error'] !== ''): ?>
            <div class="alert alert-danger" role="alert"><p class="fw-medium mb-1"><?= e(t('vms.windows_failed')) ?></p><p class="small mb-0 text-break"><?= e(in_array($w['error'], ['not_windows', 'not_x64', 'in_use', 'interrupted'], true) ? t('vms.windows_error_' . $w['error']) : $w['error']) ?></p></div>
        <?php endif; ?>
        <?php if ($isos !== []): ?>
        <ul class="list-group mb-3">
            <?php foreach ($isos as $kennung => $i): ?>
                <li class="list-group-item d-flex flex-wrap align-items-center justify-content-between gap-2"><span><span class="fw-medium"><?= e(VmCatalog::name($kennung)) ?></span> <span class="small text-secondary"><?= e($i['language'] . ' · ' . bytes_text($i['size']) . ($i['eval'] ? ' · ' . t('vms.windows_eval') : '')) ?></span></span>
                    <form method="post" action="/vms/windows/delete" data-sv-confirm="<?= e(t('vms.windows_delete_confirm')) ?>"><?= csrf_field() ?><input type="hidden" name="image" value="<?= e($kennung) ?>"><button class="btn btn-sm btn-outline-danger" type="submit"><?= e(t('common.delete')) ?></button></form></li>
            <?php endforeach; ?>
        </ul>
        <p class="small text-secondary"><?= e(t('vms.windows_license')) ?></p>
        <?= View::partial('vms/windows-upload', ['busy' => $vorbereitung]) ?>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php if ($admin && $state !== null && $state['responding']): $pool = $state['pool']; $prozent = $pool['total'] > 0 ? (int) floor(100 * $pool['used'] / $pool['total']) : 0; ?>
<section class="card mb-4">
    <div class="card-header bg-transparent"><h2 class="h5 mb-0"><?= e(t('vms.server')) ?></h2></div>
    <div class="card-body">
        <div class="d-flex justify-content-between small mb-1"><span><?= e(t('vms.pool')) ?></span><span><?= e(t('vms.pool_used', ['used' => bytes_text($pool['used']), 'total' => bytes_text($pool['total'])])) ?></span></div>
        <div class="progress mb-3" style="height: .5rem" role="progressbar" aria-label="<?= e(t('vms.pool')) ?>" aria-valuenow="<?= $prozent ?>" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar<?= $prozent >= 95 ? ' bg-danger' : ($prozent >= 85 ? ' bg-warning' : '') ?>" style="width: <?= $prozent ?>%"></div></div>
        <p class="small text-secondary"><?= e(t('vms.server_text', ['memory' => bytes_text($state['memory']['reserve'] * 1048576), 'version' => $state['version']])) ?></p>
        <form method="post" action="/vms/pool" class="d-flex flex-wrap align-items-end gap-2">
            <?= csrf_field() ?>
            <div>
                <label class="form-label small" for="vm-grow"><?= e(t('vms.pool_grow')) ?></label>
                <div class="input-group input-group-sm" style="width: 10rem"><input class="form-control" type="number" id="vm-grow" name="gb" min="<?= $pool['gb'] + 1 ?>" max="<?= max($pool['gb'] + 1, $pool['gb'] + $freeGb - 5) ?>" value="<?= $pool['gb'] ?>"><span class="input-group-text">GB</span></div>
            </div>
            <button class="btn btn-sm sv-chip" type="submit"><?= e(t('vms.pool_grow_button')) ?></button>
        </form>
    </div>
</section>
<?php endif; ?>
