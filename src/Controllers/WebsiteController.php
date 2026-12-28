<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Waf;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\FpmPool;
use Sernuvio\Core\ComposerManager;
use Sernuvio\Core\PythonManager;
use Sernuvio\Core\HostedSite;
use PDOException;
use RuntimeException;
use Sernuvio\Core\AcmeCheck;
use Sernuvio\Core\App;
use Sernuvio\Core\Auth;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\ClusterRuntime;
use Sernuvio\Core\ClusterServers;
use Sernuvio\Core\CmsCatalog;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\Database;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\NodeApps;
use Sernuvio\Core\PhpApp;
use Sernuvio\Core\Plugins;
use Sernuvio\Plugin\Refused;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\WordPress;
use Sernuvio\Core\PhpSettings;
use Sernuvio\Core\ProtectionManager;
use Sernuvio\Core\RoutingManager;
use Sernuvio\Core\QuotaManager;
use Sernuvio\Core\CertManager;
use Sernuvio\Core\DiscoveryManager;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\Flash;
use Sernuvio\Core\CronExpression;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\Input;
use Sernuvio\Core\MysqlManager;
use Sernuvio\Core\PhpManager;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\View;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\VhostTakeover;
use Sernuvio\Core\WebsiteRemoval;
use Sernuvio\Core\WebsiteSync;
use Sernuvio\Core\WebsiteLogin;
use Sernuvio\Core\WebsiteSqlite;
use Sernuvio\Core\WebsiteSecurity;
use Sernuvio\Core\PhpReleases;
use Sernuvio\Repositories\TwoFactorRepository;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\PhpSettingRepository;
use Sernuvio\Repositories\ProtectionRepository;
use Sernuvio\Repositories\UsageRepository;
use Sernuvio\Repositories\CredentialRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Sernuvio\Repositories\WebsiteMirrorRepository;
use Sernuvio\Repositories\WebsiteServerRepository;
use Sernuvio\Repositories\WebsiteSyncRepository;
use Throwable;

final class WebsiteController
{
    public const STATUSES = ['active', 'suspended'];
    /** Längste erlaubte Bezeichnung einer Webseite, in Zeichen. */
    private const MAX_NAME_LENGTH = 100;

    public function index(array $params = []): void
    {
        $repository = new WebsiteRepository();
        $isAdmin = Auth::isAdmin();
        $websites = $isAdmin ? $repository->all() : $repository->allForUser((int) Auth::id());
        // Unterdomains direkt hinter ihre Hauptdomain (Core\Subdomains)
        $websites = \Sernuvio\Core\Subdomains::order($websites);
        $mirrorStates = $isAdmin ? (new WebsiteMirrorRepository())->all() : [];

        // Zustand des Vorschaubilds je Webseite. Kostet nur ein stat je Datei.
        if (ScreenshotManager::isEnabled()) {
            $shots = new ScreenshotManager();

            foreach ($websites as $index => $website) {
                $websites[$index]['has_screenshot'] = $shots->exists((int) $website['id']);
                $websites[$index]['screenshot_running'] = $shots->isRunning((int) $website['id']);
            }
        }

        // Belegung je Webseite: eine Abfrage, kein Durchzählen — die Zahlen
        // stehen schon gemessen in der Datenbank.
        if (QuotaManager::isEnabled()) {
            $quoten = new QuotaManager();
            $gemessen = [];

            foreach ((new UsageRepository())->all() as $zeile) {
                $gemessen[(int) $zeile['id']] = $zeile;
            }

            foreach ($websites as $index => $website) {
                $zeile = $gemessen[(int) $website['id']] ?? null;
                $grenze = $quoten->limits($website)['disk'];
                $belegt = (int) ($zeile['disk_bytes'] ?? 0);

                $websites[$index]['disk_bytes'] = $belegt;
                $websites[$index]['disk_limit'] = $grenze;
                $websites[$index]['disk_percent'] = $grenze > 0
                    ? min(100.0, round($belegt / $grenze * 100, 1))
                    : null;
            }
        }

        View::render('websites/index', [
            'canCreate' => $isAdmin || (new PlanManager())->planOf(Auth::user() ?? []) !== null,
            'accounts' => Auth::isAdmin() ? (new UserRepository())->allWithoutAdmins() : [],
            'title' => t('websites.title'),
            'breadcrumb' => [['label' => t('websites.title')]],
            'websites' => $websites,
            'mirrors' => $isAdmin ? WebsiteSync::received() : [],
            'mirrorStates' => $mirrorStates,
            'editableMirrors' => array_column(array_filter($mirrorStates, static fn (array $row): bool => $row['website_id'] !== null),
                null, 'website_id'),
            'quotasEnabled' => QuotaManager::isEnabled(),
            'discoveryEnabled' => DiscoveryManager::isEnabled(),
            'screenshotsEnabled' => ScreenshotManager::isEnabled(),
            'vhostRoot' => rtrim((string) \Sernuvio\Core\App::config('hosting.vhost_root', ''), '/'),
            'docrootSuffix' => trim((string) \Sernuvio\Core\App::config('hosting.docroot_suffix', ''), '/'),
            'allowCustomDocroot' => $isAdmin && Hosting::allowsCustomDocumentRoot(),
            'cmsAvailable' => $isAdmin ? CmsInstaller::ready() : ((int) (Auth::user()['hosting_server_id'] ?? 0) > 0
                || CmsInstaller::availableForHosted() ? ['wordpress'] : []),
        ]);
    }

    public function show(array $params = []): void
    {
        $website = $this->findVisible((int) ($params['id'] ?? 0));
        if ($website === null) {
            $this->notFound();

            return;
        }
        $hosted = null;
        $hostedOnly = HostedSite::needsRemoteView($website);
        $id = (int) $website['id'];
        $isAdmin = Auth::isAdmin();
        if (HostedSite::validKey($website['hosting_key'] ?? null) && ($isAdmin || (int) $website['owner_id'] === Auth::id())) {
            $hosted = (new HostedWebsiteController())->detail($website);
        }
        if ($hostedOnly) {
            if ($hosted === null) {
                $this->notFound();
                return;
            }
            View::render('websites/show', [
                'title' => (string) $website['name'],
                'breadcrumb' => [
                    ['label' => t('websites.title'), 'url' => '/websites'],
                    ['label' => (string) $website['name']],
                ],
                'website' => $website, 'hosted' => $hosted, 'hostedOnly' => true,
                'uptime' => $website['status'] === 'active' && \Sernuvio\Core\UptimeMonitor::isEnabled() ? \Sernuvio\Core\UptimeMonitor::summary($website) : null,
                'composerReady' => $website['status'] === 'active' && ComposerManager::isRemote($website)
                    && ComposerManager::allowedOnWebsite($website),
                'composerReason' => ComposerManager::unavailableReason($website),
                'pythonReady' => $website['status'] === 'active' && PythonManager::isRemote($website)
                    && PythonManager::allowedOnWebsite($website),
                'pythonReason' => PythonManager::unavailableReason($website),
                'nodeReady' => $website['status'] === 'active' && NodeApps::isRemote($website)
                    && NodeApps::allowedOnWebsite($website),
                'nodeReason' => NodeApps::unavailableReason($website),
                'subdomains' => \Sernuvio\Core\Subdomains::childrenOf($website, $isAdmin),
                'subdomainParent' => \Sernuvio\Core\Subdomains::parentOf($website),
                'canAddSubdomain' => \Sernuvio\Core\Subdomains::canAdd($website) && $website['status'] === 'active',
            ]);
            return;
        }

        $credentials = new CredentialRepository();

        // Auswahl der PHP-Versionen: was auf dem Server liegt, plus die in der
        // Konfiguration angebotenen. So wird aus dem Ratefeld eine echte Auswahl.
        $phpVersions = [];
        $current = (string) $website['php_version'];
        try {
            $php = new PhpManager();
            $installed = $php->installedVersions();
            foreach (array_values(array_unique(array_merge($installed, $php->offeredVersions()))) as $version) {
                $phpVersions[$version] = in_array($version, $installed, true);
            }
        } catch (RuntimeException) {
            $installed = [];
        }

        // Eine gespeicherte Version, die wir nicht kennen, trotzdem anbieten
        if ($current !== '' && !array_key_exists($current, $phpVersions)) {
            $phpVersions[$current] = false;
        }

        uksort($phpVersions, 'version_compare');

        // Die Konfiguration sehen nur Administratoren; sie enthält Serverinterna.
        $vhost = null;
        if ($isAdmin) {
            $manager = new VhostManager();
            try {
                $vhost = [
                    'config' => $manager->render($website),
                    'status' => $manager->status($website),
                    'certificate' => $manager->certificateState($website),
                    'socket' => $manager->fpmSocketState($website),
                    'error' => null,
                ];
            } catch (RuntimeException $exception) {
                $vhost = [
                    'config' => '',
                    'status' => VhostManager::STATUS_MISSING,
                    'certificate' => ['state' => 'off', 'path' => ''],
                    'socket' => ['state' => 'unknown', 'path' => ''],
                    'error' => $exception->getMessage(),
                ];
            }
        }

        // Zuschaltbare Funktionen. Ein Besitzer, dem eine Funktion freigeschaltet
        // ist, bekommt dieselben Daten wie der Administrator — aber nur zum
        // Ansehen: die schreibenden Routen bleiben alle admin: true.
        $sicht = static fn (string $feature): bool
            => $isAdmin || FeatureAccess::onWebsite($website, $feature);

        // Zertifikatslage
        $cert = null;
        if ($sicht('tls') && CertManager::isEnabled()) {
            $manager = new CertManager();
            $domain = (string) $website['domain'];
            $needed = array_merge([$domain], Hosting::parseAliases((string) $website['aliases'], $domain));
            $status = $manager->status($domain);
            $check = $_SESSION['acme_check'] ?? [];

            $cert = [
                'status' => $status,
                'needed' => $needed,
                'covers' => $manager->covers($status, $needed),
                'jobs' => $manager->jobs($domain),
                'busy' => $manager->hasUnfinishedJob($domain),
                'root_allowed' => AcmeCheck::rootAllowed(AcmeCheck::webroot($website)),
                'http_checks' => ($check['website_id'] ?? null) === $id && ($check['names'] ?? []) === $needed
                    && ($check['root'] ?? '') === AcmeCheck::webroot($website) && ($check['checked_at'] ?? 0) >= time() - 900
                    ? $check['checks'] : [],
            ];
        }

        // Datenbanken dieser Webseite, angereichert um den Zustand im MySQL-Server
        $databases = [];
        $mysqlError = null;
        if ($isAdmin && MysqlManager::isEnabled()) {
            $repository = new DatabaseRepository();
            $mysql = new MysqlManager();
            $mysqlError = $mysql->check();

            $zeilen = $repository->forWebsite($id);

            // Einmal für alle fragen statt zweimal je Datenbank. Das bringt
            // nebenbei Tabellenzahl und Zeichensatz mit, die vorher fehlten.
            $stand = [];
            if ($mysqlError === null) {
                $stand = $mysql->overview(array_map(
                    static fn (array $zeile): string => (string) $zeile['name'],
                    $zeilen
                ));
            }

            foreach ($zeilen as $row) {
                $name = (string) $row['name'];
                $werte = $stand[$name] ?? ['exists' => true, 'size' => null, 'tables' => 0, 'charset' => '', 'collation' => ''];
                $size = $werte['size'];

                $row['users'] = $repository->users((int) $row['id']);
                $row['exists'] = (bool) $werte['exists'];
                $row['size'] = $size;
                $row['size_text'] = $size === null ? '' : $this->formatBytes($size);
                $row['tables'] = (int) $werte['tables'];
                $row['charset'] = (string) $werte['charset'];
                $row['collation'] = (string) $werte['collation'];
                $databases[] = $row;
            }
        }

        // Vorschaubild der Webseite
        $screenshot = null;
        if (ScreenshotManager::isEnabled()) {
            $shots = new ScreenshotManager();
            $stand = $shots->capturedAt($id);

            $screenshot = [
                'exists' => $shots->exists($id),
                'running' => $shots->isRunning($id),
                'captured_at' => $stand === null ? null : date('d.m.Y H:i', $stand),
                'stale' => $shots->isStale($id),
                'available' => $shots->available(),
                'error' => $isAdmin ? $shots->lastError($id) : null,
                'install_hint' => ScreenshotManager::installHint(),
                'url' => $shots->url($website),
            ];
        }

        // Geplante Aufgaben. Anders als Git auch für zugeordnete Benutzer: wer
        // eine PHP-Datei hochladen darf, darf sie auch nach Zeitplan starten.
        $cron = null;
        if (CronManager::isEnabled()) {
            CronManager::applyTimezone();

            $manager = new CronManager();
            $tasksRepository = new CronRepository();
            $list = [];
            $busy = false;

            foreach ($tasksRepository->forWebsite($id) as $task) {
                $problem = $manager->problem($task, $website);
                $next = null;

                if ($problem === '' && (int) $task['enabled'] === 1) {
                    $next = CronExpression::parse((string) $task['schedule'])
                        ->nextRun()?->format('d.m.Y H:i');
                }

                $task['problem'] = $problem;
                $task['next'] = $next;
                $task['runs'] = array_reverse($tasksRepository->runs((int) $task['id'], 8));

                if ((string) ($task['running_since'] ?? '') !== '') {
                    $busy = true;
                }

                $list[] = $task;
            }

            $beat = $manager->lastBeat();

            $cron = [
                'tasks' => $list,
                'busy' => $busy,
                'alive' => $manager->schedulerAlive(),
                'last_beat' => $beat?->format('d.m.Y H:i'),
                'crontab_line' => CronManager::crontabLine(),
                'timezone' => CronManager::timezone(),
            ];
        }

        // Git-Anbindung. Der Verlauf kommt aus dem Klon, nicht aus dem Netz:
        // die Detailseite darf nicht auf eine Verbindung nach außen warten.
        $git = null;
        if ($sicht('git') && GitManager::isEnabled()) {
            $manager = new GitManager();
            $repository = (new GitRepository())->forWebsite($id);

            $git = [
                'repository' => $repository,
                'cloned' => $manager->isCloned($website) || ($repository !== null && $manager->needsReclone($repository, $website)),
                'commits' => $repository === null ? [] : $manager->log($repository, $website),
                'behind' => $repository === null ? null : $manager->behind($repository, $website),
                'branches' => $manager->localBranches($website),
                'jobs' => $repository === null ? [] : $manager->jobs((int) $repository['id']),
                'busy' => $repository !== null && $manager->hasUnfinishedJob((int) $repository['id']),
                'version' => $manager->version(),
                'target' => $repository === null
                    ? (string) $website['document_root']
                    : $manager->targetPath($repository, $website),
                'website_dir' => $manager->targetBase($website),
            ];
        }

        // Sicherungen. Nur für Administratoren: im Archiv stecken die Dateien
        // und die Datenbankabzüge, und Wiederherstellen überschreibt beides.
        $backups = null;
        if ($sicht('backups') && BackupManager::isEnabled()) {
            $manager = new BackupManager();
            $repository = new BackupRepository();
            $liste = [];

            foreach ($repository->forWebsite($id) as $zeile) {
                $zeile['exists'] = $manager->exists($id, (string) $zeile['filename']);
                $zeile['size_text'] = $this->formatBytes((int) $zeile['size_bytes']);
                $zeile['contents_list'] = array_values(array_filter(explode(',', (string) $zeile['contents'])));
                $zeile['databases_list'] = array_values(array_filter(explode(',', (string) $zeile['databases'])));
                $liste[] = $zeile;
            }

            $frei = $manager->freeBytes();

            $backups = [
                'list' => $liste,
                'jobs' => $repository->jobs($id, 8),
                'busy' => $manager->isRunning($id) || $repository->hasRunningJob($id),
                'problem' => $manager->problem(),
                'schedule' => (string) ($website['backup_schedule'] ?? ''),
                'keep' => BackupManager::clampKeep((int) ($website['backup_keep'] ?? 7)),
                'copy_dir' => (string) ($website['backup_copy_dir'] ?? ''),
                'remote_url' => (string) ($website['backup_remote_url'] ?? ''),
                'remote_user' => (string) ($website['backup_remote_user'] ?? ''),
                'remote_set' => (string) ($website['backup_remote_secret'] ?? '') !== '',
                'hour' => BackupManager::hour(),
                'used_text' => $this->formatBytes($manager->usedBytes($id)),
                'free_text' => $frei === null ? '' : $this->formatBytes($frei),
                'databases' => array_map(
                    static fn (array $zeile): string => (string) $zeile['name'],
                    $databases
                ),
            ];
        }

        // Verbrauch: Belegung, Grenzen, Traffic. Sichtbar für alle, die die
        // Webseite sehen dürfen — wer sie betreut, soll wissen, wie voll sie ist.
        $usage = null;
        if (QuotaManager::isEnabled() || MonitorManager::isEnabled()) {
            $quoten = new QuotaManager();
            $belegung = $quoten->usage($website);
            $logs = new LogManager();
            $trafficStatus = MonitorManager::isEnabled()
                ? $logs->accessStatus($logs->path($website, 'access'))
                : 'disabled';

            $usage = [
                'state' => $quoten->state($website, $belegung),
                'usage' => $belegung,
                'traffic_status' => $trafficStatus,
                'traffic_days' => MonitorManager::isEnabled()
                    ? (new MonitorManager())->trafficDays($id, 30)
                    : [],
                'exceeded' => $quoten->exceeded($website),
            ];
        }

        // Geschützte Verzeichnisse. Nur für Administratoren: jede Änderung
        // schreibt die Webserver-Konfiguration neu.
        $protected = null;
        if ($sicht('protection') && ProtectionManager::isEnabled()) {
            $repository = new ProtectionRepository();
            $docroot = rtrim((string) $website['document_root'], '/');
            $liste = [];

            foreach ($repository->withUsers($id) as $eintrag) {
                $pfad = (string) $eintrag['path'];
                $eintrag['exists'] = is_dir($pfad === '/' ? $docroot : $docroot . $pfad);
                $liste[] = $eintrag;
            }

            $protected = [
                'dirs' => $liste,
                'limit' => max(1, (int) App::config('protection.max_per_website', 20)),
            ];
        }

        // PHP-Einstellungen. Gehören in den Einstellungen-Reiter, also auch
        // nur für Administratoren.
        $phpSettings = null;
        if ($sicht('php') && PhpSettings::isEnabled()) {
            $datei = PhpSettings::path($website);

            $phpSettings = [
                'values' => (new PhpSettingRepository())->forWebsite($id),
                'allowed' => PhpSettings::allowed(),
                'file' => $datei,
                'file_exists' => is_file($datei),
            ];
        }

        // Welche PHP-Version wirklich zum Einsatz kommt, wenn keine gesetzt
        // ist. Steht die Vorgabe aus der Konfiguration nicht auf dem Server,
        // nimmt Sernuvio die neueste vorhandene — das soll man sehen.
        $effectivePhp = (string) $website['php_version'] === ''
            ? Hosting::phpVersion('')
            : '';

        // Anmeldedienst der Webseite. Nur für Administratoren: wer ihn
        // einrichtet, gibt Konten des Panels für eine Webseite frei.
        $loginServer = $sicht('login_server') && WebsiteLogin::isEnabled()
            ? WebsiteLoginController::panelData($website)
            : null;
        // „Nur die eigenen Daten": der Besitzer sieht die Anmeldedaten seiner
        // Webseite, aber nicht, welche Konten des Panels sich dort anmelden
        // dürfen. Das sind fremde Namen und Adressen.
        if ($loginServer !== null && !$isAdmin) {
            $loginServer['users'] = [];
        }

        $sichtbareZugaenge = $sicht('credentials')
            ? $credentials->forWebsite($id)
            : $credentials->forWebsiteAndUser($id, (int) Auth::id());
        $empfehlungen = WebsiteSecurity::advise($this->sicherheitsFakten(
            $website, $cert, $vhost, $phpSettings, $backups, $sichtbareZugaenge, $effectivePhp
        ));

        $servers = $isAdmin ? ClusterServers::available() : [];
        $syncRepository = new WebsiteSyncRepository();
        $syncServers = $sicht('mirror') ? $syncRepository->servers() : [];

        View::render('websites/show', [
            'accounts' => $isAdmin ? (new UserRepository())->allWithoutAdmins() : [],
            'title' => (string) $website['name'],
            'breadcrumb' => [
                ['label' => t('websites.title'), 'url' => '/websites'],
                ['label' => (string) $website['name']],
            ],
            'website' => $website,
            'hosted' => $hosted,
            'hostedOnly' => false,
            // Freigeschaltet sieht der Besitzer alle Zugänge seiner Webseite,
            // sonst nur die, die ihm ausdrücklich zugewiesen wurden.
            'credentials' => $sichtbareZugaenge,
            'security' => $empfehlungen,
            'statuses' => self::STATUSES,
            'loginServer' => $loginServer,
            'phpVersions' => $phpVersions,
            'databases' => $databases,
            'sqliteDatabase' => $isAdmin ? WebsiteSqlite::info((string) $website['domain']) : null,
            'managedSqlite' => $isAdmin ? WebsiteSqlite::managed($website) : [],
            'sqliteAvailable' => $isAdmin && WebsiteSqlite::available(),
            'mysqlEnabled' => MysqlManager::isEnabled(),
            'mysqlError' => $mysqlError,
            'dbPrefix' => MysqlManager::prefix(),
            'dbUserHost' => MysqlManager::userHost(),
            'phpVersionInstalled' => $current === '' || ($phpVersions[$current] ?? false),
            'vhost' => $vhost,
            'webserver' => Hosting::webserver(),
            'defaultDocumentRoot' => Hosting::documentRoot((string) $website['domain']),
            'documentRootExists' => is_dir((string) $website['document_root']),
            'cert' => $cert,
            'sslEnabled' => CertManager::isEnabled(),
            'git' => $git,
            'gitEnabled' => GitManager::isEnabled(),

            // Composer: der Zustand wird nur gelesen (composer.json und
            // composer.lock), nicht ausgeführt. Für eine Webseite auf einem
            // Knoten bleibt er hier leer — die Kachel verweist dann auf die
            // Composer-Seite, die ihn über die Leitung holt.
            'composerReady' => ComposerManager::allowedOnWebsite($website)
                && (ComposerManager::available() || ComposerManager::isRemote($website)),
            'composerReason' => ComposerManager::unavailableReason($website),
            'composerInfo' => ComposerManager::isRemote($website) ? [] : ComposerManager::info($website),
            'pythonReady' => PythonManager::allowedOnWebsite($website)
                && (PythonManager::available() || PythonManager::isRemote($website)),
            'pythonReason' => PythonManager::unavailableReason($website),
            'pythonInfo' => PythonManager::isRemote($website) ? [] : PythonManager::info($website),
            'nodeReady' => NodeApps::allowedOnWebsite($website)
                && (NodeApps::available() || NodeApps::isRemote($website)),
            'nodeReason' => NodeApps::unavailableReason($website),
            'nodeInfo' => NodeApps::isRemote($website) || !NodeApps::allowedOnWebsite($website) ? [] : NodeApps::info($website),
            'phpAppReady' => PhpApp::allowedOnWebsite($website) && PhpApp::available(),
            'phpAppReason' => PhpApp::unavailableReason($website),
            'phpAppDetected' => PhpApp::allowedOnWebsite($website) && PhpApp::detected($website),
            'dockerReady' => DockerApps::allowedOnWebsite($website) && DockerApps::available(),
            'dockerReason' => DockerApps::unavailableReason($website),
            'dockerConfig' => DockerApps::allowedOnWebsite($website) ? DockerApps::config($website) : null,
            // WordPress und Schadcode-Suche: erkannt wird aus den Dateien, nicht durch einen Lauf
            'wpReady' => WordPress::allowedOnWebsite($website) && WordPress::available(),
            'wpReason' => WordPress::unavailableReason($website),
            'wpVersion' => WordPress::detect($website),
            'wpSummary' => WordPress::allowedOnWebsite($website) ? WordPress::summary(WordPress::info($website)) : null,
            'malwareReady' => MalwareScan::allowedOnWebsite($website) && MalwareScan::available(),
            'malwareReason' => MalwareScan::unavailableReason($website),
            'malwareInfo' => MalwareScan::allowedOnWebsite($website) ? MalwareScan::info($website) : null,
            'subdomains' => \Sernuvio\Core\Subdomains::childrenOf($website, $isAdmin),
            'subdomainParent' => \Sernuvio\Core\Subdomains::parentOf($website),
            'canAddSubdomain' => \Sernuvio\Core\Subdomains::canAdd($website),
            // Vorschau ohne DNS und Seiten-Cache (SitePreview, PageCache)
            'previewUrl' => \Sernuvio\Core\SitePreview::url($website),
            'pageCache' => \Sernuvio\Core\PageCache::allowedOnWebsite($website) ? \Sernuvio\Core\PageCache::settings($website) : null,
            'uptime' => \Sernuvio\Core\UptimeMonitor::isEnabled() ? \Sernuvio\Core\UptimeMonitor::summary($website) : null,
            'securityHeaders' => \Sernuvio\Core\PackageJobs::isRemote($website) || !(bool) ($website['vhost_managed'] ?? false)
                ? null : \Sernuvio\Core\SecurityHeaders::settings($website),
            'cron' => $cron,
            'cronEnabled' => CronManager::isEnabled(),
            'logsEnabled' => LogManager::isEnabled(),
            'backups' => $backups,
            'backupsEnabled' => BackupManager::isEnabled(),
            'usage' => $usage,
            'quotasEnabled' => QuotaManager::isEnabled(),
            'protected' => $protected,
            'routing' => $isAdmin ? (new RoutingManager())->panel($website) : null,
            'phpSettings' => $phpSettings,
            'effectivePhp' => $effectivePhp,
            'screenshot' => $screenshot,
            'availableServers' => $servers,
            'assignedServers' => $servers === [] ? [] : (new WebsiteServerRepository())->forWebsite($id),
            'syncServers' => $syncServers,
            'syncNodes' => $isAdmin ? [] : ClusterHosting::nodes(),
            'syncTargets' => $syncServers === [] ? [] : $syncRepository->forWebsite($id),
            'mirrorLink' => $isAdmin ? (new WebsiteMirrorRepository())->byWebsite($id) : null,
            'cmsJob' => $isAdmin || (int) $website['owner_id'] === Auth::id() ? CmsInstaller::status($id) : null,
        ]);
    }

    public function store(array $params = []): void
    {
        $name = Input::text('name');
        $domain = strtolower(Input::text('domain'));

        if ($name === '' || !Hosting::isValidHostname($domain)) {
            Flash::set('error', t('flash.website_invalid'));
            Response::redirect('/websites');
        }
        $isAdmin = Auth::isAdmin();
        $cms = Input::text('starter') ?: 'empty';
        try {
            Plugins::emit('website.creating', ['name' => $name, 'domain' => $domain, 'cms' => $cms, 'user' => Auth::user()]);
        } catch (Refused $e) {
            Flash::set('error', $e->getMessage());
            Response::redirect('/websites');
        }
        $lock = ClusterHosting::lock();
        if (!$isAdmin) {
            if (!in_array($cms, ['empty', 'wordpress'], true)) {
                Flash::set('error', t('cms.unavailable'));
                Response::redirect('/websites');
            }
            HostedWebsiteController::create($name, $domain, Auth::user() ?? [],
                $cms === 'wordpress' ? $this->cmsAccount('/websites') : null);
            return;
        }

        // Besitzer und sein Paket, bevor irgendetwas entsteht: wer die
        // Grenze erreicht hat, soll keine halb angelegte Webseite hinterlassen.
        $besitzer = $this->besitzerAusFormular('/websites');
        $owner = $besitzer > 0 ? (new UserRepository())->find($besitzer) : null;
        if ($owner !== null && $owner['hosting_server_id'] !== null) {
            if (!in_array($cms, ['empty', 'wordpress'], true) || Input::text('document_root') !== '') {
                Flash::set('error', t('hosting.remote_starters'));
                Response::redirect('/websites');
            }
            HostedWebsiteController::create($name, $domain, $owner, $cms === 'wordpress' ? $this->cmsAccount('/websites') : null);
            return;
        }

        // Das Dokumentenverzeichnis wird aus der Domain abgeleitet. Ein eigener
        // Pfad ist nur möglich, wenn die Konfiguration das erlaubt.
        $custom = Input::text('document_root');
        $documentRoot = Hosting::documentRoot($domain);

        if ($cms !== 'empty') {
            if (!isset(CmsCatalog::entries()[$cms]) || !CmsInstaller::available($cms)) {
                Flash::set('error', t('cms.unavailable'));
                Response::redirect('/websites');
            }
            if ($custom !== '' && $custom !== $documentRoot) {
                Flash::set('error', t('cms.default_root'));
                Response::redirect('/websites');
            }
            $account = $this->cmsAccount('/websites');
            if ($cms === 'wordpress' && self::isolateNew()) {
                $id = $this->createIsolated($name, $domain, $documentRoot, $besitzer, false);
                if ($id !== null) {
                    try {
                        CmsInstaller::queue($id, $cms, $account);
                        CmsInstaller::start();
                    } catch (Throwable) {
                        Flash::set('error', t('cms.queue_failed'));
                    }
                    AuditLog::record('website_created', $domain, $cms);
                    Response::redirect('/websites/' . $id);
                }
            }
            $pdo = Database::connection();
            $id = null;
            try {
                $pdo->beginTransaction();
                $id = (new WebsiteRepository())->create($name, $domain, $documentRoot, vhostManaged: true);
                CmsInstaller::queue($id, $cms, $account);
                $pdo->commit();
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                if ($id !== null) {
                    CmsInstaller::forget($id);
                }
                Flash::set('error', $exception instanceof PDOException && $exception->getCode() === '23000'
                    ? t('flash.website_exists') : t('cms.queue_failed'));
                Response::redirect('/websites');
            }
            $this->besitzerSetzen((int) $id, $besitzer);
            AuditLog::record('website_created', $domain, $cms);
            CmsInstaller::start();
            Response::redirect('/websites/' . $id);
        }

        $standardDocumentRoot = $documentRoot;
        if ($custom !== '' && Hosting::allowsCustomDocumentRoot()) {
            if (!Hosting::isValidPath($custom) || SiteIsolation::isReserved($custom) || WebsiteSqlite::overlapsDocumentRoot($custom)) {
                Flash::set('error', t('flash.document_root_invalid'));
                Response::redirect('/websites');
            }
            $documentRoot = rtrim($custom, '/');
        }

        $managed = $documentRoot === $standardDocumentRoot
            && trim((string) App::config('hosting.apply_command', '')) !== '';
        if (!$managed && $documentRoot === $standardDocumentRoot) {
            Flash::set('info', t('vhost.created_external'));
        }
        if ($managed) {
            try {
                HostedSite::assertDomainAvailable($domain);
            } catch (RuntimeException $exception) {
                Flash::set('error', $exception->getMessage());
                Response::redirect('/websites');
            }
        }

        if ($managed && self::isolateNew()) {
            $id = $this->createIsolated($name, $domain, $documentRoot, $besitzer, true);
            if ($id !== null) {
                AuditLog::record('website_created', $domain);
                Flash::set('success', t('websites.created_isolated'));
                Response::redirect('/websites/' . $id);
            }
        }

        try {
            $repository = new WebsiteRepository();
            $id = $repository->create($name, $domain, $documentRoot, vhostManaged: $managed);
            $this->besitzerSetzen($id, $besitzer);

            AuditLog::record('website_created', $domain);

            // Verzeichnis gleich mit anlegen, soweit die Rechte reichen

            $rootReady = Hosting::ensureDocumentRoot($documentRoot, $domain);
            if ($managed) {
                try {
                    $website = $repository->find($id);
                    if ($website === null) {
                        throw new RuntimeException(t('flash.website_not_found'));
                    }
                    $manager = new VhostManager();
                    $manager->write($website);
                    $result = $manager->apply();
                    if (!$result['ok']) {
                        Flash::set('error', t('hosting.webserver_failed'));
                        if ($result['output'] !== '') {
                            Flash::set('output', mb_substr($result['output'], 0, 2000));
                        }
                    }
                    $rootReady = $rootReady || is_dir($documentRoot);
                } catch (RuntimeException $exception) {
                    Flash::set('error', $exception->getMessage());
                }
            }

            if ($rootReady) {
                Flash::set('success', t('flash.website_created_with_dir', ['path' => $documentRoot]));
            } else {
                Flash::set('success', t('flash.website_created'));
                Flash::set('info', t('flash.document_root_pending', ['path' => $documentRoot]));
            }

            Response::redirect('/websites/' . $id);
        } catch (PDOException $exception) {
            // Nur SQLSTATE 23000 heißt wirklich "gibt es schon". Jeder andere
            // Datenbankfehler wird als das gemeldet, was er ist.
            Flash::set('error', $exception->getCode() === '23000'
                ? t('flash.website_exists')
                : t('flash.database_error', ['message' => $exception->getMessage()]));
            Response::redirect('/websites');
        }
    }

    /** Eigenes Systemkonto für neue Webseiten: Vorgabe, solange der Helfer da ist und niemand es abwählt. */
    private static function isolateNew(): bool
    {
        return SiteIsolation::available() && Input::text('isolation') !== '0';
    }

    /**
     * Webseite gleich mit eigenem Systemkonto anlegen. Null heißt: hat nicht geklappt, es blieb nichts zurück, und die Webseite
     * entsteht wie früher im gemeinsamen Konto. Der Grund steht dann als Hinweis da.
     */
    private function createIsolated(string $name, string $domain, string $documentRoot, int $besitzer, bool $placeholder): ?int
    {
        $repository = new WebsiteRepository();
        try {
            $id = $repository->create($name, $domain, $documentRoot, vhostManaged: true, status: 'suspended');
        } catch (PDOException $exception) {
            Flash::set('error', $exception->getCode() === '23000'
                ? t('flash.website_exists') : t('flash.database_error', ['message' => $exception->getMessage()]));
            Response::redirect('/websites');
        }
        try {
            \Sernuvio\Core\HostedSite::provision((array) $repository->find($id), $placeholder);
        } catch (Throwable $error) {
            $site = $repository->find($id);
            if ($site !== null) {
                try {
                    \Sernuvio\Core\WebsiteRemoval::run($site);
                } catch (Throwable $rest) {
                    error_log('Sernuvio: ' . $domain . ' nach gescheiterter Isolation: ' . $rest->getMessage());
                    Flash::set('error', $error->getMessage());
                    Response::redirect('/websites/' . $id);
                }
            }
            Flash::set('info', t('websites.isolation_failed', ['reason' => mb_substr($error->getMessage(), 0, 500)]));

            return null;
        }
        $this->besitzerSetzen($id, $besitzer);

        return $id;
    }

    public function retryCms(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $website = (new WebsiteRepository())->find($id);
        $hosted = ($website['hosted_cms'] ?? null) === 'wordpress';
        if ($website === null || (!Auth::isAdmin() && (!$hosted || (int) $website['owner_id'] !== Auth::id()))) {
            $this->notFound();
            return;
        }
        $job = CmsInstaller::status($id);
        $back = '/websites/' . $id;
        $available = $hosted ? ($website['hosting_server_id'] !== null || CmsInstaller::availableForHosted()) : CmsInstaller::available((string) ($job['cms'] ?? ''));
        if (($job['state'] ?? '') !== 'failed' || !$available) {
            Flash::set('error', t('cms.unavailable'));
            Response::redirect($back);
        }
        $account = $this->cmsAccount($back);
        try {
            CmsInstaller::retry($id, $account);
            CmsInstaller::start();
        } catch (RuntimeException) {
            Flash::set('error', t('cms.queue_failed'));
        }
        Response::redirect($back);
    }

    private function cmsAccount(string $back): array
    {
        $username = Input::text('cms_username');
        $email = Input::text('cms_email');
        $password = Input::raw('cms_password');
        if (!CmsInstaller::validAccount($username, $email, $password)) {
            Flash::set('error', t('cms.invalid_account'));
            Response::redirect($back);
        }

        return ['username' => $username, 'email' => $email, 'password' => $password];
    }

    /**
     * Speichert Name, SSL, Status, Pfad, Aliasnamen, ModSecurity und die vHost-Verwaltung.
     * PHP-Version und eigener Pool stehen im Reiter PHP (updatePhp) und bleiben hier, wie sie sind.
     */
    public function updateSettings(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $cmsLock = CmsInstaller::lockWebsite($id);
        if (CmsInstaller::busy($id)) {
            Flash::set('info', t('cms.working'));
            Response::redirect('/websites/' . $id);
        }
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            $this->notFound();

            return;
        }

        $back = '/websites/' . $id;
        $domain = (string) $website['domain'];

        $isolated = SiteIsolation::enabled($website);
        $phpVersion = (string) $website['php_version'];

        $documentRoot = $isolated ? (string) $website['document_root'] : Input::text('document_root');
        if ($documentRoot === '') {
            $documentRoot = Hosting::documentRoot($domain);
        }
        if (!Hosting::isValidPath($documentRoot) || WebsiteSqlite::overlapsDocumentRoot($documentRoot)
            || (!$isolated && SiteIsolation::isReserved($documentRoot))) {
            Flash::set('error', t('flash.document_root_invalid'));
            Response::redirect($back);
        }

        $aliasInput = Input::text('aliases');
        $aliases = Hosting::parseAliases($aliasInput, $domain);
        if ($aliasInput !== '' && $aliases === []) {
            Flash::set('error', t('flash.aliases_invalid'));
            Response::redirect($back);
        }

        $status = Input::text('status');
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'active';
        }

        $name = Input::text('name');
        if ($name === '') {
            $name = (string) $website['name'];
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH || preg_match('/[\x00-\x1F\x7F]/u', $name) === 1) {
            Flash::set('error', t('flash.website_name_invalid'));
            Response::redirect($back);
        }

        // Der eigene Pool kennt das Dokumentenverzeichnis (open_basedir): ändert es sich,
        // wird er neu eingerichtet, bevor gespeichert wird.
        $fpmPool = !$isolated && (int) ($website['fpm_pool'] ?? 0) === 1;
        $fpmAlt = $fpmPool;
        if ($fpmPool && rtrim($documentRoot, '/') !== rtrim((string) $website['document_root'], '/')) {
            $neu = $website;
            $neu['fpm_pool'] = $fpmPool ? 1 : 0;
            $neu['php_version'] = $phpVersion;
            $neu['document_root'] = rtrim($documentRoot, '/');
            $fehler = FpmPool::apply($neu);
            if ($fehler !== null) {
                Flash::set('error', t('fpm.apply_failed', ['message' => $fehler]));
                Response::redirect($back);
            }
        }

        (new WebsiteRepository())->updateSettings($id, [
            'name' => $name,
            'php_version' => $phpVersion,
            'ssl_enabled' => Input::bool('ssl_enabled'),
            'status' => $status,
            'document_root' => rtrim($documentRoot, '/'),
            'aliases' => implode(' ', $aliases),
            'vhost_managed' => $isolated || Input::bool('vhost_managed'),
            'waf_mode' => Waf::normalize(Input::text('waf_mode')),
            'fpm_pool' => $fpmPool,
        ]);

        // Wer HTTPS ausschaltet, will es nicht eine Minute später von selbst zurück
        if ((bool) $website['ssl_enabled'] && !Input::bool('ssl_enabled')) {
            (new WebsiteRepository())->setAutoSsl($id, false);
        }

        AuditLog::record('website_settings_changed', (string) $website['domain']);
        Flash::set('success', t('flash.website_updated'));
        if ($fpmPool !== $fpmAlt) {
            Flash::set('info', t('fpm.apply_hint'));
        }
        Response::redirect($back);
    }

    /**
     * Fakten für die Sicherheitsempfehlungen. Was die Seite ohnehin geladen hat, wird
     * nicht neu ermittelt; was der Betrachter nicht sehen darf, bleibt null (unbekannt).
     *
     * @param list<array<string, mixed>> $zugaenge
     * @return array<string, mixed>
     */
    private function sicherheitsFakten(array $website, ?array $cert, ?array $vhost, ?array $phpSettings,
        ?array $backups, array $zugaenge, string $effectivePhp): array
    {
        $version = (string) $website['php_version'] !== '' ? (string) $website['php_version'] : $effectivePhp;
        $zweig = preg_match('/^(\d+\.\d+)/', $version, $m) === 1 ? $m[1] : '';
        $phase = $zweig !== '' && PhpReleases::isEnabled() ? PhpReleases::phase($zweig) : null;

        $fehler = $phpSettings === null ? null
            : in_array(strtolower((string) ($phpSettings['values']['display_errors'] ?? '')), ['on', '1', 'true', 'yes'], true);

        $alter = null;
        $letzte = $backups['list'][0]['created_at'] ?? null;
        if (is_string($letzte) && ($zeit = strtotime($letzte . ' UTC')) !== false) {
            $alter = max(0, intdiv(time() - $zeit, 86400));
        }

        $besitzer = (int) ($website['owner_id'] ?? 0);
        $isolated = SiteIsolation::enabled($website);

        return [
            'status' => (string) $website['status'],
            'ssl_enabled' => (bool) $website['ssl_enabled'],
            'cert_state' => $cert['status']['state'] ?? null,
            'cert_days' => $cert['status']['days_left'] ?? null,
            'cert_covers' => $cert === null ? null : (bool) $cert['covers'],
            'vhost_managed' => (bool) $website['vhost_managed'],
            'vhost_status' => $vhost['status'] ?? null,
            'php_version' => $zweig,
            'php_phase' => in_array($phase, [PhpReleases::EOL, PhpReleases::SECURITY, PhpReleases::ACTIVE], true) ? $phase : null,
            'display_errors' => $fehler,
            'isolated' => $isolated,
            'isolation_available' => SiteIsolation::available(),
            'fpm_pool' => $isolated ? null : (int) ($website['fpm_pool'] ?? 0) === 1,
            'waf_available' => (bool) $website['vhost_managed'] && Waf::installed(),
            'waf_mode' => Waf::normalize($website['waf_mode'] ?? null),
            'backups_enabled' => $backups !== null,
            'backup_count' => $backups === null ? null : count($backups['list']),
            'backup_age_days' => $alter,
            'backup_schedule' => $backups['schedule'] ?? '',
            'backup_offsite' => $backups === null ? null
                : ($backups['remote_url'] !== '' || $backups['copy_dir'] !== ''),
            'ftp_credentials' => count(array_filter($zugaenge, static fn (array $z): bool => (string) $z['type'] === 'ftp' && (int) $z['managed'] !== 1)),
            'owner_2fa' => $besitzer > 0 ? (new TwoFactorRepository())->enabled($besitzer) : null,
        ];
    }

    /** Reiter PHP: PHP-Version und eigener FPM-Pool. */
    public function updatePhp(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $cmsLock = CmsInstaller::lockWebsite($id);
        $back = '/websites/' . $id . '?tab=php#sv-php';
        if (CmsInstaller::busy($id)) {
            Flash::set('info', t('cms.working'));
            Response::redirect($back);
        }
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            $this->notFound();

            return;
        }
        if (SiteIsolation::enabled($website)) {
            Flash::set('error', t('isolation.fixed_settings'));
            Response::redirect($back);
        }

        $phpVersion = Input::text('php_version');
        if ($phpVersion !== '' && preg_match('/^\d+\.\d+(\.\d+)?$/', $phpVersion) !== 1) {
            Flash::set('error', t('flash.php_version_invalid'));
            Response::redirect($back);
        }

        // Eigener PHP-FPM-Pool: zuerst am Server einrichten, dann speichern. Schlägt das fehl,
        // bleibt die Einstellung unverändert.
        $fpmPool = Input::bool('fpm_pool');
        $fpmAlt = (int) ($website['fpm_pool'] ?? 0) === 1;
        if ($fpmPool || $fpmAlt) {
            $neu = $website;
            $neu['fpm_pool'] = $fpmPool ? 1 : 0;
            $neu['php_version'] = $phpVersion;
            $fehler = FpmPool::apply($neu);
            if ($fehler !== null) {
                Flash::set('error', t('fpm.apply_failed', ['message' => $fehler]));
                Response::redirect($back);
            }
        }

        (new WebsiteRepository())->updatePhp($id, $phpVersion, $fpmPool);
        AuditLog::record('website_settings_changed', (string) $website['domain']);
        Flash::set('success', t('flash.website_updated'));
        if ($fpmPool !== $fpmAlt || $phpVersion !== (string) $website['php_version']) {
            Flash::set('info', t('fpm.apply_hint'));
        }
        Response::redirect($back);
    }

    public function updateServers(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $website = (new WebsiteRepository())->find($id);
        if (ClusterServers::available() === [] || $website === null) {
            $this->notFound();

            return;
        }

        $lock = CmsInstaller::lockWebsite($id);
        $website = (new WebsiteRepository())->find($id);
        if ($website === null || SiteIsolation::enabled($website)) {
            Flash::set('error', t('isolation.local_only'));
            Response::redirect('/websites/' . $id);
        }

        $selected = ClusterServers::selection($_POST['servers'] ?? []);
        if ($selected === null) {
            Flash::set('error', t('cluster.invalid_servers'));
            Response::redirect('/websites/' . $id);
        }
        if ($selected !== [] && WebsiteSqlite::managed($website) !== []) {
            Flash::set('error', t('sqlite.local_only'));
            Response::redirect('/websites/' . $id);
        }
        if (count($selected) > 1 && !ClusterRuntime::usesSharedWebsiteRoot((string) $website['document_root'])) {
            Flash::set('error', t('cluster.shared_root_required'));
            Response::redirect('/websites/' . $id);
        }

        (new WebsiteServerRepository())->replace($id, $selected);
        Flash::set('success', t('cluster.placement_saved'));
        Response::redirect('/websites/' . $id);
    }

    /** Schreibt die Konfiguration dieser Webseite in den Ablageordner. */
    public function vhostWrite(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $cmsLock = CmsInstaller::lockWebsite($id);
        if (CmsInstaller::busy($id)) {
            Flash::set('info', t('cms.working'));
            Response::redirect('/websites/' . $id);
        }
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            $this->notFound();

            return;
        }

        if (!(bool) $website['vhost_managed']) {
            Flash::set('error', t('flash.vhost_not_managed'));
            Response::redirect('/websites/' . $id);
        }

        $manager = new VhostManager();

        // Ein fehlendes Zertifikat lässt den Webserver-Test scheitern und würde
        // damit auch alle anderen anstehenden Änderungen blockieren.
        $certificate = $manager->certificateState($website);
        if ($certificate['state'] === 'missing') {
            Flash::set('error', t('flash.certificate_missing', ['path' => $certificate['path']]));
            Response::redirect('/websites/' . $id);
        }

        try {
            $manager->write($website);
            Flash::set('success', t('flash.vhost_written'));
        } catch (RuntimeException $exception) {
            Flash::set('error', $exception->getMessage());
        }

        Response::redirect('/websites/' . $id);
    }

    /**
     * POST /websites/{id}/vhost/manage — eine bisher externe Webseite an Sernuvio übergeben
     * (VhostTakeover). Von Hand auch ohne Discovery-Helfer; dann entscheidet der Webserver-Test.
     */
    public function vhostManage(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $cmsLock = CmsInstaller::lockWebsite($id);
        $website = (new WebsiteRepository())->find($id);
        if ($website === null) {
            $this->notFound();

            return;
        }
        try {
            VhostTakeover::run($website);
            Flash::set('success', t('vhost.manage_done'));
        } catch (RuntimeException $fehler) {
            Flash::set('error', $fehler->getMessage());
        }
        Response::redirect('/websites/' . $id . '?tab=ssl');
    }

    /** Lässt den Helfer alle abgelegten Konfigurationen anwenden. */
    public function vhostApply(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $result = (new VhostManager())->apply();

        Flash::set($result['ok'] ? 'success' : 'error', $result['ok'] ? t('flash.vhost_applied') : t('flash.vhost_failed'));
        if ($result['output'] !== '') {
            Flash::set('output', mb_substr($result['output'], 0, 2000));
        }

        Response::redirect($id > 0 ? '/websites/' . $id : '/websites');
    }

    public function destroy(array $params = []): void
    {
        $id = (int) ($params['id'] ?? 0);
        $website = (new WebsiteRepository())->find($id);
        if ($website !== null && HostedSite::validKey($website['hosting_key'] ?? null)) {
            (new HostedWebsiteController())->destroy($params);
            return;
        }
        $cmsLock = CmsInstaller::lockWebsite($id);

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        if (CmsInstaller::busy($id)) {
            Flash::set('info', t('cms.working'));
            Response::redirect('/websites/' . $id);
        }

        // Hier verschwindet alles auf einmal. Ein weggeklickter Dialog ist dafür zu wenig Widerstand
        if (strtolower(Input::text('confirm')) !== (string) $website['domain']) {
            Flash::set('error', t('flash.db_confirm_mismatch', ['name' => (string) $website['domain']]));
            Response::redirect('/websites/' . $id);
        }

        try {
            Plugins::emit('website.deleting', ['website' => $website]);
            $rest = WebsiteRemoval::run($website);
        } catch (Throwable $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites/' . $id);
        }

        AuditLog::record('website_deleted', (string) $website['domain']);
        Flash::set('success', t('flash.website_deleted'));
        foreach ($rest as $hinweis) {
            Flash::set('info', $hinweis);
        }
        Response::redirect('/websites');
    }

    /** Bytes lesbar machen, z. B. 2,4 MB. */
    private function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $index = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return number_format($value, $index === 0 ? 0 : 1, ',', '.') . ' ' . $units[$index];
    }

    /** @return array<string, mixed>|null */
    private function findVisible(int $id): ?array
    {
        $repository = new WebsiteRepository();

        return Auth::isAdmin() ? $repository->find($id) : $repository->findForUser($id, (int) Auth::id());
    }

    private function notFound(): void
    {
        http_response_code(404);
        View::render('error', [
            'title' => t('error.title', ['code' => 404]),
            'code' => 404,
            'message' => t('flash.website_not_found'),
        ]);
    }

    /**
     * Der im Formular gewählte Besitzer, geprüft gegen sein Paket.
     * 0 heißt „kein Besitzer" — so verhalten sich Webseiten wie bisher.
     */
    private function besitzerAusFormular(string $zurueck): int
    {
        $id = Input::int('owner_id');
        if ($id <= 0) {
            return 0;
        }

        $user = (new UserRepository())->find($id);
        if ($user === null || $user['role'] !== 'user') {
            Flash::set('error', t('flash.owner_missing'));
            Response::redirect($zurueck);
        }

        $grund = (new PlanManager())->check($user, 'websites');
        if ($grund !== '') {
            Flash::set('error', $grund);
            Response::redirect($zurueck);
        }

        return $id;
    }

    /**
     * Besitzer eintragen und die Quoten aus seinem Paket übernehmen.
     *
     * Als Kopie: wer später am Paket schraubt, soll nicht rückwirkend die
     * Grenzen laufender Webseiten verschieben. Nachjustieren geht weiterhin
     * einzeln unter Verbrauch.
     */
    private function besitzerSetzen(int $websiteId, int $ownerId): void
    {
        if ($ownerId <= 0) {
            return;
        }

        $webseiten = new WebsiteRepository();
        $webseiten->setOwner($websiteId, $ownerId);

        $user = (new UserRepository())->find($ownerId);
        $quoten = PlanManager::websiteQuotas($user === null ? null : (new PlanManager())->planOf($user));

        if ($quoten !== []) {
            $webseiten->updateQuotas($websiteId, $quoten);
        }
    }

    /**
     * Besitzer einer bestehenden Webseite ändern.
     *
     * Die Quoten der Webseite bleiben dabei, wie sie sind. Ein Wechsel des
     * Besitzers ist eine Verwaltungssache; die Grenzen einer laufenden
     * Webseite stillschweigend umzustellen wäre eine Überraschung.
     */
    public function updateOwner(array $params = []): void
    {
        $lock = ClusterHosting::lock();
        $id = (int) ($params['id'] ?? 0);
        $webseiten = new WebsiteRepository();
        $website = $webseiten->find($id);

        if ($website === null) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }

        $zurueck = '/websites/' . $id . '#sv-settings';
        $neu = Input::int('owner_id');

        if ($neu > 0 && $neu !== (int) ($website['owner_id'] ?? 0)) {
            $this->besitzerAusFormular($zurueck);
            if ((new UserRepository())->find($neu)['hosting_server_id'] !== null) {
                Flash::set('error', t('hosting.move_required'));
                Response::redirect($zurueck);
            }
        }

        $webseiten->setOwner($id, $neu > 0 ? $neu : null);
        Flash::set('success', $neu > 0 ? t('flash.owner_saved') : t('flash.owner_cleared'));
        Response::redirect($zurueck);
    }

}
