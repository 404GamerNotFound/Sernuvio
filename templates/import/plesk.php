<?php
/**
 * Umzug aus Plesk.
 *
 * @var array<string, mixed> $source        PleskImport::source()
 * @var list<string> $fingerprints          Hostschlüssel, solange ihnen noch nicht vertraut wird
 * @var array{read_at: ?string, sites: list<array<string, mixed>>} $inventory
 * @var list<array<string, mixed>> $jobs
 * @var bool $busy
 * @var list<array<string, mixed>> $users
 */
use Sernuvio\Core\PleskImport;

$configured = $source['host'] !== '' && $source['public'] !== '';
$ready = $configured && $source['trusted'] && $source['checked'] !== null;
$jobBadge = [
    PleskImport::JOB_PENDING => ['secondary', 'settings.job_pending'],
    PleskImport::JOB_RUNNING => ['info', 'settings.job_running'],
    PleskImport::JOB_DONE => ['success', 'settings.job_done'],
    PleskImport::JOB_FAILED => ['danger', 'settings.job_failed'],
];
?>
<div class="mb-4">
    <h1 class="h3 mb-1"><?= e(t('plesk.title')) ?></h1>
    <p class="text-secondary mb-0"><?= e(t('plesk.subtitle')) ?></p>
</div>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex align-items-center gap-2">
        <span class="badge rounded-pill <?= $ready ? 'text-bg-success' : 'text-bg-secondary' ?>">1</span>
        <span class="fw-medium"><?= e(t('plesk.step_connect')) ?></span>
        <?php if ($ready): ?>
            <span class="small text-secondary ms-auto"><?= e(t('plesk.connected', ['host' => $source['host'], 'version' => $source['plesk']])) ?></span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="post" action="/import/plesk/source" class="row g-2 align-items-end mb-3">
            <?= csrf_field() ?>
            <div class="col-md-5">
                <label class="form-label" for="sv-plesk-host"><?= e(t('plesk.host')) ?></label>
                <input class="form-control sv-mono" id="sv-plesk-host" name="host" required maxlength="253"
                       value="<?= e($source['host']) ?>" placeholder="server.example.com">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="sv-plesk-port"><?= e(t('plesk.port')) ?></label>
                <input class="form-control" id="sv-plesk-port" name="port" type="number" min="1" max="65535" value="<?= (int) $source['port'] ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label" for="sv-plesk-user"><?= e(t('plesk.user')) ?></label>
                <input class="form-control sv-mono" id="sv-plesk-user" name="user" maxlength="32" value="<?= e($source['user']) ?>">
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn <?= $configured ? 'sv-chip' : 'btn-primary' ?> w-100"><?= e(t($configured ? 'plesk.save_target' : 'plesk.prepare')) ?></button>
            </div>
        </form>

        <?php if ($configured): ?>
            <div class="mb-3">
                <div class="fw-medium small mb-1"><?= e(t('plesk.public_key')) ?></div>
                <div class="d-flex align-items-start gap-2">
                    <pre class="sv-output flex-grow-1 mb-0 text-break"><?= e($source['public']) ?></pre>
                    <button type="button" class="btn btn-sm sv-chip flex-shrink-0" data-sv-copy="<?= e($source['public']) ?>"
                            data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                </div>
                <div class="form-text"><?= e(t('plesk.public_key_hint', ['user' => $source['user']])) ?></div>
            </div>

            <?php if (!$source['trusted']): ?>
                <div class="alert alert-warning">
                    <div class="fw-medium mb-1"><?= e(t('plesk.fingerprint_title')) ?></div>
                    <p class="small mb-2"><?= e(t('plesk.fingerprint_hint')) ?></p>
                    <pre class="sv-output small mb-2"><?= e(implode("\n", $fingerprints)) ?></pre>
                    <form method="post" action="/import/plesk/trust">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-sm btn-warning"><?= e(t('plesk.trust')) ?></button>
                    </form>
                </div>
            <?php else: ?>
                <div class="d-flex flex-wrap gap-2">
                    <form method="post" action="/import/plesk/check">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn <?= $ready ? 'sv-chip' : 'btn-primary' ?>"><?= e(t('plesk.check')) ?></button>
                    </form>
                    <form method="post" action="/import/plesk/forget" data-sv-confirm="<?= e(t('plesk.forget_confirm')) ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn sv-chip text-danger"><?= e(t('plesk.forget')) ?></button>
                    </form>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center gap-2">
        <span class="badge rounded-pill <?= $inventory['sites'] !== [] ? 'text-bg-success' : 'text-bg-secondary' ?>">2</span>
        <span class="fw-medium"><?= e(t('plesk.step_inventory')) ?></span>
        <?php if ($inventory['read_at'] !== null): ?>
            <span class="small text-secondary"><?= e(t('plesk.read_at', ['time' => $inventory['read_at']])) ?></span>
        <?php endif; ?>
        <form method="post" action="/import/plesk/inventory" class="ms-auto">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-sm <?= $inventory['sites'] === [] ? 'btn-primary' : 'sv-chip' ?>" <?= $ready ? '' : 'disabled' ?>>
                <?= e(t('plesk.read_inventory')) ?>
            </button>
        </form>
    </div>
    <?php if ($inventory['sites'] === []): ?>
        <div class="card-body"><p class="text-secondary mb-0"><?= e(t($ready ? 'plesk.inventory_empty' : 'plesk.inventory_needs_connection')) ?></p></div>
    <?php else: ?>
        <form method="post" action="/import/plesk/start">
            <?= csrf_field() ?>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th></th>
                            <th><?= e(t('plesk.domain')) ?></th>
                            <th>PHP</th>
                            <th><?= e(t('plesk.databases')) ?></th>
                            <th><?= e(t('plesk.mailboxes')) ?></th>
                            <th><?= e(t('plesk.dns_records')) ?></th>
                            <th><?= e(t('plesk.customer')) ?></th>
                            <th><?= e(t('plesk.notes')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($inventory['sites'] as $i => $site): ?>
                            <tr>
                                <td><input class="form-check-input" type="checkbox" name="domains[]" id="sv-plesk-<?= (int) $i ?>"
                                           value="<?= e((string) $site['domain']) ?>" <?= $site['exists'] ? 'disabled' : '' ?>></td>
                                <td<?= ($site['parent'] ?? '') !== '' ? ' class="ps-4"' : '' ?>>
                                    <?php if (($site['parent'] ?? '') !== ''): ?><span class="text-secondary" aria-hidden="true">↳ </span><?php endif; ?>
                                    <label for="sv-plesk-<?= (int) $i ?>" class="fw-medium"><?= e((string) $site['domain']) ?></label>
                                    <?php if (($site['parent'] ?? '') !== ''): ?>
                                        <div class="small text-secondary"><?= e(t('subdomain.of', ['domain' => (string) $site['parent']])) ?></div>
                                    <?php endif; ?>
                                    <?php if ((array) $site['aliases'] !== []): ?>
                                        <div class="small text-secondary"><?= e(implode(', ', (array) $site['aliases'])) ?></div>
                                    <?php endif; ?>
                                    <?php if ($site['status'] === 'suspended'): ?>
                                        <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="sv-mono small"><?= e((string) ($site['php'] ?: '–')) ?></td>
                                <td class="small"><?= e(implode(', ', array_column((array) $site['databases'], 'name')) ?: '–') ?></td>
                                <td class="small"><?= count((array) $site['mailboxes']) ?></td>
                                <td class="small"><?= is_array($site['dns'] ?? null) ? count((array) $site['dns']['records']) : '–' ?></td>
                                <td class="small">
                                    <?php if (is_array($site['customer'] ?? null)): ?>
                                        <div><?= e((string) $site['customer']['email']) ?></div>
                                    <?php else: ?>–<?php endif; ?>
                                    <?php if (is_array($site['plan'] ?? null)): ?>
                                        <div class="text-secondary"><?= e(t('plesk.plan_named', ['name' => (string) $site['plan']['name']])) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-secondary">
                                    <?php if ($site['exists']): ?><div><?= e(t('plesk.exists_here')) ?></div><?php endif; ?>
                                    <?php foreach ((array) $site['skipped'] as $note): ?><div><?= e(\Sernuvio\Core\PleskImport::note($note)) ?></div><?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-body border-top">
                <div class="row g-3 align-items-end">
                    <div class="col-md-5">
                        <div class="form-label"><?= e(t('plesk.parts')) ?></div>
                        <?php foreach (PleskImport::PARTS as $part): ?>
                            <div class="form-check form-check-inline">
                                <input class="form-check-input" type="checkbox" name="parts[]" value="<?= e($part) ?>" id="sv-plesk-part-<?= e($part) ?>" checked>
                                <label class="form-check-label" for="sv-plesk-part-<?= e($part) ?>"><?= e(t('plesk.part_' . $part)) ?></label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="sv-plesk-owner"><?= e(t('plesk.owner')) ?></label>
                        <select class="form-select" id="sv-plesk-owner" name="owner">
                            <option value="0"><?= e(t('plesk.owner_none')) ?></option>
                            <option value="-1"><?= e(t('plesk.owner_from_plesk')) ?></option>
                            <?php foreach ($users as $user): ?>
                                <option value="<?= (int) $user['id'] ?>"><?= e((string) $user['name'] . ' · ' . (string) $user['email']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <button type="submit" class="btn btn-primary w-100"><?= e(t('plesk.start')) ?></button>
                    </div>
                </div>
                <p class="small text-secondary mt-3 mb-0"><?= e(t('plesk.start_hint')) ?></p>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php if ($jobs !== []): ?>
    <div class="card"<?= $busy ? ' data-sv-poll="5"' : '' ?>>
        <div class="card-header bg-transparent d-flex align-items-center gap-2">
            <span class="badge rounded-pill text-bg-secondary">3</span>
            <span class="fw-medium"><?= e(t('plesk.step_jobs')) ?></span>
            <?php if ($busy): ?><span class="small text-secondary ms-auto"><?= e(t('settings.auto_refresh')) ?></span><?php endif; ?>
        </div>
        <div class="list-group list-group-flush">
            <?php foreach ($jobs as $job): ?>
                <?php [$tone, $label] = $jobBadge[$job['status']] ?? $jobBadge[PleskImport::JOB_PENDING]; ?>
                <?php $jobId = preg_replace('/[^A-Za-z0-9-]/', '', (string) $job['id']); ?>
                <div class="list-group-item">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                        <span class="fw-medium"><?= e((string) ($job['domain'] ?? '')) ?></span>
                        <span class="small text-secondary"><?= e(implode(', ', array_map(static fn ($p): string => t('plesk.part_' . $p), (array) ($job['parts'] ?? [])))) ?></span>
                        <span class="small text-secondary ms-auto"><?php $zeit = strtotime((string) ($job['created_at'] ?? '')); ?><?= e($zeit === false ? '' : date('d.m.Y H:i', $zeit)) ?></span>
                        <?php if (($job['log'] ?? '') !== ''): ?>
                            <a class="small text-decoration-none" data-bs-toggle="collapse" href="#sv-plesk-job-<?= e($jobId) ?>" role="button"><?= e(t('settings.show_log')) ?></a>
                        <?php endif; ?>
                    </div>
                    <?php if (($job['log'] ?? '') !== ''): ?>
                        <div class="collapse<?= $job['status'] === PleskImport::JOB_RUNNING ? ' show' : '' ?> mt-2" id="sv-plesk-job-<?= e($jobId) ?>">
                            <pre class="sv-output mb-0"><?= e((string) $job['log']) ?></pre>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
