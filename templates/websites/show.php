<?php
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Input;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\SyncStatus;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteCopy;
use Sernuvio\Core\WebsiteSecurity;

$id = (int) $website['id'];
$isAdmin = Auth::isAdmin();
// Zuschaltbare Funktionen, zwei Stufen. $darf beantwortet, wer den Reiter
// überhaupt zu sehen bekommt; $nurLesen, ob die Formulare darin wirken. Für
// die Funktionen in FeatureAccess::OPERABLE wirken sie auch beim Kunden —
// jede von ihnen hat eine schreibende Strecke, die ihre Eingaben auf diese
// eine Webseite begrenzt. Für alle anderen bleibt der Inhalt abgeschaltet
// und der Hinweis darüber stehen.
$darf = static fn (string $feature): bool => FeatureAccess::onWebsite($website, $feature);
$nurLesen = static fn (string $feature): bool => !FeatureAccess::canOperate($website, $feature);
$hosted ??= null;
$routing ??= null;
$hostedOnly ??= false;
$url = '/websites/' . $id;
$selectedTab = $hosted['tab'] ?? Input::query('tab');
$filesActive = $hosted !== null && $selectedTab === 'files';
$hostedDbActive = $hosted !== null && $selectedTab === 'databases';
$cmsJob = $hosted['cmsJob'] ?? $cmsJob ?? null;
$composerReady ??= false;
$composerInfo ??= [];
$composerReason ??= null;
$pythonReady ??= false;
$pythonInfo ??= [];
$pythonReason ??= null;
if ($hostedOnly) {
    $credentials = $databases = $managedSqlite = [];
    $sqliteAvailable = $mysqlEnabled = $sslEnabled = $gitEnabled = $cronEnabled = $logsEnabled = $backupsEnabled = false;
    $sqliteDatabase = $cert = $usage = $backups = $cron = $git = $protected = $screenshot = $routing = null;
    $webserver = $effectivePhp = '';
}
$localTools = $isAdmin && !$hostedOnly;
$syncUrl = $url . '?tab=sync#website-sync';
$credentialCount = count($credentials);
$managed = (bool) $website['vhost_managed'];
$dbEnabled = $mysqlEnabled || $sqliteAvailable || $sqliteDatabase !== null || $managedSqlite !== [];
$tabs = $hostedOnly ? [] : [
    'sync' => $isAdmin || $darf('mirror'),
    'settings' => $localTools,
    'databases' => $hosted === null && $isAdmin && $dbEnabled,
    'ssl' => ($isAdmin || $darf('tls')) && $sslEnabled && $cert !== null,
    'access' => true,
    'cron' => $cronEnabled && $cron !== null,
    'usage' => $usage !== null,
    'backups' => ($isAdmin || $darf('backups')) && $backupsEnabled && $backups !== null,
    'git' => ($isAdmin || $darf('git')) && $gitEnabled && $git !== null,
    'protected' => $protected !== null,
    // Eigener Reiter: für Administratoren mit Version und Pool, für Kunden mit freigeschalteten Einstellungen
    'php' => $localTools || (!$isAdmin && $darf('php') && $phpSettings !== null),
    'webserver' => $localTools,
    'security' => true,
];
$security ??= [];
$securityUrgent = WebsiteSecurity::urgent($security);
$active = static fn(string $tab): bool => $selectedTab === $tab && ($tabs[$tab] ?? false);
$syncActive = $active('sync');
$settingsActive = $active('settings');
$dbActive = $active('databases');
$sslActive = $active('ssl');
$accessActive = $active('access');
$manageActive = !$filesActive && !$hostedDbActive && !$active($selectedTab);
$isolated = SiteIsolation::enabled($website);
$dbCount = count($databases) + count($managedSqlite) + ($sqliteDatabase !== null ? 1 : 0);

$statusBadge = [
    VhostManager::STATUS_CURRENT => ['success', 'vhost.state_current'],
    VhostManager::STATUS_OUTDATED => ['warning', 'vhost.state_outdated'],
    VhostManager::STATUS_MISSING => ['secondary', 'vhost.state_missing'],
];

$fileCount = isset($usage['usage']['measured_at']) ? (int) $usage['usage']['disk_files'] : null;
$copyAvailable = $isAdmin && (new WebsiteCopy())->available($website);
$latestBackup = $backups['list'][0]['created_at'] ?? null;
$expiry = $cert['status']['expires_at'] ?? null;
$enabledTasks = count(array_filter($cron['tasks'] ?? [], static fn (array $task): bool => (bool) $task['enabled']));
$groups = [
    ['title' => t('website.group_files'), 'icon' => 'files', 'tiles' => [
        'access' => ['icon' => 'ftp', 'title' => t('tile.connection_info'), 'tab' => 'access',
            'note' => t('tile.credential_count', ['count' => $credentialCount])],
        'files' => ['icon' => 'files', 'title' => t('tile.file_manager'),
            'url' => $hosted !== null ? $url . '?tab=files' : ($documentRootExists ? $url . '/files' : null),
            'note' => $fileCount === null ? t('tile.file_manager_note') : t('tile.file_count', ['count' => $fileCount]),
            'reason' => t('website.document_root_missing')],
        'databases' => ['icon' => 'database', 'title' => t('tile.databases'), 'tab' => 'databases',
            'url' => $hosted === null ? null : $url . '?tab=databases',
            'note' => $dbEnabled || $hosted !== null
                ? t('tile.databases_summary', ['count' => $hosted['databaseCount'] ?? $dbCount]) : t('tile.databases_off'),
            'reason' => t($isAdmin ? 'tile.databases_off' : 'tile.admin_only')],
        'usage' => ['icon' => 'activity', 'title' => t('tile.usage'), 'tab' => 'usage',
            'note' => $usage === null ? t('tile.usage_off')
                : t('tile.usage_summary', ['disk' => bytes_text((int) $usage['usage']['disk']),
                    'traffic' => bytes_text((int) $usage['usage']['traffic'])])],
        'backups' => ['icon' => 'disk', 'title' => t('tile.backups'), 'tab' => 'backups',
            'note' => $backups === null ? t('tile.backups_off')
                : ($latestBackup === null ? t('tile.backups_free')
                    : t('tile.backups_summary', ['count' => count($backups['list']), 'date' => $latestBackup])),
            'reason' => !$isAdmin && !$darf('backups') ? t('tile.package_access') : null],
        'copy' => ['icon' => 'copy', 'title' => t('tile.site_copy'), 'url' => $copyAvailable ? $url . '/copy' : null,
            'note' => t('tile.copy_note'), 'reason' => t($isAdmin ? 'website_copy.unavailable' : 'tile.admin_only')],
    ]],
    ['title' => t('website.group_dev'), 'icon' => 'php', 'tiles' => [
        'php' => ['icon' => 'php', 'title' => t('tile.php'), 'tab' => 'php',
            'note' => $website['php_version'] !== '' ? t('tile.php_version', ['version' => $website['php_version']])
                : ($effectivePhp !== '' ? t('tile.php_effective', ['version' => $effectivePhp]) : t('tile.php_unset')),
            'reason' => $isAdmin || $darf('php') ? t('tile.feature_unavailable') : t('tile.package_access')],
        'webserver' => ['icon' => 'stack', 'title' => t('tile.vhost'), 'tab' => 'webserver',
            'note' => $managed ? t('vhost.managed_short', ['server' => $webserver]) : t('vhost.unmanaged_short'),
            'reason' => $isAdmin ? null : t('tile.admin_only')],
        'logs' => ['icon' => 'logs', 'title' => t('tile.logs'), 'url' => $logsEnabled ? $url . '/logs' : null,
            'note' => $logsEnabled ? t('tile.logs_note') : t('tile.logs_off')],
        'cron' => ['icon' => 'cron', 'title' => t('tile.cron'), 'tab' => 'cron',
            'note' => $cron === null ? t('tile.cron_off') : ($cron['tasks'] === [] ? t('tile.cron_free')
                : t('tile.cron_summary', ['count' => count($cron['tasks']), 'enabled' => $enabledTasks]))],
        'git' => ['icon' => 'git', 'title' => t('tile.git'), 'tab' => 'git',
            'note' => $git === null ? t('tile.git_off') : ($git['repository'] === null ? t('tile.git_free')
                : t('tile.git_connected', ['branch' => $git['repository']['branch']])),
            'detail' => isset($git['behind']) && $git['behind'] > 0 ? t('tile.git_behind', ['count' => $git['behind']]) : null,
            'reason' => !$isAdmin && !$darf('git') ? t('tile.package_access') : null],
        'composer' => ['icon' => 'composer', 'title' => t('tile.composer'),
            'url' => $composerReady ? $url . '/composer' : null,
            'note' => !$composerReady ? t('tile.composer_off') : (($composerInfo['has_json'] ?? false)
                ? t('tile.composer_packages', ['count' => count((array) ($composerInfo['packages'] ?? []))])
                : t($hostedOnly ? 'tile.composer_remote' : 'tile.composer_free')),
            'reason' => !$isAdmin && !$darf('composer') ? t('tile.package_access')
                : ($composerReason ?? t('tile.composer_unavailable'))],
        'python' => ['icon' => 'python', 'title' => t('tile.python'),
            'url' => $pythonReady ? $url . '/python' : null,
            'note' => !$pythonReady ? t('tile.python_off') : (($pythonInfo['has_requirements'] ?? false)
                ? t('tile.python_packages', ['count' => count((array) ($pythonInfo['packages'] ?? []))])
                : t($hostedOnly ? 'tile.python_remote' : 'tile.python_free')),
            'reason' => !$isAdmin && !$darf('python') ? t('tile.package_access')
                : ($pythonReason ?? t('tile.python_unavailable'))],
    ]],
    ['title' => t('website.group_security'), 'icon' => 'security', 'tiles' => [
        'ssl' => ['icon' => 'ssl', 'title' => t('tile.ssl'), 'tab' => 'ssl',
            'note' => $cert !== null ? t('cert.state_' . $cert['status']['state'])
                : t($website['ssl_enabled'] ? 'tile.ssl_on' : 'tile.ssl_off'),
            'detail' => $expiry === null ? null : t('tile.ssl_expiry', ['date' => substr($expiry, 0, 10)]),
            'reason' => !$isAdmin && !$darf('tls') ? t('tile.package_access') : t('tile.ssl_unavailable')],
        'protected' => ['icon' => 'protected', 'title' => t('tile.protected_dirs'), 'tab' => 'protected',
            'note' => $protected === null ? t('tile.protected_off') : ($protected['dirs'] === []
                ? t('tile.protected_free') : t('tile.protected_count', ['count' => count($protected['dirs'])])),
            'reason' => !$isAdmin && !$darf('protection') ? t('tile.package_access') : null],
    ]],
];
$feature = Input::query('feature');
$featureInfo = null;
foreach ($groups as &$group) {
    foreach ($group['tiles'] as $key => &$tile) {
        $tab = $tile['tab'] ?? '';
        $destination = $tile['url'] ?? (($tabs[$tab] ?? false) ? $url . '?tab=' . $tab . '#sv-' . $tab : null);
        $tile['unavailable'] = $destination === null;
        $tile['href'] = $destination ?? $url . '?feature=' . $key . '#sv-feature-info';
        if ($feature === $key && $tile['unavailable']) {
            $reason = $hostedOnly && !in_array($key, ['python', 'copy'], true)
                ? t($website['status'] === 'active' ? 'hosting.feature_remote' : 'hosting.feature_pending')
                : ($tile['reason'] ?? $tile['note']);
            $featureInfo = ['title' => $tile['title'], 'reason' => $reason];
        }
    }
    unset($tile);
}
unset($group);
?>
<div class="d-flex flex-wrap align-items-start justify-content-between gap-3 mb-4">
    <div class="d-flex align-items-start gap-3 min-w-0">
        <span class="sv-icon-box bg-primary-subtle text-primary"><?= icon('websites') ?></span>
        <div class="min-w-0">
            <h1 class="h3 mb-1 text-break"><?= e($website['name']) ?></h1>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <?php if ($hosted === null || ($website['status'] === 'active' && (bool) $website['ssl_enabled'])): ?>
                    <a class="text-decoration-none small" href="https://<?= e($website['domain']) ?>"
                       target="_blank" rel="noopener noreferrer">
                        <?= e($website['domain']) ?> <?= icon('external') ?>
                    </a>
                <?php else: ?>
                    <span class="small text-body-secondary"><?= e($website['domain']) ?></span>
                <?php endif; ?>
                <?php if ($hosted['pending'] ?? false): ?>
                    <span class="badge text-bg-warning"><?= e(t('hosting.status_pending')) ?></span>
                <?php elseif ((string) $website['status'] === 'suspended'): ?>
                    <span class="badge text-bg-warning"><?= e(t('website.status_suspended')) ?></span>
                <?php else: ?>
                    <span class="badge text-bg-success-subtle text-success-emphasis"><?= e(t('website.status_active')) ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($isAdmin || $hosted !== null): ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($localTools): ?>
                <a href="<?= e($syncUrl) ?>" class="btn sv-chip d-inline-flex align-items-center gap-2">
                    <?= icon('refresh') ?><span><?= e(t('website_sync.tab')) ?></span>
                </a>
            <?php endif; ?>
            <form method="post" action="<?= e($url . ($hosted === null ? '/delete' : '/hosting/delete')) ?>"
                  data-sv-confirm="<?= e(t($hosted === null ? 'websites.delete_confirm' : 'hosting.site_delete_confirm')) ?>">
                <?= csrf_field() ?>
                <button type="submit" class="btn btn-outline-danger d-inline-flex align-items-center gap-2">
                    <?= icon('delete') ?><span><?= e(t('common.delete')) ?></span>
                </button>
            </form>
        </div>
    <?php endif; ?>
</div>

<?php if ($featureInfo !== null): ?>
    <section class="alert alert-secondary" id="sv-feature-info" aria-labelledby="sv-feature-title">
        <h2 id="sv-feature-title" class="h6"><?= e($featureInfo['title']) ?></h2>
        <p class="mb-0"><?= e($featureInfo['reason']) ?></p>
    </section>
<?php endif; ?>

<?php if (!$hostedOnly && !$documentRootExists): ?>
    <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
        <?= icon('warn', 'mt-1 flex-shrink-0') ?>
        <div>
            <div><?= e(t('website.document_root_missing')) ?></div>
            <code class="sv-mono d-block mt-1"><?= e(SiteIsolation::displayRoot($website)) ?></code>
            <?php if ($isAdmin): ?>
                <div class="small text-secondary mt-1"><?= e(t('website.document_root_missing_hint')) ?></div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($cmsJob !== null): ?>
    <?= View::partial('websites/cms-status', ['job' => $cmsJob, 'website' => $website]) ?>
<?php endif; ?>

<?php if ($screenshot !== null): ?>
    <div class="card mb-4">
        <div class="card-body d-flex flex-wrap align-items-start gap-4">
            <div class="sv-shot-detail flex-shrink-0">
                <?= View::partial('partials/screenshot', [
                    'website' => $website,
                    'exists' => $screenshot['exists'],
                    'running' => $screenshot['running'],
                    'link' => false,
                ]) ?>
            </div>

            <div class="min-w-0 flex-grow-1">
                <div class="fw-medium d-flex align-items-center gap-2">
                    <?= icon('websites', 'text-secondary') ?><?= e(t('shot.title')) ?>
                </div>

                <p class="small text-secondary mt-1 mb-2">
                    <?php if ($screenshot['captured_at'] !== null): ?>
                        <?= e(t('shot.captured', ['time' => $screenshot['captured_at']])) ?>
                    <?php elseif ($screenshot['running']): ?>
                        <?= e(t('shot.running')) ?>
                    <?php else: ?>
                        <?= e(t('shot.none')) ?>
                    <?php endif; ?>
                    <?php if ($screenshot['url'] !== null): ?>
                        <span class="sv-mono d-block text-break"><?= e((string) $screenshot['url']) ?></span>
                    <?php endif; ?>
                </p>

                <?php if ($isAdmin): ?>
                    <form method="post" action="/websites/<?= (int) $website['id'] ?>/screenshot/path"
                          class="d-flex flex-wrap align-items-end gap-2 mb-1">
                        <?= csrf_field() ?>
                        <div class="flex-grow-1 min-w-0">
                            <label class="form-label small mb-1" for="svShotPath"><?= e(t('shot.path_label')) ?></label>
                            <input type="text" class="form-control form-control-sm sv-mono" id="svShotPath" name="path"
                                   value="<?= e((string) ($website['screenshot_path'] ?? '/')) ?>" maxlength="200"
                                   spellcheck="false" autocomplete="off">
                        </div>
                        <button type="submit" class="btn btn-sm sv-chip"><?= e(t('shot.path_save')) ?></button>
                    </form>
                    <div class="form-text small mb-2"><?= e(t('shot.path_hint')) ?></div>
                <?php endif; ?>

                <?php if (!$screenshot['available']): ?>
                    <div class="alert alert-warning py-2 px-3 small mb-2" role="alert">
                        <div class="fw-medium"><?= e(t('shot.no_browser')) ?></div>
                        <code class="sv-mono"><?= e((string) $screenshot['install_hint']) ?></code>
                    </div>
                <?php elseif ($screenshot['error'] !== null): ?>
                    <details class="small mb-2">
                        <summary class="text-danger-emphasis"><?= e(t('shot.failed')) ?></summary>
                        <pre class="sv-output mt-2 mb-0"><?= e((string) $screenshot['error']) ?></pre>
                    </details>
                <?php endif; ?>

                <form method="post" action="/websites/<?= $id ?>/screenshot/refresh">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-2"
                            <?= $screenshot['available'] && !$screenshot['running'] ? '' : 'disabled' ?>>
                        <?= icon('refresh') ?><span><?= e(t('shot.refresh')) ?></span>
                    </button>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($hosted !== null): ?>
    <?= View::partial('websites/hosted-placement', $hosted) ?>
<?php endif; ?>

<ul class="nav nav-tabs mb-3" role="tablist">
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $manageActive ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-manage"
                type="button" role="tab" aria-selected="<?= $manageActive ? 'true' : 'false' ?>"><?= e(t('website.tab_manage')) ?></button>
    </li>
    <?php if ($hosted !== null): ?>
        <li class="nav-item" role="presentation">
            <a class="nav-link<?= $filesActive ? ' active' : '' ?>" href="<?= e($url . '?tab=files') ?>" data-bs-target="#sv-hosted-files"
               <?= $filesActive ? 'aria-current="page"' : '' ?>><?= e(t('files.title')) ?></a>
        </li>
        <li class="nav-item" role="presentation">
            <a class="nav-link<?= $hostedDbActive ? ' active' : '' ?>" href="<?= e($url . '?tab=databases') ?>" data-bs-target="#sv-hosted-databases"
               <?= $hostedDbActive ? 'aria-current="page"' : '' ?>>
                <?= e(t('website.tab_databases')) ?>
                <span class="badge text-bg-light border ms-1"><?= $hosted['databaseCount'] ?></span>
            </a>
        </li>
    <?php endif; ?>
    <?php if (\Sernuvio\Core\Analytics::available() && (int) ($website['analytics_site_id'] ?? 0) > 0): ?>
        <li class="nav-item" role="presentation">
            <a class="nav-link" href="/websites/<?= (int) $website['id'] ?>/statistik" role="tab"><?= e(t('website.tab_analytics')) ?></a>
        </li>
    <?php endif; ?>
    <?php if ($hostedOnly): ?>
        <?php
        $lockedTabs = ['nav.credentials', 'website.tab_ssl', 'website.tab_settings'];
        if ($isAdmin) {
            $lockedTabs = [...$lockedTabs, 'website_sync.tab', 'website.tab_git', 'website.tab_backups',
                'website.tab_cron', 'website.tab_usage', 'website.tab_protected', 'website.tab_login_server', 'website.tab_webserver'];
        }
        ?>
        <?php foreach ($lockedTabs as $label): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link disabled" type="button" role="tab" disabled
                        title="<?= e(t($website['status'] === 'active' ? 'hosting.feature_remote' : 'hosting.feature_pending')) ?>">
                    <?= icon('protected') ?> <?= e(t($label)) ?>
                </button>
            </li>
        <?php endforeach; ?>
    <?php else: ?>
    <?php if ($isAdmin || $darf('mirror')): ?>
        <li class="nav-item" role="presentation">
            <a class="nav-link<?= $syncActive ? ' active' : '' ?>" href="<?= e($syncUrl) ?>"
               data-bs-toggle="tab" data-bs-target="#sv-sync" role="tab" aria-controls="sv-sync"
               aria-selected="<?= $syncActive ? 'true' : 'false' ?>">
                <?= e(t('website_sync.tab')) ?>
                <?php if (count($syncTargets) > 0): ?>
                    <span class="badge text-bg-secondary ms-1"><?= count($syncTargets) ?></span>
                <?php endif; ?>
            </a>
        </li>
    <?php endif; ?>
    <li class="nav-item" role="presentation">
        <button class="nav-link<?= $accessActive ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-access"
                type="button" role="tab" aria-selected="<?= $accessActive ? 'true' : 'false' ?>">
            <?= e(t('nav.credentials')) ?>
            <span class="badge text-bg-light border ms-1"><?= $credentialCount ?></span>
        </button>
    </li>
    <?php if ($cronEnabled && $cron !== null): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $active('cron') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-cron"
                    type="button" role="tab" aria-selected="<?= $active('cron') ? 'true' : 'false' ?>">
                <?= e(t('website.tab_cron')) ?>
                <?php if ($cron['tasks'] !== []): ?>
                    <span class="badge text-bg-secondary ms-1"><?= count($cron['tasks']) ?></span>
                <?php endif; ?>
            </button>
        </li>
    <?php endif; ?>
    <?php if ($usage !== null): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $active('usage') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-usage"
                    type="button" role="tab" aria-selected="<?= $active('usage') ? 'true' : 'false' ?>">
                <?= e(t('website.tab_usage')) ?>
                <?php if ($usage['exceeded'] !== []): ?>
                    <span class="badge text-bg-danger ms-1"><?= count($usage['exceeded']) ?></span>
                <?php endif; ?>
            </button>
        </li>
    <?php endif; ?>
    <?php if ($tabs['security'] ?? false): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $active('security') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-security"
                    type="button" role="tab" aria-selected="<?= $active('security') ? 'true' : 'false' ?>">
                <?= e(t('website.tab_security')) ?>
                <?php if ($securityUrgent > 0): ?>
                    <span class="badge text-bg-warning ms-1"><?= $securityUrgent ?></span>
                <?php endif; ?>
            </button>
        </li>
    <?php endif; ?>
    <?php if ($isAdmin || $darf('backups') || $darf('tls') || $darf('git')
        || $darf('protection') || $darf('login_server') || $darf('php')): ?>
        <?php if ($isAdmin && $dbEnabled && $hosted === null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $dbActive ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-databases"
                        type="button" role="tab" aria-selected="<?= $dbActive ? 'true' : 'false' ?>">
                    <?= e(t('website.tab_databases')) ?>
                    <span class="badge text-bg-light border ms-1"><?= $dbCount ?></span>
                </button>
            </li>
        <?php endif; ?>
        <?php if (($isAdmin || $darf('backups')) && $backupsEnabled && $backups !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $active('backups') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-backups"
                    type="button" role="tab" aria-selected="<?= $active('backups') ? 'true' : 'false' ?>">
                    <?= e(t('website.tab_backups')) ?>
                    <?php if ($backups['list'] !== []): ?>
                        <span class="badge text-bg-light border ms-1"><?= count($backups['list']) ?></span>
                    <?php endif; ?>
                </button>
            </li>
        <?php endif; ?>
        <?php if (($isAdmin || $darf('tls')) && $sslEnabled): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $sslActive ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-ssl"
                        type="button" role="tab" aria-selected="<?= $sslActive ? 'true' : 'false' ?>">
                    <?= e(t('website.tab_ssl')) ?>
                    <?php if ($cert !== null && $cert['status']['state'] === 'expiring'): ?>
                        <span class="badge text-bg-warning ms-1"><?= (int) $cert['status']['days_left'] ?></span>
                    <?php endif; ?>
                </button>
            </li>
        <?php endif; ?>
        <?php if (($isAdmin || $darf('git')) && $gitEnabled && $git !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $active('git') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-git"
                    type="button" role="tab" aria-selected="<?= $active('git') ? 'true' : 'false' ?>">
                    <?= e(t('website.tab_git')) ?>
                    <?php if ($git['behind'] !== null && $git['behind'] > 0): ?>
                        <span class="badge text-bg-warning ms-1"><?= (int) $git['behind'] ?></span>
                    <?php endif; ?>
                </button>
            </li>
        <?php endif; ?>
        <?php if (($isAdmin || $darf('protection')) && $protected !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $active('protected') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-protected"
                    type="button" role="tab" aria-selected="<?= $active('protected') ? 'true' : 'false' ?>">
                    <?= e(t('website.tab_protected')) ?>
                    <?php if ($protected['dirs'] !== []): ?>
                        <span class="badge text-bg-light border ms-1"><?= count($protected['dirs']) ?></span>
                    <?php endif; ?>
                </button>
            </li>
        <?php endif; ?>
        <?php if (($isAdmin || $darf('login_server')) && $loginServer !== null): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#sv-login"
                        type="button" role="tab" aria-selected="false">
                    <?= e(t('website.tab_login_server')) ?>
                    <?php if ($loginServer['client'] !== null && (int) $loginServer['client']['enabled'] === 1): ?>
                        <span class="badge text-bg-success ms-1"><?= e(t('login_server.on')) ?></span>
                    <?php endif; ?>
                </button>
            </li>
        <?php endif; ?>
        <?php if ($tabs['php'] ?? false): ?>
            <li class="nav-item" role="presentation">
                <button class="nav-link<?= $active('php') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-php"
                    type="button" role="tab" aria-selected="<?= $active('php') ? 'true' : 'false' ?>"><?= e(t('website.tab_php')) ?></button>
            </li>
        <?php endif; ?>
        <?php
        /**
         * Das Terminal ist ein Verweis, keine Lasche: die Seite bringt
         * xterm.js mit, knapp 300 KB, und die gehören nicht in jede
         * Webseitenansicht. Steht ausserhalb des Administratorenblocks —
         * freigeschaltete Kunden sollen ihn sehen.
         */
        ?>
        <?php if ($composerReady): ?>
            <li class="nav-item" role="presentation">
                <a class="nav-link" href="/websites/<?= (int) $website['id'] ?>/composer" role="tab">
                    <?= e(t('website.tab_composer')) ?>
                </a>
            </li>
        <?php endif; ?>
        <?php if (\Sernuvio\Core\Terminal::available() && \Sernuvio\Core\Terminal::allowedOnWebsite($website)): ?>
            <li class="nav-item" role="presentation">
                <a class="nav-link" href="/websites/<?= (int) $website['id'] ?>/terminal" role="tab">
                    <?= e(t('website.tab_terminal')) ?>
                </a>
            </li>
        <?php endif; ?>
        <?php if ($isAdmin): ?>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $active('webserver') ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-webserver"
                    type="button" role="tab" aria-selected="<?= $active('webserver') ? 'true' : 'false' ?>"><?= e(t('website.tab_webserver')) ?></button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link<?= $settingsActive ? ' active' : '' ?>" data-bs-toggle="tab" data-bs-target="#sv-settings"
                    type="button" role="tab" aria-selected="<?= $settingsActive ? 'true' : 'false' ?>"><?= e(t('website.tab_settings')) ?></button>
        </li>
        <?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</ul>

<div class="tab-content">
    <?php if ($filesActive): ?>
        <div class="tab-pane show active" id="sv-hosted-files">
            <?= View::partial('websites/hosted-files', $hosted) ?>
        </div>
    <?php elseif ($hostedDbActive): ?>
        <div class="tab-pane show active" id="sv-hosted-databases">
            <?= View::partial('databases/hosted', $hosted) ?>
            <?php if ($localTools && $databases !== []): ?>
                <details class="mt-3">
                    <summary><?= e(t('hosting.database_advanced')) ?></summary>
                    <?= View::partial('databases/panel', [
                        'websiteId' => $id, 'databases' => $databases, 'sqliteRegistered' => $sqliteDatabase,
                        'sqliteManaged' => [], 'sqliteAvailable' => false, 'sqliteLocalAllowed' => false,
                        'mysqlEnabled' => false, 'mysqlError' => null, 'prefix' => $dbPrefix,
                        'userHost' => $dbUserHost,
                    ]) ?>
                </details>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <!-- Verwaltung -->
    <div class="tab-pane fade<?= $manageActive ? ' show active' : '' ?>" id="sv-manage" role="tabpanel">
        <div class="card mb-3">
            <div class="card-body">
                <dl class="sv-kv">
                    <?php if ($website['document_root'] !== '' && !$hostedOnly): ?>
                        <dt><?= e(t('websites.document_root')) ?></dt>
                        <dd class="sv-mono">
                            <?= e(SiteIsolation::displayRoot($website)) ?>
                            <?php if (SiteIsolation::pathIsChrooted($website)): ?>
                                <span class="d-block small text-secondary"><?= e(t('website.path_in_session')) ?></span>
                            <?php endif; ?>
                        </dd>
                    <?php endif; ?>
                    <?php if ((string) $website['aliases'] !== ''): ?>
                        <dt><?= e(t('website.aliases')) ?></dt>
                        <dd class="sv-mono"><?= e($website['aliases']) ?></dd>
                    <?php endif; ?>
                    <dt><?= e(t('website.php_version')) ?></dt>
                    <dd>
                        <?php if ((string) $website['php_version'] !== ''): ?>
                            <?= e((string) $website['php_version']) ?>
                        <?php elseif ($effectivePhp !== ''): ?>
                            <span class="text-secondary"><?= e(t('website.php_effective', ['version' => $effectivePhp])) ?></span>
                        <?php else: ?>
                            <span class="text-secondary"><?= e(t('common.not_set')) ?></span>
                        <?php endif; ?>
                    </dd>
                    <dt><?= e(t('website.ssl')) ?></dt>
                    <dd><?= (bool) $website['ssl_enabled'] ? e(t('tile.ssl_on')) : '<span class="text-secondary">' . e(t('tile.ssl_off')) . '</span>' ?></dd>
                    <dt><?= e(t('common.created_at')) ?></dt>
                    <dd><?= e($website['created_at']) ?></dd>
                </dl>
            </div>
        </div>

        <?php if ($hostedOnly): ?>
            <p class="small text-body-secondary"><?= e(t($website['status'] === 'active' ? 'hosting.feature_remote' : 'hosting.feature_pending')) ?></p>
        <?php endif; ?>
        <?php foreach ($groups as $group): ?>
            <div class="card mb-3">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon($group['icon'], 'text-secondary') ?>
                    <span class="fw-medium"><?= e($group['title']) ?></span>
                </div>
                <div class="card-body">
                    <div class="row g-2">
                        <?php foreach ($group['tiles'] as $tile): ?>
                            <div class="col-12 col-sm-6 col-xl-4">
                                <a class="sv-tile" href="<?= e($tile['href']) ?>">
                                    <span class="<?= $tile['unavailable'] ? 'text-secondary' : 'text-primary' ?> flex-shrink-0 mt-1">
                                        <?= icon($tile['icon']) ?>
                                    </span>
                                    <span class="min-w-0 flex-grow-1">
                                        <span class="sv-tile-title"><?= e($tile['title']) ?></span>
                                        <span class="sv-tile-note"><?= e($tile['note']) ?></span>
                                        <?php if (isset($tile['detail'])): ?>
                                            <span class="sv-tile-note"><?= e($tile['detail']) ?></span>
                                        <?php endif; ?>
                                    </span>
                                    <span class="text-secondary align-self-center">
                                        <?= icon($tile['unavailable'] ? 'info' : 'chevron') ?>
                                    </span>
                                </a>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if (!$hostedOnly): ?>
    <!-- Zugänge -->
    <div class="tab-pane fade<?= $accessActive ? ' show active' : '' ?>" id="sv-access" role="tabpanel">
        <?php if ($isAdmin): ?>
            <?= View::partial('websites/isolation', ['website' => $website]) ?>
        <?php endif; ?>
        <?= View::partial('credentials/table', [
            'credentials' => $credentials,
            'showWebsite' => false,
            'returnTo' => 'website',
            'isAdmin' => $isAdmin,
        ]) ?>

        <?php if ($isAdmin && !$isolated): ?>
            <div class="card mt-3">
                <div class="card-header bg-transparent fw-medium"><?= e(t('credentials.add')) ?></div>
                <div class="card-body">
                    <?= View::partial('credentials/form', [
                        'websites' => [$website],
                        'types' => ['ftp', 'ssh'],
                        'selectedWebsite' => $id,
                        'returnTo' => 'website',
                        'lockWebsite' => true,
                    ]) ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <?php if (($isAdmin || $darf('tls')) && $sslEnabled && $cert !== null): ?>
        <!-- Zertifikate -->
        <div class="tab-pane fade<?= $sslActive ? ' show active' : '' ?>" id="sv-ssl" role="tabpanel">
            <?php if ($nurLesen('tls')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
            <?= View::partial('ssl/panel', [
                'website' => $website,
                'cert' => $cert['status'],
                'needed' => $cert['needed'],
                'covers' => $cert['covers'],
                'jobs' => $cert['jobs'],
                'busy' => $cert['busy'],
                'rootAllowed' => $cert['root_allowed'],
                'httpChecks' => $cert['http_checks'],
                'vhostReady' => (bool) $website['vhost_managed']
                    && $vhost !== null
                    && $vhost['status'] === Sernuvio\Core\VhostManager::STATUS_CURRENT,
                'documentRootExists' => $documentRootExists,
                'dnsReady' => \Sernuvio\Core\PowerDns::fromConfig() !== null,
            ]) ?>
            <?php if ($nurLesen('tls')): ?></fieldset><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($isAdmin && $dbEnabled && $hosted === null): ?>
        <!-- Datenbanken -->
        <div class="tab-pane fade<?= $dbActive ? ' show active' : '' ?>" id="sv-databases" role="tabpanel">
            <?= View::partial('databases/panel', [
                'websiteId' => $id,
                'databases' => $mysqlEnabled ? $databases : [],
                'sqliteRegistered' => $sqliteDatabase,
                'sqliteManaged' => $managedSqlite,
                'sqliteAvailable' => $sqliteAvailable,
                'sqliteLocalAllowed' => $mirrorLink === null && $assignedServers === [],
                'mysqlEnabled' => $mysqlEnabled,
                'mysqlError' => $mysqlEnabled ? $mysqlError : null,
                'prefix' => $dbPrefix,
                'userHost' => $dbUserHost,
            ]) ?>
        </div>
    <?php endif; ?>

    <?php if ($cronEnabled && $cron !== null): ?>
        <!-- Geplante Aufgaben -->
        <div class="tab-pane fade<?= $active('cron') ? ' show active' : '' ?>" id="sv-cron" role="tabpanel">
            <?= View::partial('cron/panel', [
                'website' => $website,
                'tasks' => $cron['tasks'],
                'schedulerAlive' => $cron['alive'],
                'lastBeat' => $cron['last_beat'],
                'crontabLine' => $cron['crontab_line'],
                'timezone' => $cron['timezone'],
                'busy' => $cron['busy'],
            ]) ?>
        </div>
    <?php endif; ?>

    <?php if ($usage !== null): ?>
        <!-- Verbrauch -->
        <div class="tab-pane fade<?= $active('usage') ? ' show active' : '' ?>" id="sv-usage" role="tabpanel">
            <?= View::partial('quotas/panel', [
                'website' => $website,
                'state' => $usage['state'],
                'usage' => $usage['usage'],
                'trafficDays' => $usage['traffic_days'],
                'trafficStatus' => $usage['traffic_status'],
                'isAdmin' => $isAdmin,
                'quotasEnabled' => $quotasEnabled,
            ]) ?>
        </div>
    <?php endif; ?>

    <?php if ($tabs['php'] ?? false): ?>
        <!-- PHP: Version und Pool (Administratoren) und die Einstellungen der .user.ini.
             Kunden bedienen nur die Einstellungen, sobald freigeschaltet: geschrieben wird
             eine .user.ini aus einer Positivliste mit Grenzen. -->
        <div class="tab-pane fade<?= $active('php') ? ' show active' : '' ?>" id="sv-php" role="tabpanel">
            <?php if ($localTools): ?>
                <?= View::partial('websites/php-runtime', [
                    'website' => $website,
                    'phpVersions' => $phpVersions,
                    'phpVersionInstalled' => $phpVersionInstalled,
                    'effectivePhp' => $effectivePhp,
                    'isolated' => $isolated,
                ]) ?>
            <?php endif; ?>
            <?php if ($phpSettings !== null): ?>
            <?php if (!$isAdmin && $nurLesen('php')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
                <?= View::partial('php/settings', [
                    'website' => $website,
                    'values' => $phpSettings['values'],
                    'allowed' => $phpSettings['allowed'],
                    'file' => $phpSettings['file'],
                    'fileExists' => $phpSettings['file_exists'],
                    'iniValues' => null,
                ]) ?>
            <?php if (!$isAdmin && $nurLesen('php')): ?></fieldset><?php endif; ?>
            <?php elseif (!$localTools): ?>
                <p class="text-secondary"><?= e(t('website.php_settings_off')) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($tabs['security'] ?? false): ?>
        <div class="tab-pane fade<?= $active('security') ? ' show active' : '' ?>" id="sv-security" role="tabpanel">
            <?= View::partial('websites/security', ['security' => $security, 'tabs' => $tabs, 'url' => $url]) ?>
        </div>
    <?php endif; ?>

    <?php if ($protected !== null): ?>
        <!-- Geschützte Verzeichnisse -->
        <div class="tab-pane fade<?= $active('protected') ? ' show active' : '' ?>" id="sv-protected" role="tabpanel">
            <?php if ($nurLesen('protection')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
            <?= View::partial('protected/panel', [
                'website' => $website,
                'dirs' => $protected['dirs'],
                'limit' => $protected['limit'],
            ]) ?>
            <?php if ($nurLesen('protection')): ?></fieldset><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($loginServer !== null): ?>
        <!-- Anmeldedienst der Webseite -->
        <div class="tab-pane fade" id="sv-login" role="tabpanel">
            <?php if ($nurLesen('login_server')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
            <?= View::partial('login-server/panel',
                $loginServer + ['website' => $website, 'ownOnly' => !$isAdmin]) ?>
            <?php if ($nurLesen('login_server')): ?></fieldset><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (($isAdmin || $darf('backups')) && $backupsEnabled && $backups !== null): ?>
        <!-- Sicherungen -->
        <div class="tab-pane fade<?= $active('backups') ? ' show active' : '' ?>" id="sv-backups" role="tabpanel">
            <?php if ($nurLesen('backups')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
            <?= View::partial('backups/panel', [
                'website' => $website,
                'list' => $backups['list'],
                'jobs' => $backups['jobs'],
                'busy' => $backups['busy'],
                'problem' => $backups['problem'],
                'schedule' => $backups['schedule'],
                'keep' => $backups['keep'],
                'hour' => $backups['hour'],
                'usedText' => $backups['used_text'],
                'freeText' => $backups['free_text'],
                'databases' => $backups['databases'],
                // Zweite Kopie und entferntes Ziel: fehlten hier, das Formular zeigte dann immer leere Felder
                'copy_dir' => $backups['copy_dir'],
                'remote_url' => $backups['remote_url'],
                'remote_user' => $backups['remote_user'],
                'remote_set' => $backups['remote_set'],
            ]) ?>
            <?php if ($nurLesen('backups')): ?></fieldset><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (($isAdmin || $darf('git')) && $gitEnabled && $git !== null): ?>
        <!-- Git -->
        <div class="tab-pane fade<?= $active('git') ? ' show active' : '' ?>" id="sv-git" role="tabpanel">
            <?php if ($nurLesen('git')): ?>
                <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                </div>
                <fieldset disabled class="sv-readonly">
            <?php endif; ?>
            <?= View::partial('git/panel', [
                'website' => $website,
                'repository' => $git['repository'],
                'cloned' => $git['cloned'],
                'commits' => $git['commits'],
                'behind' => $git['behind'],
                'branches' => $git['branches'],
                'jobs' => $git['jobs'],
                'busy' => $git['busy'],
                'gitVersion' => $git['version'],
                'targetPath' => $git['target'],
                'websiteDir' => $git['website_dir'],
            ]) ?>
            <?php if ($nurLesen('git')): ?></fieldset><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($isAdmin || $darf('mirror')): ?>
        <div class="tab-pane fade<?= $syncActive ? ' show active' : '' ?>" id="sv-sync" role="tabpanel">
            <?php if ($nurLesen('mirror')): ?>
                <?= View::partial('websites/sync-public', [
                    'servers' => $syncServers,
                    'targets' => $syncTargets,
                    'nodes' => $syncNodes,
                ]) ?>
            <?php elseif ($isolated): ?>
                <div class="alert alert-info"><?= e(t('isolation.local_only')) ?></div>
            <?php else: ?>
                <?= View::partial('websites/sync', [
                    'websiteId' => $id,
                    'servers' => $syncServers,
                    'targets' => $syncTargets,
                    'mirrorLink' => $mirrorLink,
                    'sourceAddress' => SyncStatus::receiver()['source'] ?? null,
                ]) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php // Webserver und Einstellungen bleiben rein administrativ: hier
          // stehen vHost, FPM-Pool und Besitzer. Der Block darüber darf nicht
          // bis hierher reichen, sonst öffnete eine freigeschaltete
          // Spiegelung nebenbei die Serverkonfiguration. ?>
    <?php if ($isAdmin): ?>
        <!-- Webserver -->
        <div class="tab-pane fade<?= $active('webserver') ? ' show active' : '' ?>" id="sv-webserver" role="tabpanel">
            <?php if (!$managed): ?>
                <div class="alert alert-info d-flex align-items-start gap-2" role="alert">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <div><?= e(t('vhost.unmanaged_hint')) ?></div>
                </div>
            <?php endif; ?>

            <?php if ($vhost['socket']['state'] === 'missing'): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div>
                        <?= e(t('vhost.socket_missing')) ?>
                        <code class="sv-mono d-block mt-1"><?= e($vhost['socket']['path']) ?></code>
                        <a class="small" href="/settings/php"><?= e(t('website.php_manage_link')) ?></a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($vhost['certificate']['state'] === 'missing'): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div>
                        <?= e(t('vhost.certificate_missing')) ?>
                        <code class="sv-mono d-block mt-1"><?= e($vhost['certificate']['path']) ?></code>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($vhost['error'] !== null): ?>
                <div class="alert alert-danger d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e($vhost['error']) ?></div>
                </div>
            <?php else: ?>
                <?php [$tone, $label] = $statusBadge[$vhost['status']]; ?>
                <div class="card">
                    <div class="card-header bg-transparent d-flex flex-wrap align-items-center justify-content-between gap-2">
                        <span class="d-flex align-items-center gap-2">
                            <?= icon('stack', 'text-secondary') ?>
                            <span class="fw-medium"><?= e(t('vhost.config_for', ['server' => $webserver])) ?></span>
                            <span class="badge text-bg-<?= e($tone) ?>"><?= e(t($label)) ?></span>
                        </span>
                        <span class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-sm sv-chip"
                                    data-sv-copy="<?= e($vhost['config']) ?>"
                                    data-sv-copied="<?= e(t('common.copied')) ?>"><?= e(t('common.copy')) ?></button>
                            <?php if ($managed): ?>
                                <form method="post" action="/websites/<?= $id ?>/vhost/write">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-1">
                                        <?= icon('edit') ?><span><?= e(t('vhost.write')) ?></span>
                                    </button>
                                </form>
                                <form method="post" action="/websites/<?= $id ?>/vhost/apply"
                                      data-sv-confirm="<?= e(t('vhost.apply_confirm')) ?>">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-1">
                                        <?= icon('check') ?><span><?= e(t('vhost.apply')) ?></span>
                                    </button>
                                </form>
                            <?php endif; ?>
                        </span>
                    </div>
                    <div class="card-body">
                        <p class="small text-secondary"><?= e(t('vhost.explain')) ?></p>
                        <pre class="sv-output mb-0"><?= e($vhost['config']) ?></pre>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Einstellungen -->
        <div class="tab-pane fade<?= $settingsActive ? ' show active' : '' ?>" id="sv-settings" role="tabpanel">
            <section class="card mb-3">
                <div class="card-header bg-transparent d-flex align-items-center gap-2">
                    <?= icon('package', 'text-secondary') ?>
                    <span class="fw-medium"><?= e(t('website.owner')) ?></span>
                </div>
                <div class="card-body">
                    <form method="post" action="/websites/<?= $id ?>/owner" class="row g-3 align-items-end">
                        <?= csrf_field() ?>
                        <div class="col-12 col-md-8">
                            <label for="owner_id" class="form-label"><?= e(t('website.owner_select')) ?></label>
                            <select class="form-select" id="owner_id" name="owner_id">
                                <option value="0"><?= e(t('website.owner_none')) ?></option>
                                <?php foreach ($accounts as $konto): ?>
                                    <option value="<?= (int) $konto['id'] ?>"<?= (int) ($website['owner_id'] ?? 0) === (int) $konto['id'] ? ' selected' : '' ?>>
                                        <?= e($konto['name']) ?> — <?= e($konto['email']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="form-text"><?= e(t('website.owner_hint')) ?></div>
                        </div>
                        <div class="col-12 col-md-4">
                            <button type="submit" class="btn sv-chip w-100 d-inline-flex align-items-center gap-2 justify-content-center">
                                <?= icon('assign') ?><span><?= e(t('common.save')) ?></span>
                            </button>
                        </div>
                    </form>
                </div>
            </section>

            <div class="card">
                <div class="card-body">
                    <form method="post" action="/websites/<?= $id ?>/settings" class="row g-3">
                        <?= csrf_field() ?>
                        <div class="col-12 col-md-8">
                            <label for="name" class="form-label"><?= e(t('websites.name')) ?></label>
                            <input type="text" class="form-control" id="name" name="name" maxlength="100"
                                   value="<?= e($website['name']) ?>" required>
                            <div class="form-text"><?= e(t('website.name_hint')) ?></div>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="status" class="form-label"><?= e(t('website.status')) ?></label>
                            <select class="form-select" id="status" name="status">
                                <?php foreach ($statuses as $status): ?>
                                    <option value="<?= e($status) ?>"<?= (string) $website['status'] === $status ? ' selected' : '' ?>>
                                        <?= e(t('website.status_' . $status)) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-md-4">
                            <label for="waf_mode" class="form-label"><?= e(t('website.waf')) ?></label>
                            <select class="form-select" id="waf_mode" name="waf_mode">
                                <?php $wafModus = \Sernuvio\Core\Waf::normalize($website['waf_mode'] ?? null); ?>
                                <option value="off"<?= $wafModus === 'off' ? ' selected' : '' ?>><?= e(t('website.waf_off')) ?></option>
                                <option value="detect"<?= $wafModus === 'detect' ? ' selected' : '' ?>><?= e(t('website.waf_detect')) ?></option>
                                <option value="block"<?= $wafModus === 'block' ? ' selected' : '' ?>><?= e(t('website.waf_block')) ?></option>
                            </select>
                            <div class="form-text"><?= e(t('website.waf_hint')) ?></div>
                        </div>
                        <div class="col-12 col-md-4 d-flex align-items-center">
                            <div class="form-check form-switch mt-md-4">
                                <input class="form-check-input" type="checkbox" role="switch"
                                       id="ssl_enabled" name="ssl_enabled" value="1"
                                       <?= (bool) $website['ssl_enabled'] ? 'checked' : '' ?>>
                                <label class="form-check-label" for="ssl_enabled"><?= e(t('website.ssl')) ?></label>
                            </div>
                        </div>

                        <div class="col-12 col-md-8">
                            <label for="document_root" class="form-label"><?= e(t('websites.document_root')) ?></label>
                            <input type="text" class="form-control sv-mono" id="document_root" name="document_root"
                                   value="<?= e($website['document_root']) ?>"
                                   placeholder="<?= e($defaultDocumentRoot) ?>" <?= $isolated ? 'readonly' : '' ?>>
                            <div class="form-text">
                                <?php if ($isolated): ?>
                                    <?= e(t('isolation.fixed_settings')) ?>
                                <?php else: ?>
                                    <?= e(t('website.document_root_hint_reset')) ?>
                                    <code class="sv-mono"><?= e($defaultDocumentRoot) ?></code>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="col-12 col-md-4">
                            <label for="aliases" class="form-label"><?= e(t('website.aliases')) ?></label>
                            <input type="text" class="form-control sv-mono" id="aliases" name="aliases"
                                   value="<?= e($website['aliases']) ?>"
                                   placeholder="www.<?= e($website['domain']) ?>">
                            <div class="form-text"><?= e(t('website.aliases_hint')) ?></div>
                        </div>

                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch"
                                       id="vhost_managed" name="vhost_managed" value="1"
                                       <?= $managed ? 'checked' : '' ?> <?= $isolated ? 'disabled' : '' ?>>
                                <label class="form-check-label" for="vhost_managed">
                                    <?= e(t('website.vhost_managed', ['server' => $webserver])) ?>
                                </label>
                            </div>
                            <div class="form-text"><?= e(t('website.vhost_managed_hint')) ?></div>
                        </div>

                        <div class="col-12">
                            <button type="submit" class="btn btn-primary"><?= e(t('common.save')) ?></button>
                        </div>
                    </form>
                </div>
            </div>

            <?php if ($availableServers !== []): ?>
                <?= View::partial('websites/servers', [
                    'websiteId' => $id,
                    'availableServers' => $availableServers,
                    'assignedServers' => $assignedServers,
                ]) ?>
            <?php endif; ?>

            <?php if ($routing !== null): ?>
                <?= View::partial('routing/panel', [
                    'website' => $website,
                    'routing' => $routing,
                ]) ?>
            <?php endif; ?>

        </div>
    <?php endif; ?>
    <?php endif; ?>
</div>
