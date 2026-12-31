<?php
/**
 * @var array<string, mixed> $website
 * @var array<string, mixed> $cert      Rückgabe von CertManager::status()
 * @var list<string> $needed            Alle Hostnamen, die abgedeckt sein müssen
 * @var bool $covers
 * @var list<array<string, mixed>> $jobs
 * @var bool $busy
 * @var bool $vhostReady                Konfiguration verwaltet und abgelegt
 * @var bool $documentRootExists
 * @var bool $dnsReady                  eigener PowerDNS eingerichtet (Wildcard per DNS-01 möglich)
 * @var string $actionBase              Ziel der Formulare; für Webseiten auf einem Hosting-Knoten
 *                                      /websites/{id}/hosting/ssl (HostedCertController)
 */
use Sernuvio\Core\AutoCertificate;
use Sernuvio\Core\CertManager;
use Sernuvio\Core\Auth;

$id = (int) $website['id'];
$badge = [
    'none' => ['secondary', 'cert.state_none'],
    'valid' => ['success', 'cert.state_valid'],
    'expiring' => ['warning', 'cert.state_expiring'],
    'expired' => ['danger', 'cert.state_expired'],
];
[$tone, $label] = $badge[$cert['state']] ?? $badge['none'];

$jobBadge = [
    CertManager::JOB_PENDING => ['secondary', 'settings.job_pending'],
    CertManager::JOB_RUNNING => ['info', 'settings.job_running'],
    CertManager::JOB_DONE => ['success', 'settings.job_done'],
    CertManager::JOB_FAILED => ['danger', 'settings.job_failed'],
];

$ready = $documentRootExists && $rootAllowed;
$managed = (bool) $website['vhost_managed'];
$dnsReady ??= false;
$actionBase ??= '/websites/' . $id . '/ssl';
// Hochladen geht nur auf dem Server mit dem Panel
$lokal = $actionBase === '/websites/' . $id . '/ssl';
$eigenes = ($cert['source'] ?? '') === 'custom';
$istWildcard = in_array('*.' . (string) $website['domain'], $cert['domains'], true);
$https = (bool) $website['ssl_enabled'];
$aktivierbar = $managed && $covers && in_array($cert['state'], ['valid', 'expiring'], true) && !$https;
$autoVerfuegbar = $lokal && $managed && !$eigenes && AutoCertificate::isEnabled();
$auto = $autoVerfuegbar && (int) ($website['auto_ssl'] ?? 0) === 1;
?>
<div class="card mb-3"<?= $busy ? ' data-sv-poll="5"' : '' ?>>
    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span class="d-flex align-items-center gap-2">
            <?= icon('ssl', 'text-secondary') ?>
            <span class="fw-medium"><?= e(t($eigenes ? 'cert_own.certificate' : 'cert.title')) ?></span>
            <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
            <?php if ($managed): ?>
                <span class="badge text-bg-<?= $https ? 'success' : 'warning' ?>"><?= e(t($https ? 'cert.https_on' : 'cert.https_off')) ?></span>
            <?php endif; ?>
            <?php if ($istWildcard): ?>
                <span class="badge text-bg-info"><?= e(t('cert.wildcard_badge')) ?></span>
            <?php endif; ?>
            <?php if ($eigenes): ?>
                <span class="badge text-bg-info"><?= e(t('cert_own.badge')) ?></span>
            <?php endif; ?>
        </span>
        <?php if ($busy): ?>
            <span class="small text-secondary"><?= e(t('settings.auto_refresh')) ?></span>
        <?php endif; ?>
    </div>

    <div class="card-body">
        <?php if ($aktivierbar): ?>
            <div class="alert alert-warning d-flex flex-wrap align-items-start justify-content-between gap-3" role="alert">
                <div class="d-flex align-items-start gap-2">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div>
                        <div class="fw-semibold mb-1"><?= e(t('cert.https_pending_title')) ?></div>
                        <div class="small"><?= e(t('cert.https_pending_hint')) ?></div>
                        <?php if ($auto && $website['status'] === 'active'): ?>
                            <div class="small mt-1"><?= e(t('cert.https_pending_auto')) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
                <form method="post" action="<?= e($actionBase) ?>/activate">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-success d-inline-flex align-items-center gap-2" <?= $busy ? 'disabled' : '' ?>>
                        <?= icon('check') ?><span><?= e(t('cert.activate')) ?></span>
                    </button>
                </form>
            </div>
        <?php endif; ?>
        <?php if ($autoVerfuegbar): ?>
            <?php $stand = $auto ? AutoCertificate::describe((string) ($website['auto_ssl_note'] ?? '')) : ''; ?>
            <form method="post" action="<?= e($actionBase) ?>/auto" class="d-flex flex-wrap align-items-start justify-content-between gap-2 border-bottom pb-3 mb-3">
                <?= csrf_field() ?>
                <input type="hidden" name="auto" value="<?= $auto ? '' : '1' ?>">
                <div class="min-w-0">
                    <div class="fw-medium"><?= e(t($auto ? 'autossl.title_on' : 'autossl.title_off')) ?></div>
                    <div class="small text-secondary"><?= e($stand !== '' ? $stand : t($auto ? 'autossl.hint' : 'autossl.hint_off')) ?></div>
                    <?php if ($stand !== '' && (int) $website['auto_ssl_next'] > time()): ?>
                        <div class="small text-secondary"><?= e(t('autossl.next', ['time' => date('d.m.Y H:i', (int) $website['auto_ssl_next'])])) ?></div>
                    <?php endif; ?>
                </div>
                <button class="btn btn-sm <?= $auto ? 'sv-chip' : 'btn-primary' ?>"><?= e(t($auto ? 'autossl.turn_off' : 'autossl.turn_on')) ?></button>
            </form>
        <?php endif; ?>
        <?php if ($cert['state'] === 'none'): ?>
            <p class="text-secondary"><?= e(t('cert.none_hint')) ?></p>
        <?php else: ?>
            <dl class="sv-kv mb-3">
                <dt><?= e(t('cert.valid_until')) ?></dt>
                <dd>
                    <?= e(date('d.m.Y H:i', (int) strtotime((string) $cert['expires_at']))) ?>
                    <?php if ($cert['days_left'] !== null): ?>
                        <span class="text-secondary">
                            (<?= $cert['days_left'] >= 0
                                ? e(t('cert.days_left', ['days' => (int) $cert['days_left']]))
                                : e(t('cert.days_ago', ['days' => abs((int) $cert['days_left'])])) ?>)
                        </span>
                    <?php endif; ?>
                </dd>
                <dt><?= e(t('cert.covers')) ?></dt>
                <dd class="sv-mono"><?= e(implode(', ', $cert['domains'])) ?></dd>
                <?php if ($cert['issuer'] !== null && $cert['issuer'] !== ''): ?>
                    <dt><?= e(t('cert.issuer')) ?></dt>
                    <dd><?= e($cert['issuer']) ?></dd>
                <?php endif; ?>
            </dl>

            <?php if (!$covers): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div>
                        <?= e(t('cert.incomplete')) ?>
                        <code class="sv-mono d-block mt-1"><?= e(implode(' ', $needed)) ?></code>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($eigenes): ?>
            <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span><?= e(t('cert_own.active')) ?></span>
                <form method="post" action="<?= e($actionBase) ?>/remove-own" data-sv-confirm="<?= e(t('cert_own.remove_confirm')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm btn-outline-danger"><?= e(t('cert_own.remove')) ?></button>
                </form>
            </div>
        <?php endif; ?>

        <?php if (!$managed || (!$eigenes && (!$ready || !$vhostReady))): ?>
            <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                <?= icon('info', 'mt-1 flex-shrink-0') ?>
                <div>
                    <div class="fw-medium mb-1"><?= e(t('cert.prereq_title')) ?></div>
                    <?php if (!$documentRootExists): ?><p class="small mb-1"><?= e(t('cert.prereq_docroot')) ?></p><?php endif; ?>
                    <?php if ($documentRootExists && !$rootAllowed): ?><p class="small mb-1"><?= e(t('cert.check_root')) ?></p><?php endif; ?>
                    <?php if (!$managed): ?>
                        <p class="small mb-2"><?= e(t('cert.external_vhost')) ?></p>
                        <?php if (empty($website['hosting_key'])): ?>
                            <form method="post" action="/websites/<?= $id ?>/vhost/manage" class="d-flex flex-wrap align-items-center gap-2"
                                  data-sv-confirm="<?= e(t('vhost.manage_confirm')) ?>">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm btn-primary"><?= e(t('vhost.manage_button')) ?></button>
                                <span class="small"><?= e(t('vhost.manage_hint')) ?></span>
                            </form>
                        <?php endif; ?>
                    <?php elseif (!$vhostReady): ?>
                        <p class="small mb-0"><?= e(t('cert.prereq_vhost')) ?></p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!$eigenes): ?>
        <div class="d-flex flex-wrap gap-2 mb-3">
            <form method="post" action="<?= e($actionBase) ?>/check">
                <?= csrf_field() ?>
                <button class="btn sv-chip" <?= $ready && !$busy ? '' : 'disabled' ?>><?= e(t('cert.check')) ?></button>
            </form>
            <?php if ($managed && !(bool) $website['ssl_enabled'] && $website['status'] === 'active'): ?>
                <form method="post" action="<?= e($actionBase) ?>/prepare">
                    <?= csrf_field() ?>
                    <button class="btn sv-chip" <?= $busy ? 'disabled' : '' ?>><?= e(t('cert.prepare')) ?></button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($httpChecks !== []): ?>
            <ul class="list-group mb-3" aria-label="<?= e(t('cert.check')) ?>">
                <?php foreach ($httpChecks as $check): ?>
                    <?php
                    $ziel = (string) ($check['location'] ?? '');
                    $grund = (string) ($check['reason'] ?? '');
                    $message = match ($check['status']) {
                        'ok' => t('cert.check_ok'), 'dns' => t('cert.check_dns'), 'private' => t('cert.check_private'),
                        'ok_redirect' => t('cert.check_ok_redirect', ['url' => $ziel]),
                        // Ältere Ergebnisse in der Sitzung haben noch kein Ziel
                        'redirect' => $ziel === '' ? t('cert.check_redirect') : t('cert.check_redirect_to', [
                            'url' => $ziel,
                            'reason' => t('cert.check_reason_' . (in_array($grund, ['target', 'dns', 'loop', 'connection', 'http', 'content'], true) ? $grund : 'content'),
                                ['code' => (int) $check['code']]),
                        ]),
                        'http' => t('cert.check_http', ['code' => $check['code']]),
                        'content' => t('cert.check_content'), 'timeout' => t('cert.check_timeout'),
                        default => t('cert.check_connection'),
                    };
                    $gut = in_array($check['status'], ['ok', 'ok_redirect'], true);
                    ?>
                    <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                        <code><?= e($check['host'] . ($check['address'] === '' ? '' : ' · ' . $check['address'])) ?></code>
                        <span class="<?= $gut ? 'text-success-emphasis' : 'text-warning-emphasis' ?> text-break"><?= e($message) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if (in_array('redirect', array_column($httpChecks, 'status'), true)): ?>
                <div class="alert alert-secondary small">
                    <?= e(t('cert.check_redirect_hint')) ?>
                    <pre class="sv-mono small mb-0 mt-2">location ^~ /.well-known/acme-challenge/ {
    root <?= e((string) ($website['document_root'] ?? '')) ?>;
    try_files $uri =404;
}</pre>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <form method="post" action="<?= e($actionBase) ?>/request" class="d-flex flex-wrap gap-2 align-items-end mb-3">
                <?= csrf_field() ?>
                <div>
                    <label class="form-label" for="cert-email"><?= e(t('cert.email')) ?></label>
                    <input class="form-control" id="cert-email" type="email" name="email" maxlength="254"
                           value="<?= e((string) (Auth::user()['email'] ?? '')) ?>" <?= $busy || !$ready ? 'disabled' : '' ?>>
                </div>
                <button type="submit" class="btn btn-primary d-inline-flex align-items-center gap-2"
                        <?= $busy || !$ready ? 'disabled' : '' ?>>
                    <?= icon('ssl') ?>
                    <span><?= e($cert['state'] === 'none' ? t('cert.request') : t('cert.reissue')) ?></span>
                </button>
        </form>

        <?php if ($dnsReady): ?>
            <form method="post" action="<?= e($actionBase) ?>/wildcard" class="border rounded p-3 mb-3">
                <?= csrf_field() ?>
                <div class="fw-medium mb-1"><?= e(t('cert.wildcard_title', ['domain' => (string) $website['domain']])) ?></div>
                <p class="small text-secondary mb-2"><?= e(t('cert.wildcard_hint')) ?></p>
                <input type="hidden" name="email" value="<?= e((string) (Auth::user()['email'] ?? '')) ?>">
                <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2" <?= $busy ? 'disabled' : '' ?>>
                    <?= icon('ssl') ?><span><?= e($istWildcard ? t('cert.wildcard_reissue') : t('cert.wildcard_request')) ?></span>
                </button>
            </form>
        <?php endif; ?>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2">
            <?php if ($cert['state'] !== 'none' && !$eigenes): ?>
                <form method="post" action="<?= e($actionBase) ?>/renew">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn sv-chip d-inline-flex align-items-center gap-2"
                            <?= $busy ? 'disabled' : '' ?>>
                        <?= icon('clock') ?><span><?= e(t('cert.renew_now')) ?></span>
                    </button>
                </form>
            <?php endif; ?>

        </div>

        <?php if ((bool) $website['ssl_enabled'] && $covers && in_array($cert['state'], ['valid', 'expiring'], true)): ?>
            <p class="small text-success mt-3 mb-0 d-inline-flex align-items-center gap-1">
                <?= icon('ok') ?><?= e(t('cert.https_live')) ?>
            </p>
        <?php endif; ?>

        <p class="small text-secondary mt-3 mb-0 d-inline-flex align-items-start gap-1">
            <?= icon('info', 'mt-1 flex-shrink-0') ?>
            <span><?= e(t($eigenes ? 'cert_own.no_autorenew' : 'cert.autorenew_hint')) ?></span>
        </p>
    </div>
</div>

<?php if ($lokal): ?>
<details class="card mb-3">
    <summary class="card-header bg-transparent fw-medium"><?= e(t($eigenes ? 'cert_own.replace' : 'cert_own.title')) ?></summary>
    <form method="post" action="<?= e($actionBase) ?>/upload" enctype="multipart/form-data" class="card-body" autocomplete="off">
        <?= csrf_field() ?>
        <p class="small text-secondary"><?= e(t('cert_own.intro')) ?></p>
        <?php foreach (['certificate' => 'cert_own.certificate', 'chain' => 'cert_own.chain', 'private_key' => 'cert_own.private_key'] as $feld => $titel): ?>
            <label class="form-label small" for="sv-own-<?= $feld ?>"><?= e(t($titel)) ?></label>
            <textarea class="form-control form-control-sm sv-mono mb-1" id="sv-own-<?= $feld ?>" name="<?= $feld ?>" rows="3" spellcheck="false"
                      placeholder="-----BEGIN <?= $feld === 'private_key' ? 'PRIVATE KEY' : 'CERTIFICATE' ?>-----"></textarea>
            <input type="file" class="form-control form-control-sm mb-3" name="<?= $feld ?>_file" accept=".pem,.crt,.cer,.key,.txt" aria-label="<?= e(t($titel) . ' – ' . t('cert_own.file')) ?>">
        <?php endforeach; ?>
        <button type="submit" class="btn btn-primary btn-sm" <?= $busy ? 'disabled' : '' ?>><?= e(t('cert_own.upload')) ?></button>
    </form>
</details>
<?php endif; ?>

<?php if ($jobs !== []): ?>
<div class="card">
    <div class="card-header bg-transparent fw-medium"><?= e(t('settings.jobs')) ?></div>
    <div class="list-group list-group-flush">
        <?php foreach ($jobs as $job): ?>
            <?php [$jTone, $jLabel] = $jobBadge[$job['status']] ?? $jobBadge[CertManager::JOB_PENDING]; ?>
            <div class="list-group-item">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span class="badge text-bg-<?= e($jTone) ?>"><?= e(t($jLabel)) ?></span>
                    <span class="fw-medium"><?= e(t('cert.action_' . (string) $job['action'])) ?></span>
                    <span class="small text-secondary ms-auto"><?= e((string) ($job['created_at'] ?? '')) ?></span>
                    <?php if (($job['log'] ?? '') !== ''): ?>
                        <a class="small text-decoration-none" data-bs-toggle="collapse"
                           href="#sv-cert-<?= e((string) $job['id']) ?>" role="button"><?= e(t('settings.show_log')) ?></a>
                    <?php endif; ?>
                </div>
                <?php if (($job['log'] ?? '') !== ''): ?>
                    <div class="collapse mt-2" id="sv-cert-<?= e((string) $job['id']) ?>">
                        <pre class="sv-output mb-0"><?= e((string) $job['log']) ?></pre>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
