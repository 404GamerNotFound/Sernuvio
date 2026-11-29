<?php
declare(strict_types=1);

use Sernuvio\Controllers\AccountController;
use Sernuvio\Controllers\PasswordResetController;
use Sernuvio\Controllers\AuthController;
use Sernuvio\Controllers\BackupController;
use Sernuvio\Controllers\BillingController;
use Sernuvio\Controllers\CheckoutController;
use Sernuvio\Controllers\AuditController;
use Sernuvio\Controllers\DnsController;
use Sernuvio\Controllers\MailController;
use Sernuvio\Controllers\CertController;
use Sernuvio\Controllers\ClusterLoginController;
use Sernuvio\Controllers\ClusterSetupController;
use Sernuvio\Controllers\CredentialController;
use Sernuvio\Controllers\CronController;
use Sernuvio\Controllers\DatabaseController;
use Sernuvio\Controllers\FileController;
use Sernuvio\Controllers\GitController;
use Sernuvio\Controllers\GitWebhookController;
use Sernuvio\Controllers\HostedWebsiteController;
use Sernuvio\Controllers\DashboardController;
use Sernuvio\Controllers\LanguageController;
use Sernuvio\Controllers\LogController;
use Sernuvio\Controllers\MonitorController;
use Sernuvio\Controllers\OpenIdController;
use Sernuvio\Controllers\DiscoveryController;
use Sernuvio\Controllers\PaymentWebhookController;
use Sernuvio\Controllers\PlanController;
use Sernuvio\Controllers\PhpSettingController;
use Sernuvio\Controllers\ProtectionController;
use Sernuvio\Controllers\RoutingController;
use Sernuvio\Controllers\QuotaController;
use Sernuvio\Controllers\ScreenshotController;
use Sernuvio\Controllers\ComposerController;
use Sernuvio\Controllers\GameServerController;
use Sernuvio\Controllers\GameOperationController;
use Sernuvio\Controllers\NotificationController;
use Sernuvio\Controllers\SecurityController;
use Sernuvio\Controllers\AnalyticsController;
use Sernuvio\Controllers\SqliteController;
use Sernuvio\Controllers\PythonController;
use Sernuvio\Controllers\TerminalController;
use Sernuvio\Controllers\SettingsController;
use Sernuvio\Controllers\SiteIsolationController;
use Sernuvio\Controllers\UpdateController;
use Sernuvio\Controllers\UserController;
use Sernuvio\Controllers\WebsiteController;
use Sernuvio\Controllers\WebsiteCopyController;
use Sernuvio\Controllers\WebsiteLoginController;
use Sernuvio\Controllers\WebsiteSyncController;

/**
 * Alle Routen der Anwendung.
 * auth: false  = ohne Anmeldung erreichbar
 * admin: true  = nur für die Rolle "admin"
 *
 * @var Sernuvio\Core\Router $router
 */

// Sprache
$router->get('/language/{locale}', [LanguageController::class, 'change'], auth: false);

// Anmeldung
$router->get('/login', [AuthController::class, 'showLogin'], auth: false);
$router->post('/login', [AuthController::class, 'login'], auth: false);
$router->get('/login/2fa', [AuthController::class, 'showSecondFactor'], auth: false);
$router->post('/login/2fa', [AuthController::class, 'verifySecondFactor'], auth: false);
$router->get('/password/forgot', [PasswordResetController::class, 'forgot'], auth: false);
$router->post('/password/forgot', [PasswordResetController::class, 'sendLink'], auth: false);
$router->get('/password/reset', [PasswordResetController::class, 'reset'], auth: false);
$router->post('/password/reset', [PasswordResetController::class, 'save'], auth: false);
$router->post('/logout', [AuthController::class, 'logout']);
$router->post('/cluster-login/start', [ClusterLoginController::class, 'start'], auth: false);
$router->get('/cluster-login/authorize', [ClusterLoginController::class, 'authorize'], auth: false);
$router->post('/cluster-login/authorize', [ClusterLoginController::class, 'approve'], auth: false);
$router->get('/cluster-login/complete', [ClusterLoginController::class, 'callback'], auth: false);
$router->post('/cluster-login/complete', [ClusterLoginController::class, 'complete'], auth: false);

// Anmeldestelle für die Webseiten (OpenID Connect).
//
// Hier rufen Webseiten und ihre Besucher, nicht die Oberfläche. /oauth/token
// ruft der Server der Webseite und weist sich mit Kennung und Geheimnis aus;
// ein Sitzungsmerkmal gegen fremde Formulare kann er nicht mitbringen und
// braucht er nicht.
$router->get('/.well-known/openid-configuration', [OpenIdController::class, 'discovery'], auth: false);
$router->get('/oauth/jwks', [OpenIdController::class, 'jwks'], auth: false);
$router->get('/oauth/authorize', [OpenIdController::class, 'authorize'], auth: false);
$router->post('/oauth/authorize/approve', [OpenIdController::class, 'approve']);
$router->post('/oauth/token', [OpenIdController::class, 'token'], auth: false, csrf: false);
$router->get('/oauth/userinfo', [OpenIdController::class, 'userinfo'], auth: false);

// Eigenes Konto
$router->get('/account', [AccountController::class, 'show']);
$router->post('/account/profile', [AccountController::class, 'updateProfile']);
$router->post('/account/password', [AccountController::class, 'updatePassword']);
$router->post('/account/email', [AccountController::class, 'updateEmail']);
$router->post('/account/2fa/start', [AccountController::class, 'twoFactorStart']);
$router->post('/account/2fa/enable', [AccountController::class, 'twoFactorEnable']);
$router->post('/account/2fa/disable', [AccountController::class, 'twoFactorDisable']);
$router->post('/account/sessions/revoke-others', [AccountController::class, 'revokeOthers']);
$router->post('/account/sessions/{session}/revoke', [AccountController::class, 'revokeSession']);

// Übersicht
$router->get('/', [DashboardController::class, 'index']);

// Webseiten
$router->get('/websites', [WebsiteController::class, 'index']);
$router->post('/websites', [WebsiteController::class, 'store']);

// Bestehende Webseiten des Servers finden und übernehmen. Muss vor
// /websites/{id} stehen: der Platzhalter passt auch auf "discover".
$router->get('/websites/discover', [DiscoveryController::class, 'index'], admin: true);
$router->post('/websites/discover', [DiscoveryController::class, 'import'], admin: true);

$router->get('/websites/{id}', [WebsiteController::class, 'show']);
$router->get('/websites/{id}/copy', [WebsiteCopyController::class, 'show'], admin: true);
$router->post('/websites/{id}/copy', [WebsiteCopyController::class, 'store'], admin: true);
$router->post('/websites/{id}/hosting/retry', [HostedWebsiteController::class, 'retry']);
$router->post('/websites/{id}/hosting/delete', [HostedWebsiteController::class, 'destroy']);
$router->post('/websites/{id}/hosting/databases', [HostedWebsiteController::class, 'database']);
$router->post('/websites/{id}/hosting/files', [HostedWebsiteController::class, 'mutate']);
$router->get('/websites/{id}/hosting/download', [HostedWebsiteController::class, 'download']);
$router->post('/websites/{id}/isolation', [SiteIsolationController::class, 'enable'], admin: true);
$router->post('/websites/{id}/isolation/keys', [SiteIsolationController::class, 'grant'], admin: true);
$router->post('/websites/{id}/isolation/keys/revoke', [SiteIsolationController::class, 'revoke'], admin: true);
$router->post('/websites/{id}/settings', [WebsiteController::class, 'updateSettings'], admin: true);
$router->post('/websites/{id}/php-runtime', [WebsiteController::class, 'updatePhp'], admin: true);
$router->post('/websites/{id}/owner', [WebsiteController::class, 'updateOwner'], admin: true);
$router->post('/websites/{id}/cms/retry', [WebsiteController::class, 'retryCms']);
$router->post('/websites/{id}/servers', [WebsiteController::class, 'updateServers'], admin: true);
$router->post('/websites/{id}/sync', [WebsiteSyncController::class, 'updateWebsite'], admin: true);
$router->post('/websites/mirrors/{source}/sync', [WebsiteSyncController::class, 'runMirror'], admin: true);
$router->post('/websites/{id}/sync/mirror', [WebsiteSyncController::class, 'updateMirror'], admin: true);
$router->post('/websites/{id}/vhost/write', [WebsiteController::class, 'vhostWrite'], admin: true);
$router->post('/websites/{id}/vhost/apply', [WebsiteController::class, 'vhostApply'], admin: true);
$router->post('/websites/{id}/vhost/manage', [WebsiteController::class, 'vhostManage'], admin: true);
$router->post('/websites/{id}/delete', [WebsiteController::class, 'destroy'], admin: true);

// Zertifikate
// Diese sechs Gruppen tragen kein `admin: true` mehr. Die Prüfung sitzt
// stattdessen im Controller, in `FeatureAccess::canOperate()`: dort ist
// beides bekannt, wer fragt und worüber — an der Route nur das eine. Ein
// Kunde erreicht damit genau seine eigene Webseite und nur, wenn die
// Funktion für sein Konto freigeschaltet ist.
$router->post('/websites/{id}/ssl/check', [CertController::class, 'check']);
$router->post('/websites/{id}/ssl/prepare', [CertController::class, 'prepare']);
$router->post('/websites/{id}/ssl/request', [CertController::class, 'request']);
$router->post('/websites/{id}/ssl/wildcard', [CertController::class, 'requestWildcard']);
$router->post('/websites/{id}/ssl/renew', [CertController::class, 'renew']);
$router->post('/websites/{id}/ssl/activate', [CertController::class, 'activate']);

// Dateimanager: erreichbar für alle, die die Webseite sehen dürfen
$router->get('/websites/{id}/files', [FileController::class, 'index']);
$router->get('/websites/{id}/files/download', [FileController::class, 'download']);
$router->get('/websites/{id}/files/edit', [FileController::class, 'edit']);
$router->post('/websites/{id}/files/save', [FileController::class, 'save']);
$router->post('/websites/{id}/files/upload', [FileController::class, 'upload']);
$router->post('/websites/{id}/files/create', [FileController::class, 'create']);
$router->post('/websites/{id}/files/rename', [FileController::class, 'rename']);
$router->post('/websites/{id}/files/delete', [FileController::class, 'delete']);

// Datenbanken
$router->post('/websites/{id}/databases', [DatabaseController::class, 'store'], admin: true);
$router->post('/websites/{id}/sqlite-databases', [DatabaseController::class, 'storeSqlite'], admin: true);
// SQLite-Dateien ansehen und bearbeiten (wie phpMyAdmin), herunterladen, löschen
$router->get('/websites/{id}/sqlite/{db}', [SqliteController::class, 'show'], admin: true);
$router->get('/websites/{id}/sqlite/{db}/download', [SqliteController::class, 'download'], admin: true);
$router->post('/websites/{id}/sqlite/{db}/query', [SqliteController::class, 'query'], admin: true);
$router->post('/websites/{id}/sqlite/{db}/row', [SqliteController::class, 'saveRow'], admin: true);
$router->post('/websites/{id}/sqlite/{db}/row/delete', [SqliteController::class, 'deleteRow'], admin: true);
$router->post('/websites/{id}/sqlite/{db}/delete', [SqliteController::class, 'destroy'], admin: true);
$router->post('/databases/{id}/phpmyadmin', [DatabaseController::class, 'phpMyAdmin'], admin: true);
$router->get('/databases/{id}/export', [DatabaseController::class, 'export'], admin: true);
$router->post('/databases/{id}/import', [DatabaseController::class, 'import'], admin: true);
$router->post('/databases/{id}/delete', [DatabaseController::class, 'destroy'], admin: true);
$router->post('/databases/{id}/users', [DatabaseController::class, 'storeUser'], admin: true);
$router->post('/databases/users/{userId}/reveal', [DatabaseController::class, 'reveal'], admin: true);
$router->post('/databases/users/{userId}/connection', [DatabaseController::class, 'connection'], admin: true);
$router->post('/databases/users/{userId}/password', [DatabaseController::class, 'resetPassword'], admin: true);
$router->post('/databases/users/{userId}/delete', [DatabaseController::class, 'destroyUser'], admin: true);

// Protokolle. Wie der Dateimanager auch für zugeordnete Benutzer.
$router->get('/websites/{id}/logs', [LogController::class, 'index']);
$router->get('/websites/{id}/logs/tail', [LogController::class, 'tail']);
$router->get('/websites/{id}/logs/stats', [LogController::class, 'stats']);
$router->get('/websites/{id}/logs/rotated', [LogController::class, 'download']);
$router->post('/websites/{id}/logs/clear', [LogController::class, 'clear']);

// Vorschaubilder der Webseiten
$router->get('/websites/{id}/screenshot', [ScreenshotController::class, 'show']);
$router->post('/websites/{id}/screenshot/refresh', [ScreenshotController::class, 'refresh']);
$router->post('/websites/{id}/screenshot/path', [ScreenshotController::class, 'path'], admin: true);

// Geplante Aufgaben. Wie der Dateimanager auch für zugeordnete Benutzer.
$router->get('/cron', [CronController::class, 'overview']);
$router->get('/cron/describe', [CronController::class, 'describe']);
$router->post('/websites/{id}/cron', [CronController::class, 'store']);
$router->get('/websites/{id}/cron/{task}/runs', [CronController::class, 'runs']);
$router->post('/websites/{id}/cron/{task}', [CronController::class, 'update']);
$router->post('/websites/{id}/cron/{task}/toggle', [CronController::class, 'toggle']);
$router->post('/websites/{id}/cron/{task}/run', [CronController::class, 'run']);
$router->post('/websites/{id}/cron/{task}/delete', [CronController::class, 'destroy']);

// Git: von einem entfernten Repository holen und veröffentlichen
$router->post('/websites/{id}/git', [GitController::class, 'save']);
$router->post('/websites/{id}/git/key', [GitController::class, 'newKey']);
$router->post('/websites/{id}/git/probe', [GitController::class, 'probe']);
$router->post('/websites/{id}/git/pull', [GitController::class, 'pull']);
$router->post('/websites/{id}/git/fetch', [GitController::class, 'fetch']);
$router->post('/websites/{id}/git/deploy', [GitController::class, 'deploy']);
$router->post('/websites/{id}/git/delete', [GitController::class, 'destroy']);
$router->post('/websites/{id}/git/webhook', [GitController::class, 'webhook']);
$router->post('/websites/{id}/git/composer', [GitController::class, 'composer']);
$router->post('/hooks/git/{id}', [GitWebhookController::class, 'receive'], auth: false, csrf: false);

// PHP-Einstellungen je Webseite
$router->post('/websites/{id}/php', [PhpSettingController::class, 'save']);
$router->post('/websites/{id}/php/reset', [PhpSettingController::class, 'reset']);

// Geschützte Verzeichnisse: jede Änderung fasst die Webserver-Konfiguration an
$router->post('/websites/{id}/protected', [ProtectionController::class, 'store']);
$router->post('/websites/{id}/protected/{dir}', [ProtectionController::class, 'update']);
$router->post('/websites/{id}/protected/{dir}/delete', [ProtectionController::class, 'destroy']);
$router->post('/websites/{id}/protected/{dir}/users', [ProtectionController::class, 'addUser']);
$router->post('/websites/{id}/protected/{dir}/users/{user}/password', [ProtectionController::class, 'password']);
$router->post('/websites/{id}/protected/{dir}/users/{user}/delete', [ProtectionController::class, 'destroyUser']);

// Weiterleitungen und Hotlink-Schutz: nur Administratoren, jede Änderung
// schreibt die Webserver-Konfiguration neu
$router->post('/websites/{id}/routing/redirects', [RoutingController::class, 'storeRedirect'], true, true);
$router->post('/websites/{id}/routing/redirects/{redirect}/delete', [RoutingController::class, 'destroyRedirect'], true, true);
$router->post('/websites/{id}/routing/hotlink', [RoutingController::class, 'saveHotlink'], true, true);
$router->post('/websites/{id}/routing/error-pages/{code}', [RoutingController::class, 'saveErrorPage'], true, true);
$router->post('/websites/{id}/routing/error-pages/{code}/delete', [RoutingController::class, 'deleteErrorPage'], true, true);

// Anmeldedienst je Webseite: wer ihn einrichtet, entscheidet über fremde Konten
$router->post('/websites/{id}/login-server', [WebsiteLoginController::class, 'store']);
$router->post('/websites/{id}/login-server/update', [WebsiteLoginController::class, 'update']);
$router->post('/websites/{id}/login-server/secret', [WebsiteLoginController::class, 'secret']);
$router->post('/websites/{id}/login-server/revoke', [WebsiteLoginController::class, 'revoke']);
$router->post('/websites/{id}/login-server/delete', [WebsiteLoginController::class, 'destroy']);

// Quoten je Webseite: nur Administratoren setzen Grenzen
$router->post('/websites/{id}/quotas', [QuotaController::class, 'save'], admin: true);
$router->post('/websites/{id}/quotas/measure', [QuotaController::class, 'measure'], admin: true);

// Sicherungen: nur für Administratoren, sie enthalten Dateien und Datenbanken
$router->post('/websites/{id}/backups', [BackupController::class, 'create']);
$router->post('/websites/{id}/backups/schedule', [BackupController::class, 'schedule']);
$router->post('/websites/{id}/backups/copy', [BackupController::class, 'copy'], admin: true);
$router->post('/websites/{id}/backups/remote', [BackupController::class, 'remote'], admin: true);
$router->get('/websites/{id}/backups/{backup}/download', [BackupController::class, 'download']);
$router->post('/websites/{id}/backups/{backup}/restore', [BackupController::class, 'restore']);
$router->post('/websites/{id}/backups/{backup}/delete', [BackupController::class, 'destroy']);

// FTP- und SSH-Zugänge
$router->get('/credentials', [CredentialController::class, 'index']);
$router->post('/credentials', [CredentialController::class, 'store'], admin: true);
$router->post('/credentials/{id}/reveal', [CredentialController::class, 'reveal']);
$router->post('/credentials/{id}/update', [CredentialController::class, 'update'], admin: true);
$router->post('/credentials/{id}/delete', [CredentialController::class, 'destroy'], admin: true);

// Leistung des Servers
$router->get('/monitor', [MonitorController::class, 'index'], admin: true);
$router->post('/monitor/sample', [MonitorController::class, 'sample'], admin: true);

// Einstellungen
$router->get('/settings/system', [SettingsController::class, 'system'], admin: true);
$router->get('/settings/system/cluster', [ClusterSetupController::class, 'show'], admin: true);
$router->post('/settings/system/cluster', [ClusterSetupController::class, 'save'], admin: true);
$router->get('/settings/system/sync', [WebsiteSyncController::class, 'show'], admin: true);
$router->get('/games', [GameServerController::class, 'index']);
$router->post('/games/settings', [GameServerController::class, 'saveSettings'], admin: true);
$router->post('/games/test', [GameServerController::class, 'test'], admin: true);
$router->post('/games/create', [GameServerController::class, 'store']);
$router->post('/games/retry', [GameServerController::class, 'retry']);
$router->get('/games/{id}', [GameOperationController::class, 'show']);
$router->get('/games/{id}/status', [GameOperationController::class, 'status']);
$router->post('/games/{id}/websocket', [GameOperationController::class, 'websocket']);
$router->post('/games/{id}/power', [GameOperationController::class, 'power']);
$router->post('/games/{id}/command', [GameOperationController::class, 'command']);
$router->post('/games/{id}/files', [GameOperationController::class, 'files']);
$router->post('/games/{id}/backup', [GameOperationController::class, 'backup']);
$router->post('/games/{id}/variable', [GameOperationController::class, 'variable']);
$router->post('/games/{id}/network', [GameOperationController::class, 'network'], admin: true);
$router->post('/games/{id}/schedule', [GameOperationController::class, 'schedule']);
$router->post('/games/{id}/settings', [GameOperationController::class, 'settings']);
$router->post('/games/{id}/delete', [GameOperationController::class, 'destroy']);
$router->post('/games/{id}/download', [GameOperationController::class, 'download']);
$router->get('/settings/system/notifications', [NotificationController::class, 'show'], admin: true);
$router->get('/settings/system/security', [SecurityController::class, 'show'], admin: true);
$router->get('/analytics-login', [AnalyticsController::class, 'login']);
$router->get('/settings/system/analytics', [AnalyticsController::class, 'settings'], admin: true);
$router->post('/settings/system/analytics/sync', [AnalyticsController::class, 'sync'], admin: true);
$router->get('/websites/{id}/statistik', [AnalyticsController::class, 'website']);
$router->post('/settings/system/security', [SecurityController::class, 'save'], admin: true);
$router->post('/settings/system/notifications', [NotificationController::class, 'save'], admin: true);
$router->post('/settings/system/notifications/test', [NotificationController::class, 'test'], admin: true);
$router->post('/settings/system/sync', [WebsiteSyncController::class, 'addServer'], admin: true);
// Pakete des Servers aktualisieren
$router->post('/settings/system/composer', [SettingsController::class, 'provisionComposer'], admin: true);

$router->get('/settings/update', [UpdateController::class, 'show'], admin: true);
$router->post('/settings/update/check', [UpdateController::class, 'check'], admin: true);
$router->post('/settings/update/upgrade', [UpdateController::class, 'upgrade'], admin: true);

$router->get('/settings/php', [SettingsController::class, 'php'], admin: true);
$router->post('/settings/php/install', [SettingsController::class, 'installPhp'], admin: true);

// Benutzer und Zuordnung von Zugängen
// --- Pakete -----------------------------------------------------------------
// Benannte Kontingente für Benutzerkonten. Siehe AGENTS.md, Abschnitt Pakete.
$router->get('/plans', [PlanController::class, 'index'], admin: true);
$router->post('/plans', [PlanController::class, 'store'], admin: true);
$router->get('/plans/{id}', [PlanController::class, 'edit'], admin: true);
$router->post('/plans/{id}', [PlanController::class, 'update'], admin: true);
$router->post('/plans/{id}/delete', [PlanController::class, 'destroy'], admin: true);

$router->get('/ereignisse', [AuditController::class, 'index'], admin: true);

// DNS und Mail auf dem eigenen Server. Nur für Administratoren.
$router->get('/dns', [DnsController::class, 'index']);
$router->post('/dns/zones', [DnsController::class, 'createZone']);
$router->post('/dns/zones/delete', [DnsController::class, 'deleteZone']);
$router->post('/dns/records', [DnsController::class, 'addRecord']);
$router->post('/dns/records/delete', [DnsController::class, 'deleteRecord']);
$router->post('/dns/vorlagen', [DnsController::class, 'applyTemplates']);

$router->get('/mail', [MailController::class, 'index']);
$router->get('/mail/dkim-status', [MailController::class, 'dkimStatus']);
$router->post('/mail/domains', [MailController::class, 'addDomain']);
$router->post('/mail/domains/delete', [MailController::class, 'deleteDomain']);
$router->post('/mail/domains/settings', [MailController::class, 'updateDomain']);
$router->post('/mail/accounts', [MailController::class, 'addAccount']);
$router->post('/mail/accounts/delete', [MailController::class, 'deleteAccount']);
$router->post('/mail/accounts/vacation', [MailController::class, 'updateVacation']);
$router->post('/mail/accounts/settings', [MailController::class, 'updateMailbox']);
$router->post('/mail/aliases', [MailController::class, 'addAlias']);
$router->post('/mail/aliases/delete', [MailController::class, 'deleteAlias']);
$router->get('/users', [UserController::class, 'index'], admin: true);
$router->post('/users', [UserController::class, 'store'], admin: true);
$router->get('/users/{id}', [UserController::class, 'show'], admin: true);
$router->post('/users/{id}/password', [UserController::class, 'resetPassword'], admin: true);
$router->post('/users/{id}/delete', [UserController::class, 'destroy'], admin: true);
$router->post('/users/{id}/plan', [UserController::class, 'assignPlan'], admin: true);
$router->post('/users/{id}/features', [UserController::class, 'assignFeatures'], admin: true);
$router->post('/users/{id}/game-limits', [UserController::class, 'assignGameLimits'], admin: true);
$router->post('/users/{id}/mail-limits', [UserController::class, 'assignMailLimits'], admin: true);

// --- Verträge und Rechnungen ------------------------------------------------
// Alles Administratorensache. Siehe AGENTS.md, Abschnitt Preise und Zahlungen.
$router->post('/users/{id}/subscription', [BillingController::class, 'subscribe'], admin: true);
$router->post('/users/{id}/subscription/cancel', [BillingController::class, 'cancel'], admin: true);
$router->post('/users/{id}/subscription/resume', [BillingController::class, 'resume'], admin: true);
$router->post('/users/{id}/invoices', [BillingController::class, 'invoice'], admin: true);
$router->post('/invoices/{id}/settle', [BillingController::class, 'settle'], admin: true);
$router->post('/invoices/{id}/void', [BillingController::class, 'void'], admin: true);

// Composer. Wie das Terminal eine Funktion, die wirklich Ausführung gewährt —
// deshalb kein admin: true, und deshalb prüft der Controller bei jedem Abruf
// neu. Der Code läuft als Konto der Webseite, nicht als Panel-Benutzer.
$router->get('/websites/{id}/python', [PythonController::class, 'show']);
$router->get('/websites/{id}/python/status', [PythonController::class, 'status']);
$router->post('/websites/{id}/python/run', [PythonController::class, 'run']);
$router->post('/websites/{id}/python/forget', [PythonController::class, 'forget']);

$router->get('/websites/{id}/composer', [ComposerController::class, 'show']);
$router->get('/websites/{id}/composer/status', [ComposerController::class, 'status']);
$router->post('/websites/{id}/composer/run', [ComposerController::class, 'run']);
$router->post('/websites/{id}/composer/forget', [ComposerController::class, 'forget']);

// Das Web-Terminal.
//
// Die einzige zuschaltbare Funktion, die wirklich Ausführung gewährt. Deshalb
// steht hier kein admin: true an den Webseitenrouten — und deshalb prüft der
// Controller bei *jedem* Abruf neu, ob die Webseite dem angemeldeten Konto
// gehört und die Funktion noch frei ist. Siehe src/Core/Terminal.php.
$router->get('/websites/{id}/terminal', [TerminalController::class, 'website']);
$router->post('/websites/{id}/terminal/open', [TerminalController::class, 'openWebsite']);

// Die Servershell ist nicht Teil der Freischaltung und wird es nie: sie läuft
// ohne Jail. Nur Administrator.
$router->get('/terminal', [TerminalController::class, 'admin'], admin: true);
$router->post('/terminal/open', [TerminalController::class, 'openAdmin'], admin: true);

// Laufende Sitzungen. Die Kennung in der Adresse beweist nichts; sie wird
// gegen das angemeldete Konto gehalten.
$router->get('/terminal/{token}/output', [TerminalController::class, 'output']);
$router->post('/terminal/{token}/input', [TerminalController::class, 'input']);
$router->post('/terminal/{token}/close', [TerminalController::class, 'close']);

// Der Weg, auf dem ein Kunde seine eigene Rechnung bezahlt. Kein admin: true —
// das ist die einzige Ecke der Abrechnung, die dem Kunden selbst gehört. Die
// Prüfung, dass die Rechnung ihm gehört, steht im Controller; eine Route kann
// das nicht leisten.
$router->get('/billing', [CheckoutController::class, 'mine']);
$router->post('/billing/invoices/{id}/pay', [CheckoutController::class, 'start']);

// Rückkehr vom Anbieter. Zwei Dinge dazu:
//   - Es sind GET-Routen ohne CSRF-Marke, weil der Anbieter die Adresse
//     aufruft und keine Marke kennt. Unbedenklich, weil hier nichts gebucht
//     wird — die Seiten zeigen nur den Stand an.
//   - Die Anmeldung überlebt den Umweg: das Sitzungs-Cookie steht auf
//     SameSite=Lax, und das erlaubt es bei einem Seitenwechsel per GET.
//     Stünde es auf Strict, käme der Kunde abgemeldet zurück.
$router->get('/billing/invoices/{id}/return', [CheckoutController::class, 'done']);
$router->get('/billing/invoices/{id}/abort', [CheckoutController::class, 'abort']);

// Meldungen der Zahlungsanbieter. Kein Login, kein CSRF — die Echtheit hängt
// an der Signatur des Anbieters, die der jeweilige Gateway selbst prüft.
$router->post('/payments/webhook/{provider}', [PaymentWebhookController::class, 'receive'],
    auth: false, csrf: false);
$router->post('/users/{id}/hosting-server', [UserController::class, 'assignHostingServer'], admin: true);
$router->post('/users/{id}/access', [UserController::class, 'grantAccess'], admin: true);
$router->post('/users/{id}/access/{credentialId}/revoke', [UserController::class, 'revokeAccess'], admin: true);
