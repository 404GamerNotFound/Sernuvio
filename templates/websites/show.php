<?php
use Sernuvio\Core\Auth;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\SyncStatus;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteNav;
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
// Reiter, deren Arbeit auf dem Hosting-Knoten geschieht (HostedWebsiteController::detail)
$remoteTabs = $hosted['remoteTabs'] ?? [];
$remoteLabels = ['ssl' => 'website.tab_ssl', 'backups' => 'website.tab_backups', 'cron' => 'website.tab_cron',
    'protected' => 'website.tab_protected', 'routing' => 'website.tab_routing', 'git' => 'website.tab_git'];
$hostedRemoteTab = $hosted !== null && ($remoteTabs[$selectedTab] ?? false) ? $selectedTab : null;
$hostedSslActive = $hostedRemoteTab === 'ssl';
$cmsJob = $hosted['cmsJob'] ?? $cmsJob ?? null;
$composerReady ??= false;
$composerInfo ??= [];
$composerReason ??= null;
$pythonReady ??= false;
$pythonInfo ??= [];
$pythonReason ??= null;
$nodeReady ??= false;
$nodeInfo ??= [];
$nodeReason ??= null;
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
$manageActive = !$filesActive && !$hostedDbActive && $hostedRemoteTab === null && !$active($selectedTab);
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
            'short' => (string) $credentialCount,
            'note' => t('tile.credential_count', ['count' => $credentialCount])],
        'files' => ['icon' => 'files', 'title' => t('tile.file_manager'),
            'url' => $hosted !== null ? $url . '?tab=files' : ($documentRootExists ? $url . '/files' : null),
            'short' => $fileCount === null ? '' : number_format($fileCount, 0, ',', '.'),
            'note' => $fileCount === null ? t('tile.file_manager_note') : t('tile.file_count', ['count' => $fileCount]),
            'reason' => t('website.document_root_missing')],
        'databases' => ['icon' => 'database', 'title' => t('tile.databases'), 'tab' => 'databases',
            'url' => $hosted === null ? null : $url . '?tab=databases',
            'short' => $dbEnabled || $hosted !== null ? (string) ($hosted['databaseCount'] ?? $dbCount) : null,
            'note' => $dbEnabled || $hosted !== null
                ? t('tile.databases_summary', ['count' => $hosted['databaseCount'] ?? $dbCount]) : t('tile.databases_off'),
            'reason' => t($isAdmin ? 'tile.databases_off' : 'tile.admin_only')],
        'usage' => ['icon' => 'activity', 'title' => t('tile.usage'), 'tab' => 'usage',
            'short' => $usage === null ? null : bytes_text((int) $usage['usage']['disk']),
            'note' => $usage === null ? t('tile.usage_off')
                : t('tile.usage_summary', ['disk' => bytes_text((int) $usage['usage']['disk']),
                    'traffic' => bytes_text((int) $usage['usage']['traffic'])])],
        'backups' => ['icon' => 'disk', 'title' => t('tile.backups'), 'tab' => 'backups',
            'url' => ($remoteTabs['backups'] ?? false) ? $url . '?tab=backups' : null,
            'short' => $backups === null ? null : (string) count($backups['list']),
            'note' => $backups === null ? t('tile.backups_off')
                : ($latestBackup === null ? t('tile.backups_free')
                    : t('tile.backups_summary', ['count' => count($backups['list']), 'date' => $latestBackup])),
            'reason' => !$isAdmin && !$darf('backups') ? t('tile.package_access') : null],
        'copy' => ['icon' => 'copy', 'title' => t('tile.site_copy'), 'url' => $copyAvailable ? $url . '/copy' : null,
            'short' => '',
            'note' => t('tile.copy_note'), 'reason' => t($isAdmin ? 'website_copy.unavailable' : 'tile.admin_only')],
    ]],
    ['title' => t('website.group_dev'), 'icon' => 'php', 'tiles' => [
        'php' => ['icon' => 'php', 'title' => t('tile.php'), 'tab' => 'php',
            'short' => (string) $website['php_version'] !== '' ? (string) $website['php_version'] : ($effectivePhp !== '' ? $effectivePhp : null),
            'note' => $website['php_version'] !== '' ? t('tile.php_version', ['version' => $website['php_version']])
                : ($effectivePhp !== '' ? t('tile.php_effective', ['version' => $effectivePhp]) : t('tile.php_unset')),
            'reason' => $isAdmin || $darf('php') ? t('tile.feature_unavailable') : t('tile.package_access')],
        'webserver' => ['icon' => 'stack', 'title' => t('tile.vhost'), 'tab' => 'webserver',
            'short' => $managed ? ucfirst($webserver) : null,
            'note' => $managed ? t('vhost.managed_short', ['server' => $webserver]) : t('vhost.unmanaged_short'),
            'reason' => $isAdmin ? null : t('tile.admin_only')],
        'logs' => ['icon' => 'logs', 'title' => t('tile.logs'), 'url' => ($remoteTabs['logs'] ?? false) ? $url . '/hosting/logs'
            : ($logsEnabled ? $url . '/logs' : null),
            'short' => '',
            'note' => $logsEnabled ? t('tile.logs_note') : t('tile.logs_off')],
        'cron' => ['icon' => 'cron', 'title' => t('tile.cron'), 'tab' => 'cron',
            'url' => ($remoteTabs['cron'] ?? false) ? $url . '?tab=cron' : null,
            'short' => $cron === null || $cron['tasks'] === [] ? null : $enabledTasks . ' / ' . count($cron['tasks']),
            'note' => $cron === null ? t('tile.cron_off') : ($cron['tasks'] === [] ? t('tile.cron_free')
                : t('tile.cron_summary', ['count' => count($cron['tasks']), 'enabled' => $enabledTasks]))],
        'git' => ['icon' => 'git', 'title' => t('tile.git'), 'tab' => 'git',
            'url' => ($remoteTabs['git'] ?? false) ? $url . '?tab=git' : null,
            'short' => $git === null || $git['repository'] === null ? null : (string) $git['repository']['branch'],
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
        'nodejs' => ['icon' => 'nodejs', 'title' => t('tile.nodejs'),
            'url' => $nodeReady ? $url . '/nodejs' : null,
            'note' => !$nodeReady ? t('tile.nodejs_off') : ($hostedOnly ? t('tile.nodejs_remote')
                : (($nodeInfo['config']['enabled'] ?? false) ? t('tile.nodejs_on', ['port' => (int) ($nodeInfo['config']['port'] ?? 0)])
                    : (($nodeInfo['has_package'] ?? false) ? t('tile.nodejs_package') : t('tile.nodejs_free')))),
            'reason' => !$isAdmin && !$darf('nodejs') ? t('tile.package_access')
                : ($nodeReason ?? t('tile.nodejs_unavailable'))],
        'phpapp' => ['icon' => 'php', 'title' => t('tile.phpapp'),
            'url' => ($phpAppReady ?? false) ? $url . '/phpapp' : null,
            'note' => !($phpAppReady ?? false) ? t('tile.phpapp_off') : (($phpAppDetected ?? false) ? t('tile.phpapp_detected') : t('tile.phpapp_free')),
            'reason' => !$isAdmin && !$darf('phpapp') ? t('tile.package_access') : ($phpAppReason ?? t('tile.phpapp_off'))],
        'docker' => ['icon' => 'stack', 'title' => t('tile.docker'),
            'url' => ($dockerReady ?? false) ? $url . '/docker' : null,
            'note' => !($dockerReady ?? false) ? t('tile.docker_off') : (($dockerConfig['enabled'] ?? false)
                ? t('tile.docker_on', ['image' => (string) ($dockerConfig['image'] ?? '')]) : t('tile.docker_free')),
            'reason' => !$isAdmin && !$darf('docker') ? t('tile.package_access') : ($dockerReason ?? t('tile.docker_off'))],
        'wordpress' => ['icon' => 'wordpress', 'title' => t('tile.wordpress'),
            'url' => ($wpReady ?? false) && ($wpVersion ?? null) !== null ? $url . '/wordpress' : null,
            'note' => ($wpVersion ?? null) === null ? t('tile.wordpress_none')
                : (($wpSummary['updates'] ?? 0) > 0 ? t('tile.wordpress_updates', ['version' => $wpVersion, 'count' => (int) $wpSummary['updates']])
                    : t('tile.wordpress_version', ['version' => $wpVersion])),
            'reason' => !$isAdmin && !$darf('wordpress') ? t('tile.package_access')
                : (($wpVersion ?? null) === null ? t('tile.wordpress_none') : ($wpReason ?? t('tile.wordpress_unavailable')))],
    ]],
    ['title' => t('website.group_security'), 'icon' => 'security', 'tiles' => [
        'ssl' => ['icon' => 'ssl', 'title' => t('tile.ssl'), 'tab' => 'ssl',
            // Auf einem Hosting-Knoten lädt der Reiter seinen Stand erst beim Aufruf
            'url' => ($remoteTabs['ssl'] ?? false) ? $url . '?tab=ssl' : null,
            'note' => $cert !== null ? t('cert.state_' . $cert['status']['state'])
                . ($managed && !(bool) $website['ssl_enabled'] && ($cert['covers'] ?? false)
                    && in_array($cert['status']['state'], ['valid', 'expiring'], true) ? ' · ' . t('cert.https_off') : '')
                : t($website['ssl_enabled'] ? 'tile.ssl_on' : 'tile.ssl_off'),
            'detail' => $expiry === null ? null : t('tile.ssl_expiry', ['date' => substr($expiry, 0, 10)]),
            'reason' => !$isAdmin && !$darf('tls') ? t('tile.package_access') : t('tile.ssl_unavailable')],
        'protected' => ['icon' => 'protected', 'title' => t('tile.protected_dirs'), 'tab' => 'protected',
            'url' => ($remoteTabs['protected'] ?? false) ? $url . '?tab=protected' : null,
            'short' => $protected === null ? null : (string) count($protected['dirs']),
            'note' => $protected === null ? t('tile.protected_off') : ($protected['dirs'] === []
                ? t('tile.protected_free') : t('tile.protected_count', ['count' => count($protected['dirs'])])),
            'reason' => !$isAdmin && !$darf('protection') ? t('tile.package_access') : null],
        'malware' => ['icon' => 'bug', 'title' => t('tile.malware'),
            'url' => ($malwareReady ?? false) ? $url . '/malware' : null,
            'note' => ($malwareInfo['scanned'] ?? 0) === 0 ? t('tile.malware_never')
                : (($malwareInfo['findings'] ?? []) === [] ? t('tile.malware_clean', ['date' => date('d.m.Y', (int) $malwareInfo['scanned'])])
                    : t('tile.malware_findings', ['count' => count((array) $malwareInfo['findings'])])),
            'reason' => !$isAdmin && !$darf('malware') ? t('tile.package_access') : ($malwareReason ?? t('tile.malware_unavailable'))],
    ]],
];
// Bereiche der Plugins, in ihrer Gruppe
$pluginPages = $hostedOnly ? [] : \Sernuvio\Core\Plugins::websitePages($website);
foreach ($pluginPages as $kennung => $seite) {
    $groups[['data' => 0, 'dev' => 1, 'security' => 2][$seite['group']]]['tiles'][$kennung] = $seite;
}
$feature = Input::query('feature');
$featureInfo = null;
foreach ($groups as &$group) {
    foreach ($group['tiles'] as $key => &$tile) {
        $tab = $tile['tab'] ?? '';
        $destination = $tile['url'] ?? (($tabs[$tab] ?? false) ? $url . '?tab=' . $tab . '#sv-' . $tab : null);
        $tile['unavailable'] = $destination === null;
        $tile['href'] = $destination ?? $url . '?feature=' . $key . '#sv-feature-info';
        if ($feature === $key && $tile['unavailable']) {
            $reason = $hostedOnly && !in_array($key, ['python', 'nodejs', 'copy'], true)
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
                    <a class="text-decoration-none small" href="<?= e(Hosting::websiteUrl($website)) ?>"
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
            <?php
            // Das Wichtigste auf einen Blick, ohne in einen Bereich zu wechseln
            $phpShown = (string) $website['php_version'] !== '' ? (string) $website['php_version'] : (string) ($effectivePhp ?? '');
            ?>
            <div class="sv-site-facts">
                <?php if ($phpShown !== ''): ?>
                    <span class="sv-site-fact"><?= icon('php') ?>PHP <strong><?= e($phpShown) ?></strong></span>
                <?php endif; ?>
                <span class="sv-site-fact"><?= icon('ssl') ?><?= e(t('website.fact_https')) ?>
                    <strong><?= e(t((bool) $website['ssl_enabled'] ? 'website.fact_on' : 'website.fact_off')) ?></strong></span>
                <?php if (($hosted['node']['name'] ?? '') !== ''): ?>
                    <span class="sv-site-fact"><?= icon('stack') ?><?= e(t('website.fact_server')) ?> <strong><?= e((string) $hosted['node']['name']) ?></strong></span>
                <?php endif; ?>
                <?php if (($uptime['available'] ?? false) && $uptime['enabled'] && $uptime['state'] !== 'unknown'): ?>
                    <a class="sv-site-fact text-decoration-none<?= $uptime['state'] === 'down' ? ' text-danger' : '' ?>" href="<?= e($localTools ? $url . '?tab=settings#sv-uptime' : '#') ?>">
                        <?= icon('activity') ?><?= e(t($uptime['state'] === 'down' ? 'uptime.fact_down' : 'uptime.fact_up')) ?>
                        <?php if ($uptime['state'] === 'up' && ($uptime['day'] ?? null) !== null): ?>
                            <strong><?= e(number_format((float) $uptime['day'], $uptime['day'] >= 99.995 ? 0 : 1, ',', '.')) ?> %</strong>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>
                <?php foreach (\Sernuvio\Core\Plugins::websiteFacts($website) as $f): ?>
                    <?php $inhalt = icon($f['icon']) . e($f['label']) . ($f['value'] === '' ? '' : ' <strong>' . e($f['value']) . '</strong>'); ?>
                    <?php if ($f['url'] !== ''): ?>
                        <a class="sv-site-fact text-decoration-none" href="<?= e($f['url']) ?>"><?= $inhalt ?></a>
                    <?php else: ?>
                        <span class="sv-site-fact"><?= $inhalt ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <a class="sv-site-fact text-decoration-none" href="/dns/diagnose?domain=<?= e(rawurlencode((string) $website['domain'])) ?>"><?= icon('link') ?><?= e(t('dnsdiag.check_link')) ?></a>
                <?php if (($previewUrl ?? null) !== null): ?>
                    <a class="sv-site-fact text-decoration-none" href="<?= e($previewUrl) ?>" target="_blank" rel="noopener"
                       title="<?= e(t('preview.title_hint')) ?>"><?= icon('link') ?><?= e(t('preview.link')) ?></a>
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
            <?php if ($isAdmin && (\Sernuvio\Core\ClusterHosting::nodes() !== [] || \Sernuvio\Core\WebsiteMove::state((int) $website['id']) !== null)): ?>
                <a href="<?= e($url) ?>/move" class="btn sv-chip d-inline-flex align-items-center gap-2"><?= icon('server') ?><span><?= e(t('move.button')) ?></span></a>
            <?php endif; ?>
            <button type="button" class="btn sv-chip d-inline-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#sv-site-rename">
                <?= icon('link') ?><span><?= e(t('rename.title')) ?></span>
            </button>
            <button type="button" class="btn btn-outline-danger d-inline-flex align-items-center gap-2"
                    data-bs-toggle="modal" data-bs-target="#sv-site-delete">
                <?= icon('delete') ?><span><?= e(t('common.delete')) ?></span>
            </button>
        </div>
        <div class="modal fade" id="sv-site-rename" tabindex="-1" aria-labelledby="sv-site-rename-title" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post" action="<?= e($url) ?>/rename">
                    <?= csrf_field() ?>
                    <div class="modal-header">
                        <h2 class="modal-title h6" id="sv-site-rename-title"><?= e(t('rename.title')) ?></h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.cancel')) ?>"></button>
                    </div>
                    <div class="modal-body">
                        <p><?= e(t('rename.intro')) ?></p>
                        <label class="form-label" for="sv-site-rename-domain"><?= e(t('rename.new')) ?></label>
                        <input type="text" class="form-control sv-mono" id="sv-site-rename-domain" name="domain" required maxlength="253" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="example.com">
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" id="sv-site-rename-alias" name="alias" value="1" checked>
                            <label class="form-check-label" for="sv-site-rename-alias"><?= e(t('rename.alias', ['domain' => (string) $website['domain']])) ?></label>
                        </div>
                        <p class="text-body-secondary small mt-3 mb-0"><?= e(t('rename.stays')) ?></p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                        <button type="submit" class="btn btn-primary"><?= e(t('rename.title')) ?></button>
                    </div>
                </form>
            </div>
        </div>
        <div class="modal fade" id="sv-site-delete" tabindex="-1" aria-labelledby="sv-site-delete-title" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post" action="<?= e($url . ($hosted === null ? '/delete' : '/hosting/delete')) ?>">
                    <?= csrf_field() ?>
                    <div class="modal-header">
                        <h2 class="modal-title h6" id="sv-site-delete-title"><?= e(t('app.website_delete')) ?></h2>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="<?= e(t('common.cancel')) ?>"></button>
                    </div>
                    <div class="modal-body">
                        <p><?= e(t('websites.delete_confirm')) ?></p>
                        <?php if (($website['vhost_managed'] ?? 0) != 1 && $hosted === null): ?>
                            <p><?= e(t('websites.delete_external')) ?></p>
                        <?php endif; ?>
                        <p class="text-body-secondary"><?= e(t('websites.delete_stays')) ?></p>
                        <label class="form-label" for="sv-site-delete-name"><?= e(t('db.delete_typed', ['name' => (string) $website['domain']])) ?></label>
                        <input type="text" class="form-control sv-mono" id="sv-site-delete-name" name="confirm"
                               autocomplete="off" autocapitalize="none" spellcheck="false" required>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn sv-chip" data-bs-dismiss="modal"><?= e(t('common.cancel')) ?></button>
                        <button type="submit" class="btn btn-danger"><?= e(t('common.delete')) ?></button>
                    </div>
                </form>
            </div>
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

<?php if ($hosted !== null): ?>
    <?= View::partial('websites/hosted-placement', $hosted) ?>
<?php endif; ?>

<?php
// --- Navigation der Webseite -------------------------------------------------
//
// Eine senkrechte Leiste in Gruppen statt zwei Zeilen Reiter. Jeder Eintrag
// ist entweder ein Reiter dieser Seite (target: die Kennung des Bereichs,
// Umschalten ohne Neuladen) oder ein Verweis (href: eigene Seite, oder ein
// Reiter, dessen Stand erst beim Aufruf vom Hosting-Knoten kommt). Gesperrte
// Einträge stehen grau mit Schloss in ihrer Gruppe, damit man sieht, dass es
// die Funktion gibt.
// Benannt wird mit dem Textschlüssel: Die Leiste merkt sich die Liste, und die Sprache kann danach wechseln.
$navItem = static fn (string $key, string $icon, array $extra = []): array
    => $extra + ['key' => $key, 'label' => t($key), 'icon' => $icon, 'target' => null, 'href' => null, 'active' => false,
        'badge' => null, 'locked' => null];
$lockReason = t($website['status'] === 'active' ? 'hosting.feature_remote' : 'hosting.feature_pending');
$nav = ['main' => [], 'data' => [], 'dev' => [], 'security' => [], 'server' => []];
$nav['main'][] = $navItem('website.tab_overview', 'dashboard', ['target' => 'sv-manage', 'href' => $url, 'active' => $manageActive]);

if ($hostedOnly) {
    // Webseite auf einem Hosting-Knoten (oder noch in der Einrichtung)
    $nav['data'][] = $navItem('files.title', 'files', ['href' => $url . '?tab=files', 'active' => $filesActive]);
    $nav['data'][] = $navItem('website.tab_databases', 'database', ['href' => $url . '?tab=databases',
        'active' => $hostedDbActive, 'badge' => [(string) ($hosted['databaseCount'] ?? 0), 'light']]);
    $remoteGroups = ['ssl' => ['security', 'ssl'], 'backups' => ['data', 'disk'], 'cron' => ['dev', 'cron'],
        'protected' => ['security', 'protected'], 'routing' => ['server', 'link'], 'git' => ['dev', 'git']];
    foreach ($remoteLabels as $remoteKey => $remoteLabel) {
        [$gruppe, $symbol] = $remoteGroups[$remoteKey];
        $nav[$gruppe][] = ($remoteTabs[$remoteKey] ?? false)
            ? $navItem($remoteLabel, $symbol, ['href' => $url . '?tab=' . $remoteKey, 'active' => $hostedRemoteTab === $remoteKey])
            : $navItem($remoteLabel, $symbol, ['locked' => $lockReason]);
    }
    if ($remoteTabs['logs'] ?? false) {
        $nav['dev'][] = $navItem('tile.logs', 'logs', ['href' => $url . '/hosting/logs']);
    }
    if ($composerReady) {
        $nav['dev'][] = $navItem('website.tab_composer', 'composer', ['href' => $url . '/composer']);
    }
    if ($pythonReady) {
        $nav['dev'][] = $navItem('tile.python', 'python', ['href' => $url . '/python']);
    }
    if ($nodeReady) {
        $nav['dev'][] = $navItem('tile.nodejs', 'nodejs', ['href' => $url . '/nodejs']);
    }
    // Was es auf Knoten noch nicht gibt; Administratoren sehen mehr davon
    $nav['data'][] = $navItem('nav.credentials', 'ftp', ['locked' => $lockReason]);
    if ($isAdmin) {
        $nav['data'][] = $navItem('website.tab_usage', 'activity', ['locked' => $lockReason]);
        $nav['server'][] = $navItem('website.tab_webserver', 'stack', ['locked' => $lockReason]);
        $nav['server'][] = $navItem('website_sync.tab', 'refresh', ['locked' => $lockReason]);
    }
    $nav['server'][] = $navItem('website.tab_settings', 'settings', ['locked' => $lockReason]);
} else {
    $tab = static fn (string $key, string $text, string $icon, array $extra = []): array
        => $navItem($text, $icon, $extra + ['target' => 'sv-' . $key, 'href' => $url . '?tab=' . $key, 'active' => $active($key)]);

    // Inhalte und Daten
    $nav['data'][] = $navItem('files.title', 'files', $documentRootExists ? ['href' => $url . '/files']
        : ['locked' => t('website.document_root_missing')]);
    if ($tabs['databases'] ?? false) {
        $nav['data'][] = $tab('databases', 'website.tab_databases', 'database', ['badge' => [(string) $dbCount, 'light']]);
    }
    $nav['data'][] = $tab('access', 'nav.credentials', 'ftp', ['badge' => [(string) $credentialCount, 'light']]);
    if ($tabs['backups'] ?? false) {
        $nav['data'][] = $tab('backups', 'website.tab_backups', 'disk',
            ['badge' => $backups['list'] !== [] ? [(string) count($backups['list']), 'light'] : null]);
    }
    if ($tabs['usage'] ?? false) {
        $nav['data'][] = $tab('usage', 'website.tab_usage', 'activity',
            ['badge' => $usage['exceeded'] !== [] ? [(string) count($usage['exceeded']), 'danger'] : null]);
    }

    // Entwicklung
    if ($tabs['php'] ?? false) {
        $nav['dev'][] = $tab('php', 'website.tab_php', 'php');
    }
    if ($tabs['cron'] ?? false) {
        $nav['dev'][] = $tab('cron', 'website.tab_cron', 'cron',
            ['badge' => $cron['tasks'] !== [] ? [(string) count($cron['tasks']), 'secondary'] : null]);
    }
    if ($tabs['git'] ?? false) {
        $nav['dev'][] = $tab('git', 'website.tab_git', 'git',
            ['badge' => ($git['behind'] ?? 0) > 0 ? [(string) (int) $git['behind'], 'warning'] : null]);
    }
    if ($composerReady) {
        $nav['dev'][] = $navItem('website.tab_composer', 'composer', ['href' => $url . '/composer']);
    }
    if ($pythonReady) {
        $nav['dev'][] = $navItem('tile.python', 'python', ['href' => $url . '/python']);
    }
    if ($nodeReady) {
        $nav['dev'][] = $navItem('tile.nodejs', 'nodejs', ['href' => $url . '/nodejs']);
    }
    if ($phpAppReady ?? false) {
        $nav['dev'][] = $navItem('tile.phpapp', 'php', ['href' => $url . '/phpapp']);
    }
    if ($dockerReady ?? false) {
        $nav['dev'][] = $navItem('tile.docker', 'stack', ['href' => $url . '/docker']);
    }
    if (\Sernuvio\Core\Terminal::available() && \Sernuvio\Core\Terminal::allowedOnWebsite($website)) {
        // Ein Verweis, keine Lasche: die Seite bringt xterm.js mit, knapp 300 KB
        $nav['dev'][] = $navItem('website.tab_terminal', 'ssh', ['href' => $url . '/terminal']);
    }
    if ($logsEnabled) {
        $nav['dev'][] = $navItem('tile.logs', 'logs', ['href' => $url . '/logs']);
    }
    if (($wpReady ?? false) && ($wpVersion ?? null) !== null) {
        $nav['dev'][] = $navItem('tile.wordpress', 'wordpress', ['href' => $url . '/wordpress',
            'badge' => ($wpSummary['updates'] ?? 0) > 0 ? [(string) (int) $wpSummary['updates'], 'warning'] : null]);
    }

    // Sicherheit
    if ($tabs['ssl'] ?? false) {
        $nav['security'][] = $tab('ssl', 'website.tab_ssl', 'ssl', ['badge' => ($cert['status']['state'] ?? '') === 'expiring'
            ? [(string) (int) $cert['status']['days_left'], 'warning'] : null]);
    }
    if ($tabs['security'] ?? false) {
        $nav['security'][] = $tab('security', 'website.tab_security', 'shield',
            ['badge' => $securityUrgent > 0 ? [(string) $securityUrgent, 'warning'] : null]);
    }
    if ($tabs['protected'] ?? false) {
        $nav['security'][] = $tab('protected', 'website.tab_protected', 'protected',
            ['badge' => $protected['dirs'] !== [] ? [(string) count($protected['dirs']), 'light'] : null]);
    }
    if ($malwareReady ?? false) {
        $nav['security'][] = $navItem('tile.malware', 'bug', ['href' => $url . '/malware',
            'badge' => ($malwareInfo['findings'] ?? []) !== [] ? [(string) count((array) $malwareInfo['findings']), 'danger'] : null]);
    }
    if (($isAdmin || $darf('login_server')) && $loginServer !== null) {
        $nav['security'][] = $navItem('website.tab_login_server', 'key', ['target' => 'sv-login', 'href' => $url . '#sv-login',
            'badge' => $loginServer['client'] !== null && (int) $loginServer['client']['enabled'] === 1
                ? [t('login_server.on'), 'success'] : null]);
    }

    // Server und Verwaltung
    if ($tabs['webserver'] ?? false) {
        $nav['server'][] = $tab('webserver', 'website.tab_webserver', 'stack');
    }
    if ($tabs['sync'] ?? false) {
        $nav['server'][] = $tab('sync', 'website_sync.tab', 'refresh',
            ['badge' => count($syncTargets) > 0 ? [(string) count($syncTargets), 'secondary'] : null]);
    }
    if ($tabs['settings'] ?? false) {
        $nav['server'][] = $tab('settings', 'website.tab_settings', 'settings');
    }
}
if (\Sernuvio\Core\Analytics::available() && (int) ($website['analytics_site_id'] ?? 0) > 0) {
    $nav['data'][] = $navItem('website.tab_analytics', 'activity', ['href' => '/websites/' . (int) $website['id'] . '/statistik']);
}
// In die Hauptleiste unter „Webseiten“ (partials/sidebar.php über WebsiteNav).
// Hier auf der Seite bleibt nur die wischbare Zeile für schmale Bildschirme:
// dort steckt die Hauptleiste hinter dem Menüknopf.
foreach ($pluginPages as $seite) {
    $nav[$seite['group']][] = $navItem($seite['title'], $seite['icon'], ['href' => $seite['url']]);
}
WebsiteNav::publish($website, $nav);
?>
<nav class="sv-site-nav nav nav-pills d-lg-none mb-3" role="tablist" aria-label="<?= e(t('website.nav_label')) ?>">
    <?php foreach ($nav as $eintraege): ?>
        <?php foreach ($eintraege as $eintrag): ?>
            <?php if ($eintrag['locked'] !== null) { continue; } ?>
            <a class="nav-link<?= $eintrag['active'] ? ' active' : '' ?>"
               href="<?= e($eintrag['href'] ?? '#' . $eintrag['target']) ?>"
               <?php if ($eintrag['target'] !== null): ?>
                   data-bs-toggle="tab" data-bs-target="#<?= e($eintrag['target']) ?>" role="tab"
                   aria-controls="<?= e($eintrag['target']) ?>" aria-selected="<?= $eintrag['active'] ? 'true' : 'false' ?>"
               <?php elseif ($eintrag['active']): ?>
                   aria-current="page"
               <?php endif; ?>>
                <?= icon($eintrag['icon']) ?>
                <span class="sv-site-nav-label"><?= e($eintrag['label']) ?></span>
                <?php if ($eintrag['badge'] !== null): ?>
                    <?php [$badgeText, $badgeTone] = $eintrag['badge']; ?>
                    <span class="badge rounded-pill <?= $badgeTone === 'light' ? 'text-bg-light border' : 'text-bg-' . e($badgeTone) ?>"><?= e($badgeText) ?></span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    <?php endforeach; ?>
</nav>

<div class="tab-content">
    <?php if ($filesActive): ?>
        <div class="tab-pane show active" id="sv-hosted-files">
            <?= View::partial('websites/hosted-files', $hosted) ?>
        </div>
    <?php elseif ($hostedSslActive): ?>
        <div class="tab-pane show active" id="sv-hosted-ssl">
            <?php if ($hosted['ssl'] === null): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e((string) ($hosted['sslError'] ?? t('hosting.unavailable'))) ?></div>
                </div>
            <?php else: ?>
                <?php $remoteSsl = $hosted['ssl']; ?>
                <p class="small text-secondary d-flex align-items-start gap-1">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <span><?= e(t('hosting.ssl_on_node', ['node' => (string) ($hosted['node']['name'] ?? '')])) ?></span>
                </p>
                <?php if ($hosted['sslReadonly']): ?>
                    <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                        <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                    </div>
                    <fieldset disabled class="sv-readonly">
                <?php endif; ?>
                <?= View::partial('ssl/panel', [
                    // Was die Vorlage von der Webseite liest, gilt auf dem Knoten
                    'website' => array_replace($website, [
                        'ssl_enabled' => $remoteSsl['ssl_enabled'],
                        'vhost_managed' => $remoteSsl['vhost_managed'],
                        'document_root' => $remoteSsl['document_root'],
                    ]),
                    'cert' => $remoteSsl['cert'],
                    'needed' => $remoteSsl['needed'],
                    'covers' => $remoteSsl['covers'],
                    'jobs' => $remoteSsl['jobs'],
                    'busy' => $remoteSsl['busy'],
                    'rootAllowed' => $remoteSsl['root_allowed'],
                    'httpChecks' => $remoteSsl['checks'] ?? [],
                    'vhostReady' => $remoteSsl['vhost_ready'],
                    'documentRootExists' => $remoteSsl['document_root_exists'],
                    'dnsReady' => false,
                    'actionBase' => $url . '/hosting/ssl',
                ]) ?>
                <?php if ($hosted['sslReadonly']): ?></fieldset><?php endif; ?>
            <?php endif; ?>
        </div>
    <?php elseif ($hostedRemoteTab === 'backups'): ?>
        <div class="tab-pane show active" id="sv-hosted-backups">
            <?php if ($hosted['backups'] === null): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e((string) ($hosted['backupsError'] ?? t('hosting.unavailable'))) ?></div>
                </div>
            <?php else: ?>
                <p class="small text-secondary d-flex align-items-start gap-1">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <span><?= e(t('hosting.backups_on_node', ['node' => (string) ($hosted['node']['name'] ?? '')])) ?></span>
                </p>
                <?php if ($hosted['backupsReadonly']): ?>
                    <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                        <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                    </div>
                    <fieldset disabled class="sv-readonly">
                <?php endif; ?>
                <?= View::partial('backups/panel', $hosted['backups'] + [
                    'website' => $website,
                    'base' => $url . '/hosting/backups',
                    'withMail' => false,
                    'offsite' => false,
                    'copy_dir' => '', 'remote_url' => '', 'remote_user' => '', 'remote_set' => false,
                    'usedText' => $hosted['backups']['used_text'], 'freeText' => $hosted['backups']['free_text'],
                ]) ?>
                <?php if ($hosted['backupsReadonly']): ?></fieldset><?php endif; ?>
            <?php endif; ?>
        </div>
    <?php elseif ($hostedRemoteTab === 'cron'): ?>
        <div class="tab-pane show active" id="sv-hosted-cron">
            <?php if ($hosted['cron'] === null): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e((string) ($hosted['cronError'] ?? t('hosting.unavailable'))) ?></div>
                </div>
            <?php else: ?>
                <p class="small text-secondary d-flex align-items-start gap-1">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <span><?= e(t('hosting.cron_on_node', ['node' => (string) ($hosted['node']['name'] ?? '')])) ?></span>
                </p>
                <?= View::partial('cron/panel', [
                    'website' => $website,
                    'tasks' => $hosted['cron']['tasks'],
                    'schedulerAlive' => $hosted['cron']['alive'],
                    'lastBeat' => $hosted['cron']['last_beat'],
                    'crontabLine' => $hosted['cron']['crontab_line'],
                    'timezone' => $hosted['cron']['timezone'],
                    'busy' => $hosted['cron']['busy'],
                    'base' => $url . '/hosting/cron',
                    'onlyUrl' => true,
                ]) ?>
            <?php endif; ?>
        </div>
    <?php elseif ($hostedRemoteTab === 'git'): ?>
        <div class="tab-pane show active" id="sv-hosted-git">
            <?php if ($hosted['git'] === null): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e((string) ($hosted['gitError'] ?? t('hosting.unavailable'))) ?></div>
                </div>
            <?php else: ?>
                <p class="small text-secondary d-flex align-items-start gap-1">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <span><?= e(t('hosting.git_on_node', ['node' => (string) ($hosted['node']['name'] ?? '')])) ?></span>
                </p>
                <?php if ($hosted['gitReadonly']): ?>
                    <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                        <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                    </div>
                    <fieldset disabled class="sv-readonly">
                <?php endif; ?>
                <?= View::partial('git/panel', [
                    'website' => $website,
                    'repository' => $hosted['git']['repository'],
                    'cloned' => $hosted['git']['cloned'],
                    'commits' => $hosted['git']['commits'],
                    'behind' => $hosted['git']['behind'],
                    'branches' => $hosted['git']['branches'],
                    'jobs' => $hosted['git']['jobs'],
                    'busy' => $hosted['git']['busy'],
                    'gitVersion' => $hosted['git']['version'],
                    'targetPath' => $hosted['git']['target'],
                    'websiteDir' => $hosted['git']['target_base'],
                    'base' => $url . '/hosting/git',
                ]) ?>
                <?php if ($hosted['gitReadonly']): ?></fieldset><?php endif; ?>
            <?php endif; ?>
        </div>
    <?php elseif ($hostedRemoteTab === 'protected' || $hostedRemoteTab === 'routing'): ?>
        <?php
        $remoteData = $hosted[$hostedRemoteTab];
        $remoteError = $hosted[$hostedRemoteTab . 'Error'];
        $remoteReadonly = $hostedRemoteTab === 'protected' && $hosted['protectedReadonly'];
        ?>
        <div class="tab-pane show active" id="sv-hosted-<?= e($hostedRemoteTab) ?>">
            <?php if ($remoteData === null): ?>
                <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
                    <?= icon('warn', 'mt-1 flex-shrink-0') ?>
                    <div><?= e((string) ($remoteError ?? t('hosting.unavailable'))) ?></div>
                </div>
            <?php else: ?>
                <p class="small text-secondary d-flex align-items-start gap-1">
                    <?= icon('info', 'mt-1 flex-shrink-0') ?>
                    <span><?= e(t('hosting.rules_on_node', ['node' => (string) ($hosted['node']['name'] ?? '')])) ?></span>
                </p>
                <?php if ($remoteReadonly): ?>
                    <div class="alert alert-secondary d-flex align-items-start gap-2 small">
                        <?= icon('info', 'mt-1 flex-shrink-0') ?><div><?= e(t('feature.readonly_note')) ?></div>
                    </div>
                    <fieldset disabled class="sv-readonly">
                <?php endif; ?>
                <?php if ($hostedRemoteTab === 'protected'): ?>
                    <?= View::partial('protected/panel', ['website' => $website, 'dirs' => $remoteData['dirs'],
                        'limit' => $remoteData['limit'], 'base' => $url . '/hosting/protected']) ?>
                <?php else: ?>
                    <?= View::partial('routing/panel', ['website' => $website, 'routing' => $remoteData,
                        'base' => $url . '/hosting/routing']) ?>
                <?php endif; ?>
                <?php if ($remoteReadonly): ?></fieldset><?php endif; ?>
            <?php endif; ?>
        </div>
    <?php elseif ($hostedDbActive): ?>
        <div class="tab-pane show active" id="sv-hosted-databases">
            <?= View::partial('databases/hosted', $hosted) ?>
            <?php if (($pg = \Sernuvio\Controllers\PostgresController::panel($website)) !== null): ?><?= View::partial('databases/postgres', ['pg' => $pg]) ?><?php endif; ?>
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
        <?= \Sernuvio\Core\Plugins::slot('website.overview', $website) ?>
        <?php ob_start(); ?>
            <div class="sv-site-card-side">
                <?php if ($screenshot !== null): ?>
                    <div class="mb-3">
                        <div class="sv-shot-detail">
                            <?= View::partial('partials/screenshot', [
                                'website' => $website,
                                'exists' => $screenshot['exists'],
                                'running' => $screenshot['running'],
                                'link' => false,
                            ]) ?>
                        </div>
                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mt-2">
                            <span class="small text-secondary">
                                <?php if ($screenshot['captured_at'] !== null): ?>
                                    <?= e(t('shot.captured', ['time' => $screenshot['captured_at']])) ?>
                                <?php elseif ($screenshot['running']): ?>
                                    <?= e(t('shot.running')) ?>
                                <?php else: ?>
                                    <?= e(t('shot.none')) ?>
                                <?php endif; ?>
                            </span>
                            <form method="post" action="/websites/<?= $id ?>/screenshot/refresh">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-sm sv-chip d-inline-flex align-items-center gap-1"
                                        title="<?= e(t('shot.refresh')) ?>"
                                        <?= $screenshot['available'] && !$screenshot['running'] ? '' : 'disabled' ?>>
                                    <?= icon('refresh') ?><span class="visually-hidden"><?= e(t('shot.refresh')) ?></span>
                                </button>
                            </form>
                        </div>
                        <?php if (!$screenshot['available']): ?>
                            <div class="alert alert-warning py-2 px-3 small mt-2 mb-0" role="alert">
                                <div class="fw-medium"><?= e(t('shot.no_browser')) ?></div>
                                <code class="sv-mono"><?= e((string) $screenshot['install_hint']) ?></code>
                            </div>
                        <?php elseif ($screenshot['error'] !== null): ?>
                            <details class="small mt-2">
                                <summary class="text-danger-emphasis"><?= e(t('shot.failed')) ?></summary>
                                <pre class="sv-output mt-2 mb-0"><?= e((string) $screenshot['error']) ?></pre>
                            </details>
                        <?php endif; ?>
                        <?php if ($isAdmin): ?>
                            <details class="small mt-2">
                                <summary class="text-secondary"><?= e(t('shot.path_label')) ?></summary>
                                <form method="post" action="/websites/<?= (int) $website['id'] ?>/screenshot/path"
                                      class="d-flex gap-2 mt-2">
                                    <?= csrf_field() ?>
                                    <input type="text" class="form-control form-control-sm sv-mono" name="path"
                                           aria-label="<?= e(t('shot.path_label')) ?>"
                                           value="<?= e((string) ($website['screenshot_path'] ?? '/')) ?>" maxlength="200"
                                           spellcheck="false" autocomplete="off">
                                    <button type="submit" class="btn btn-sm sv-chip"><?= e(t('shot.path_save')) ?></button>
                                </form>
                                <div class="form-text"><?= e(t('shot.path_hint')) ?></div>
                            </details>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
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
                    <dt><?= e(t('common.created_at')) ?></dt>
                    <dd><?= e(date('d.m.Y', (int) strtotime($website['created_at'] . ' UTC'))) ?></dd>
                </dl>
            </div>
        <?php $steckbrief = (string) ob_get_clean(); ?>
        <?php if ($hostedOnly): ?>
            <p class="small text-body-secondary"><?= e(t($website['status'] === 'active' ? 'hosting.feature_remote' : 'hosting.feature_pending')) ?></p>
        <?php endif; ?>
        <?= View::partial('websites/overview', [
            'website' => $website, 'url' => $url, 'tabs' => $tabs, 'usage' => $usage, 'uptime' => $uptime ?? null, 'backups' => $backups,
            'cert' => $cert, 'cron' => $cron, 'git' => $git, 'malware' => $malwareInfo ?? null, 'wpUpdates' => (int) ($wpSummary['updates'] ?? 0),
            'security' => $security, 'groups' => $groups, 'steckbrief' => $steckbrief,
            'statistik' => \Sernuvio\Core\Analytics::available() && (int) ($website['analytics_site_id'] ?? 0) > 0,
        ]) ?>
        <?= View::partial('websites/subdomains', ['website' => $website, 'subdomains' => $subdomains ?? [],
            'parent' => $subdomainParent ?? null, 'canAdd' => $canAddSubdomain ?? false]) ?>
    </div>

    <?php if (!$hostedOnly): ?>
    <!-- Zugänge -->
    <div class="tab-pane fade<?= $accessActive ? ' show active' : '' ?>" id="sv-access" role="tabpanel">
        <?php if ($isAdmin): ?>
            <?= View::partial('websites/isolation', ['website' => $website]) ?>
        <?php endif; ?>
        <?php
        $eigeneZugaenge = array_values(array_filter($credentials, static fn (array $z): bool => (int) $z['managed'] === 1));
        $andereZugaenge = array_values(array_filter($credentials, static fn (array $z): bool => (int) $z['managed'] !== 1));
        ?>
        <?php if ($isAdmin || $eigeneZugaenge !== [] || $darf('credentials')): ?>
            <?= View::partial('credentials/managed', ['website' => $website, 'accounts' => $eigeneZugaenge, 'canEdit' => \Sernuvio\Core\FeatureAccess::canOperate($website, 'credentials')]) ?>
        <?php endif; ?>
        <?php if ($andereZugaenge !== [] || !\Sernuvio\Core\FtpAccounts::ready()): ?>
        <?= View::partial('credentials/table', [
            'credentials' => $andereZugaenge,
            'showWebsite' => false,
            'returnTo' => 'website',
            'isAdmin' => $isAdmin,
        ]) ?>
        <?php endif; ?>

        <?php if ($isAdmin && !$isolated): ?>
            <div class="card mt-3">
                <div class="card-header bg-transparent fw-medium"><?= e(t('credentials.add_existing')) ?></div>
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
            <?php if (($pg = \Sernuvio\Controllers\PostgresController::panel($website)) !== null): ?><?= View::partial('databases/postgres', ['pg' => $pg]) ?><?php endif; ?>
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
            <?= View::partial('websites/security', ['security' => $security, 'tabs' => $tabs, 'url' => $url,
                'blocking' => \Sernuvio\Core\BotBlocker::settings($website),
                'canEdit' => \Sernuvio\Core\FeatureAccess::canOperate($website, 'robots'),
                'robots' => \Sernuvio\Core\RobotsTxt::settings($website), 'website' => $website,
                'maintenance' => \Sernuvio\Core\MaintenanceMode::settings($website),
                'managed' => (bool) $website['vhost_managed']]) ?>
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
            <?= \Sernuvio\Core\Plugins::slot('website.settings', $website) ?>
            <?php if (($securityHeaders ?? null) !== null): ?>
                <?= View::partial('websites/headers', ['website' => $website, 'headers' => $securityHeaders]) ?>
            <?php endif; ?>
            <?php if (($uptime['available'] ?? false) === true): ?>
                <?= View::partial('websites/uptime', ['website' => $website, 'uptime' => $uptime]) ?>
            <?php endif; ?>
            <?php if (($pageCache ?? null) !== null): ?>
                <?= View::partial('websites/cache', ['website' => $website, 'cache' => $pageCache]) ?>
            <?php endif; ?>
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
