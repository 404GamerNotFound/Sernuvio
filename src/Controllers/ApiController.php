<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\SteamCatalog;
use Sernuvio\Core\SteamManager;
use Sernuvio\Repositories\SteamRepository;
use Sernuvio\Core\Alerts;
use Sernuvio\Core\Translator;
use Sernuvio\Core\Terminal;
use Sernuvio\Core\PushSender;
use Sernuvio\Core\LogSearch;
use Sernuvio\Core\Containers;
use Sernuvio\Core\Crypto;
use Sernuvio\Core\Customers;
use Sernuvio\Core\HostedDatabases;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Repositories\PlanRepository;
use Sernuvio\Core\ApiTokens;
use Sernuvio\Core\App;
use Sernuvio\Core\AppBridge;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\BackupManager;
use Sernuvio\Core\CertManager;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\ClusterOverview;
use Sernuvio\Core\CronManager;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\DnsActions;
use Sernuvio\Core\DnsRecords;
use Sernuvio\Core\FeatureAccess;
use Sernuvio\Core\FirewallManager;
use Sernuvio\Core\GitActions;
use Sernuvio\Core\GitManager;
use Sernuvio\Core\HostedBackups;
use Sernuvio\Core\HostedCertificates;
use Sernuvio\Core\HostedCron;
use Sernuvio\Core\HostedGit;
use Sernuvio\Core\HostedProtection;
use Sernuvio\Core\VhostManager;
use Sernuvio\Core\SecurityAudit;
use Sernuvio\Core\MalwareScan;
use Sernuvio\Core\WordPress;
use Sernuvio\Core\BotBlocker;
use Sernuvio\Core\MailActions;
use Sernuvio\Core\MailManager;
use Sernuvio\Core\MailQuota;
use Sernuvio\Core\MaintenanceMode;
use Sernuvio\Core\PageCache;
use Sernuvio\Core\ServerProtect;
use Sernuvio\Core\SiteFiles;
use Sernuvio\Core\Themes;
use Sernuvio\Core\UpdateManager;
use Sernuvio\Core\VmManager;
use Sernuvio\Core\RobotsTxt;
use Sernuvio\Core\DnsLookup;
use Sernuvio\Core\DnsDiagnosis;
use Sernuvio\Core\NodeApps;
use Sernuvio\Core\HostedLogs;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\License;
use Sernuvio\Core\LogManager;
use Sernuvio\Core\MonitorManager;
use Sernuvio\Core\AcmeCheck;
use Sernuvio\Core\CertActions;
use Sernuvio\Core\DockerApps;
use Sernuvio\Core\UptimeMonitor;
use Sernuvio\Core\PowerDns;
use Sernuvio\Core\ScreenshotManager;
use Sernuvio\Core\Plugins;
use Sernuvio\Core\Security;
use Sernuvio\Core\LoginGuard;
use Sernuvio\Core\Router;
use Sernuvio\Core\SecondFactor;
use Sernuvio\Core\SystemMetrics;
use Sernuvio\Repositories\ApiTokenRepository;
use Sernuvio\Repositories\AuditRepository;
use Sernuvio\Repositories\UptimeRepository;
use Sernuvio\Repositories\BackupRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\CronRepository;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\ContainerRepository;
use Sernuvio\Repositories\DockerAppRepository;
use Sernuvio\Repositories\GitRepository;
use Sernuvio\Repositories\MailRepository;
use Sernuvio\Repositories\PushDeviceRepository;
use Sernuvio\Repositories\VmRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

/**
 * REST-API unter /api/v1. Ohne Sitzung und ohne Cookies: jede Anfrage trägt
 * `Authorization: Bearer svt_…` (ApiTokens) und handelt als dessen Konto
 * (Auth::actAs). Darum gelten dieselben Rechte wie in der Oberfläche — die
 * Prüfungen stehen hier je Endpunkt mit denselben Bausteinen (FeatureAccess,
 * CustomerAccess, findForUser), nicht nachgebaut.
 *
 * Schlüssel mit `read` dürfen nur lesen. Antworten sind immer JSON:
 * `{"data": …}` oder `{"error": {"code": "…", "message": "…"}}`.
 * Webseiten auf einem Hosting-Knoten gehen über dieselben signierten Aufträge
 * wie die Oberfläche (HostedBackups, HostedCertificates …).
 *
 * Eingehängt in public/index.php vor dem Router der Oberfläche; die
 * Beschreibung für Menschen steht in docs/api.md.
 */
final class ApiController
{
    public const PREFIX = '/api/v1';

    private const MAX_BODY = 65536;

    /** Nur zum Speichern einer Textdatei; JSON maskiert Sonderzeichen, darum mehr als files.max_edit_bytes. */
    private const MAX_FILE_BODY = 4194304;

    /**
     * Methode, Muster, Handler, schreibend?, öffentlich (ohne Schlüssel)?
     * Öffentlich sind nur `/info` und die Anmeldung einer App.
     *
     * @var list<array{0: string, 1: string, 2: string, 3: bool, 4?: bool}>
     */
    private const ROUTES = [
        ['GET', '/plugins/(?P<plugin>[a-z][a-z0-9-]*)(?:/(?P<path>.+))?', 'pluginGet', false],
        ['POST', '/plugins/(?P<plugin>[a-z][a-z0-9-]*)(?:/(?P<path>.+))?', 'pluginPost', true],
        ['GET', '/info', 'info', false, true],
        ['POST', '/auth/login', 'login', false, true],
        ['DELETE', '/auth/token', 'logout', false],
        ['GET', '/me', 'me', false],
        ['GET', '/alerts', 'alerts', false],
        ['GET', '/vms', 'vms', false],
        ['GET', '/vms/(?<id>\d+)', 'vm', false],
        ['POST', '/vms/(?<id>\d+)/(?<action>start|stop|restart)', 'vmPower', true],
        ['GET', '/steam', 'steamServers', false],
        ['GET', '/steam/(?<id>\d+)', 'steamServer', false],
        ['GET', '/steam/(?<id>\d+)/log', 'steamLog', false],
        ['POST', '/steam/(?<id>\d+)/(?<action>start|stop|restart|update)', 'steamPower', true],
        ['POST', '/steam/(?<id>\d+)/command', 'steamCommand', true],
        ['GET', '/containers', 'containers', false],
        ['POST', '/containers/(?<id>\d+)/(?<action>start|stop|restart|update)', 'containerService', true],
        ['POST', '/websites/(?<id>\d+)/docker/(?<action>start|stop|restart)', 'dockerService', true],
        ['GET', '/plans', 'plans', false],
        ['GET', '/customers', 'customers', false],
        ['POST', '/customers', 'createCustomer', true],
        ['GET', '/customers/(?<id>\d+)', 'customer', false],
        ['POST', '/customers/(?<id>\d+)/(?<action>plan|password|suspend|unsuspend|login|delete)', 'customerAction', true],
        ['GET', '/websites', 'websites', false],
        ['POST', '/websites', 'createWebsite', true],
        ['POST', '/websites/(?<id>\d+)/delete', 'deleteWebsite', true],
        ['GET', '/websites/(?<id>\d+)', 'website', false],
        ['GET', '/websites/(?<id>\d+)/screenshot', 'screenshot', false],
        ['GET', '/websites/(?<id>\d+)/databases', 'databases', false],
        ['POST', '/websites/(?<id>\d+)/databases', 'createDatabase', true],
        ['GET', '/websites/(?<id>\d+)/files', 'files', false],
        ['POST', '/websites/(?<id>\d+)/files', 'changeFile', true],
        ['GET', '/websites/(?<id>\d+)/files/content', 'readFile', false],
        ['POST', '/websites/(?<id>\d+)/files/content', 'saveFile', true],
        ['GET', '/websites/(?<id>\d+)/backups', 'backups', false],
        ['POST', '/websites/(?<id>\d+)/backups', 'createBackup', true],
        ['POST', '/websites/(?<id>\d+)/backups/(?<backup>\d+)/restore', 'restoreBackup', true],
        ['GET', '/websites/(?<id>\d+)/certificate', 'certificate', false],
        ['POST', '/websites/(?<id>\d+)/certificate/renew', 'renewCertificate', true],
        ['POST', '/websites/(?<id>\d+)/certificate/request', 'requestCertificate', true],
        ['POST', '/websites/(?<id>\d+)/certificate/activate', 'activateCertificate', true],
        ['GET', '/websites/(?<id>\d+)/stats', 'stats', false],
        ['POST', '/websites/(?<id>\d+)/uptime', 'setUptime', true],
        ['GET', '/websites/(?<id>\d+)/cron', 'cron', false],
        ['POST', '/websites/(?<id>\d+)/cron/(?<task>\d+)/run', 'runCron', true],
        ['POST', '/websites/(?<id>\d+)/cron/(?<task>\d+)/toggle', 'toggleCron', true],
        ['GET', '/websites/(?<id>\d+)/git', 'git', false],
        ['POST', '/websites/(?<id>\d+)/git/pull', 'pullGit', true],
        ['GET', '/websites/(?<id>\d+)/logs/(?<key>[a-z_]{1,20})', 'logs', false],
        ['GET', '/websites/(?<id>\d+)/nodejs', 'nodejs', false],
        ['GET', '/websites/(?<id>\d+)/robots', 'robots', false],
        ['POST', '/websites/(?<id>\d+)/robots', 'saveRobots', true],
        ['GET', '/websites/(?<id>\d+)/maintenance', 'maintenance', false],
        ['POST', '/websites/(?<id>\d+)/maintenance', 'saveMaintenance', true],
        ['GET', '/websites/(?<id>\d+)/cache', 'cache', false],
        ['POST', '/websites/(?<id>\d+)/cache', 'saveCache', true],
        ['POST', '/websites/(?<id>\d+)/cache/purge', 'purgeCache', true],
        ['POST', '/websites/(?<id>\d+)/nodejs/(?<action>start|restart|stop)', 'nodejsService', true],
        ['GET', '/wordpress', 'wordpressOverview', false],
        ['GET', '/websites/(?<id>\d+)/wordpress', 'wordpress', false],
        ['POST', '/websites/(?<id>\d+)/wordpress', 'wordpressRun', true],
        ['GET', '/websites/(?<id>\d+)/malware', 'malware', false],
        ['POST', '/websites/(?<id>\d+)/malware', 'malwareRun', true],
        ['GET', '/security-audit', 'securityAudit', false],
        ['GET', '/dns/zones', 'zones', false],
        ['GET', '/dns/zones/(?<zone>[A-Za-z0-9.-]{1,253})', 'zone', false],
        ['POST', '/dns/zones/(?<zone>[A-Za-z0-9.-]{1,253})/records', 'addDnsRecord', true],
        ['POST', '/dns/zones/(?<zone>[A-Za-z0-9.-]{1,253})/records/update', 'updateDnsRecord', true],
        ['POST', '/dns/zones/(?<zone>[A-Za-z0-9.-]{1,253})/records/delete', 'deleteDnsRecord', true],
        ['GET', '/dns/diagnose/(?<domain>[A-Za-z0-9.-]{1,253})', 'diagnoseDns', false],
        ['GET', '/mail/domains', 'mailDomains', false],
        ['POST', '/mail/domains/(?<id>\d+)/mailboxes', 'addMailbox', true],
        ['POST', '/mail/domains/(?<id>\d+)/aliases', 'addMailAlias', true],
        ['POST', '/mail/mailboxes/(?<id>\d+)/delete', 'deleteMailbox', true],
        ['POST', '/mail/mailboxes/(?<id>\d+)/vacation', 'saveVacation', true],
        ['POST', '/mail/aliases/(?<id>\d+)/delete', 'deleteMailAlias', true],
        ['GET', '/server', 'server', false],
        ['GET', '/servers', 'servers', false],
        ['GET', '/server/updates', 'updates', false],
        ['POST', '/server/updates/(?<action>check|upgrade)', 'runUpdate', true],
        ['GET', '/server/protection', 'protection', false],
        ['POST', '/server/protection/unban', 'unban', true],
        ['GET', '/server/ports', 'ports', false],
        ['GET', '/server/history', 'serverHistory', false],
        ['GET', '/events', 'events', false],
        ['GET', '/logs/search', 'logSearch', false],
        ['GET', '/terminal', 'terminalTargets', false],
        ['POST', '/terminal/open', 'terminalOpen', true],
        ['GET', '/terminal/(?<token>[a-f0-9]{32})/output', 'terminalOutput', false],
        ['POST', '/terminal/(?<token>[a-f0-9]{32})/input', 'terminalInput', true],
        ['POST', '/terminal/(?<token>[a-f0-9]{32})/close', 'terminalClose', true],
        ['GET', '/push', 'push', false],
        ['POST', '/push/register', 'pushRegister', true],
        ['POST', '/push/remove', 'pushRemove', true],
        // Nur für die App: Seiten und Aktionen der Oberfläche, siehe AppBridge
        ['GET', '/panel(?<path>/.{1,300})', 'panelScreen', false],
        ['POST', '/panel(?<path>/.{1,300})', 'panelAction', true],
    ];

    /** @var array<string, mixed> */
    private array $token = [];

    public function handle(string $method, string $path): void
    {
        Security::sendHeaders();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        [$route, $params, $pathKnown] = self::match($method, $path);
        if ($route === null) {
            $this->fail($pathKnown ? 405 : 404, $pathKnown ? 'method_not_allowed' : 'not_found', 'Unknown endpoint.');
        }

        // Ohne TLS gingen Schlüssel und Antworten im Klartext durchs Netz. Klartext nur,
        // wenn die Oberfläche ihn ausdrücklich erlaubt (auth.cookie_secure = false:
        // WireGuard oder ein Proxy davor, der TLS beendet).
        if (!Security::isHttps() && App::config('auth.cookie_secure', 'auto') !== false) {
            $this->fail(403, 'https_required', 'The API is only available over HTTPS.');
        }

        // Ohne Schlüssel: Kurzauskunft und Anmeldung einer App
        if (($route[4] ?? false) === true) {
            try {
                $this->send(200, ['data' => $this->{$route[2]}($params, $method === 'POST' ? $this->body() : [])]);
            } catch (ApiError $error) {
                $this->fail($error->status, $error->errorCode, $error->getMessage());
            } catch (Throwable $error) {
                error_log('Sernuvio API ' . $path . ': ' . $error->getMessage());
                $this->fail(500, 'internal_error', 'Internal error.');
            }
        }

        $auth = ApiTokens::authenticate(ApiTokens::fromHeader(self::authorizationHeader()), time());
        if ($auth === null) {
            header('WWW-Authenticate: Bearer realm="sernuvio"');
            $this->fail(401, 'unauthorized', 'Missing, invalid or expired token.');
        }
        if ($route[3] && $auth['token']['scope'] !== 'write') {
            $this->fail(403, 'read_only_token', 'This token may only read.');
        }
        if ($route[2] !== 'logout' && Router::lacksSecondFactor($auth['user'])) {
            $this->fail(403, 'second_factor_required_for_admins', t('security.2fa_required_flash'));
        }
        Auth::actAs($auth['user']);
        // panelAction prüft der Router der Oberfläche je Adresse
        if ($route[3] && !in_array($route[2], ['panelAction', 'createBackup', 'runUpdate', 'unban', 'pushRegister', 'pushRemove'], true) && !License::usable()) {
            $this->fail(402, 'license_required', t(Auth::isAdmin() ? 'license.locked' : 'license.locked_customer'));
        }
        $this->token = $auth['token'];

        try {
            $data = $this->{$route[2]}($params, $method === 'POST'
                ? $this->body(in_array($route[2], ['saveFile', 'panelAction'], true) ? self::MAX_FILE_BODY : self::MAX_BODY) : []);
            $this->send(200, ['data' => $data]);
        } catch (ApiError $error) {
            $this->fail($error->status, $error->errorCode, $error->getMessage());
        } catch (RuntimeException $error) {
            // Fachliche Ablehnung mit übersetzter Meldung, wie in der Oberfläche
            $this->fail(409, 'rejected', $error->getMessage());
        } catch (Throwable $error) {
            error_log('Sernuvio API ' . $path . ': ' . $error->getMessage());
            $this->fail(500, 'internal_error', 'Internal error.');
        }
    }

    /** Adressen der Plugins: /plugins/<kennung>/… @param array<string, string> $params @param array<string, mixed> $body */
    private function pluginGet(array $params, array $body = []): mixed
    {
        return Plugins::api('GET', $params['plugin'], $params['path'] ?? '', []);
    }

    /** @param array<string, string> $params @param array<string, mixed> $body */
    private function pluginPost(array $params, array $body): mixed
    {
        return Plugins::api('POST', $params['plugin'], $params['path'] ?? '', $body);
    }

    /**
     * Route zu Methode und Pfad.
     *
     * @return array{0: ?array{0: string, 1: string, 2: string, 3: bool, 4?: bool}, 1: array<string, string>, 2: bool}
     */
    public static function match(string $method, string $path): array
    {
        $relative = '/' . trim(substr($path, strlen(self::PREFIX)), '/');
        $pathKnown = false;
        foreach (self::ROUTES as $candidate) {
            if (preg_match('#^' . $candidate[1] . '$#D', $relative, $match) === 1) {
                $pathKnown = true;
                if ($candidate[0] === $method) {
                    return [$candidate, array_filter($match, 'is_string', ARRAY_FILTER_USE_KEY), true];
                }
            }
        }

        return [null, [], $pathKnown];
    }

    /**
     * Der Kopf Authorization. Unter Apache mit PHP-FPM kommt er nur über die
     * Umgebungsvariable aus public/.htaccess an, nach der internen Umleitung
     * mit vorangestelltem REDIRECT_.
     */
    private static function authorizationHeader(): string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (is_string($_SERVER[$key] ?? null) && $_SERVER[$key] !== '') {
                return $_SERVER[$key];
            }
        }
        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp((string) $name, 'Authorization') === 0) {
                    return (string) $value;
                }
            }
        }

        return '';
    }

    /** Für Tests und die Beschreibung: die Routentabelle. @return list<array{0: string, 1: string, 2: string, 3: bool, 4?: bool}> */
    public static function routes(): array
    {
        return self::ROUTES;
    }

    // --- Endpunkte --------------------------------------------------------

    /**
     * Kurzauskunft ohne Schlüssel, damit eine App eine eingegebene Adresse prüfen
     * kann. Bewusst ohne Versionsnummer: die verrät Fremden nur, was zu suchen wäre.
     */
    private function info(): array
    {
        return ['name' => 'Sernuvio', 'api' => 1, 'app_login' => App::config('auth.app_login', true) === true];
    }

    /**
     * Anmeldung einer App: E-Mail, Passwort und — wenn eingerichtet — der zweite
     * Faktor gegen einen eigenen API-Schlüssel. Gleiche Regeln wie im Browser:
     * Sperre über LoginGuard, gleiche Meldung für falsche E-Mail und falsches
     * Passwort, Administratoren nur aus den erlaubten Netzen.
     *
     * {"email", "password", "code"?, "device_id"?, "device_name"?, "scope"?: "write"|"read"}
     */
    private function login(array $params, array $body): array
    {
        if (App::config('auth.app_login', true) !== true) {
            throw new ApiError(403, 'app_login_disabled', t('api.app_login_disabled'));
        }
        $text = static fn (string $key, int $max): string => is_string($body[$key] ?? null)
            ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $body[$key])), 0, $max) : '';
        $email = $text('email', 254);
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $scope = in_array($body['scope'] ?? 'write', ApiTokens::SCOPES, true) ? (string) ($body['scope'] ?? 'write') : 'write';

        // Auch ein Benutzername gilt. Gezählt wird immer auf die Adresse des Kontos, siehe AuthController
        $users = new UserRepository();
        $user = $email === '' ? null : $users->findByLogin($email);
        $konto = (string) ($user['email'] ?? $email);
        $gesperrt = LoginGuard::lockedFor($konto);
        if ($gesperrt !== null) {
            header('Retry-After: ' . $gesperrt);
            throw new ApiError(429, 'locked', t('auth.locked', ['minutes' => (int) ceil($gesperrt / 60)]));
        }

        if (!Auth::passwordMatches($user, $password)) {
            LoginGuard::recordFailure($konto);
            AuditLog::record('login_failed', $email, 'app');
            throw new ApiError(401, 'invalid_credentials', t('auth.invalid'));
        }
        if (!Auth::networkAllows($user)) {
            LoginGuard::recordFailure($konto);
            AuditLog::record('login_blocked_network', $email, 'app');
            throw new ApiError(403, 'network_blocked', t('auth.admin_network'));
        }
        $userId = (int) $user['id'];
        if (SecondFactor::required($userId)) {
            $code = $text('code', 64);
            if ($code === '') {
                // Kein Fehlversuch: die App fragt jetzt nach dem Code
                throw new ApiError(401, 'second_factor_required', t('login.twofa_title'));
            }
            if (!SecondFactor::verify($userId, $code)) {
                LoginGuard::recordFailure($konto);
                throw new ApiError(401, 'second_factor_invalid', t('auth.second_factor_invalid'));
            }
        }
        if (Router::lacksSecondFactor($user)) {
            throw new ApiError(403, 'second_factor_required_for_admins', t('security.2fa_required_flash'));
        }
        LoginGuard::clear($konto);

        $device = (string) preg_replace('/[^A-Za-z0-9-]/', '', $text('device_id', 64));
        $geraet = $text('device_name', 60);
        $now = time();
        $neu = ApiTokens::generate();
        $ablauf = ApiTokens::expiry(max(1, (int) App::config('auth.app_token_days', 90)), $now);
        (new ApiTokenRepository())->createForApp($userId, 'App: ' . ($geraet !== '' ? $geraet : 'iOS'), $device,
            $neu['lookup'], $neu['hash'], $scope, $ablauf, (int) ($user['session_version'] ?? 1),
            date('Y-m-d H:i:s', $now), ApiTokens::MAX_APPS_PER_USER);
        $konto = $users->find($userId) ?? [];
        AuditLog::record('login_ok', (string) ($konto['email'] ?? $email), 'app', $konto);

        return [
            'token' => $neu['token'], 'scope' => $scope, 'expires_at' => $ablauf,
            'user' => ['id' => $userId, 'name' => (string) ($konto['name'] ?? ''), 'email' => (string) ($konto['email'] ?? ''),
                'role' => (string) ($konto['role'] ?? '')],
        ];
    }

    /** Abmelden: der eigene Schlüssel wird gelöscht. Auch mit „Nur lesen“ erlaubt. */
    private function logout(): array
    {
        (new ApiTokenRepository())->revoke((int) $this->token['id']);

        return ['revoked' => true];
    }

    private function panelScreen(array $params): never
    {
        AppBridge::run('GET', $params['path'], [], $this->token);
    }

    private function panelAction(array $params, array $body): never
    {
        AppBridge::run('POST', $params['path'], $body, $this->token);
    }

    private function me(): array
    {
        $user = Auth::user() ?? [];

        return [
            'id' => (int) $user['id'], 'name' => (string) $user['name'], 'email' => (string) $user['email'],
            'role' => (string) $user['role'],
            'token' => ['name' => (string) $this->token['name'], 'scope' => (string) $this->token['scope'],
                'kind' => (string) ($this->token['kind'] ?? 'manual'), 'expires_at' => $this->token['expires_at']],
            'version' => (string) App::config('version', ''),
            // Zeiten ohne Zone, etwa von Sicherungen, sind Ortszeit des Servers
            'timezone' => CronManager::timezone(),
            'features' => ['steam' => Auth::isAdmin() && SteamManager::ready(), 'containers' => DockerApps::available(), 'vms' => VmManager::ready() && (VmManager::mayCreate($user) || (new VmRepository())->hasOwned((int) $user['id'])), 'terminal' => $this->terminalAllowed(), 'push' => PushSender::isEnabled(), 'log_search' => LogManager::isEnabled(),
                'panel_update' => Auth::isAdmin() && UpdateManager::isEnabled()],
            // Farbe des Themes, damit die App dazu passt; null ohne Theme
            'accent' => Themes::accent(),
        ];
    }

    /** Was gerade Aufmerksamkeit braucht (Core\Alerts), nur aus gespeicherten Ständen. */
    private function alerts(): array
    {
        $repository = new WebsiteRepository();
        $id = (int) Auth::id();

        return Alerts::collect(Auth::isAdmin() ? $repository->all() : $repository->allForUser($id), Auth::isAdmin(), $id);
    }

    /** Virtuelle Maschinen, die dieses Konto sieht. */
    private function vms(): array
    {
        $stand = VmManager::ready() ? VmManager::status() : null;

        return array_map(static fn (array $vm): array => self::vmData($vm, $stand), (new VmRepository())->all(Auth::isAdmin() ? null : (int) Auth::id()));
    }

    private function vm(array $params): array
    {
        return self::vmData(self::ownVm($params), VmManager::ready() ? VmManager::status() : null);
    }

    private function vmPower(array $params): array
    {
        $vm = self::ownVm($params);
        VmManager::power($vm, (string) $params['action']);

        return self::vmData($vm, VmManager::status());
    }

    /** Spieleserver mit SteamCMD gehören dem Betreiber; Kunden bekommen eine leere Liste. */
    private function steamServers(): array
    {
        $stand = Auth::isAdmin() && SteamManager::ready() ? SteamManager::status() : null;

        return $stand === null ? [] : array_map(static fn (array $s): array => self::steamData($s, $stand), (new SteamRepository())->all());
    }

    private function steamServer(array $params): array
    {
        return self::steamData(self::ownSteam($params), SteamManager::status());
    }

    private function steamLog(array $params): array
    {
        return ['log' => SteamManager::log((int) self::ownSteam($params)['id'])];
    }

    private function steamPower(array $params): array
    {
        $s = self::ownSteam($params);
        SteamManager::power($s, (string) $params['action']);

        return self::steamData($s, SteamManager::status());
    }

    private function steamCommand(array $params, array $body): array
    {
        SteamManager::send(self::ownSteam($params), is_string($body['line'] ?? null) ? $body['line'] : '');

        return ['ok' => true];
    }

    /** @return array<string, mixed> */
    private static function ownSteam(array $params): array
    {
        return (Auth::isAdmin() && SteamManager::ready() ? SteamManager::find((int) $params['id']) : null) ?? throw new ApiError(404, 'not_found', t('steam.error.unknown'));
    }

    /** Einstellungen bleiben draußen: Darin stehen Kennwörter. @return array<string, mixed> */
    private static function steamData(array $s, array $stand): array
    {
        $m = $stand['servers'][(int) $s['id']] ?? null;
        $job = $m['job'] ?? null;

        return ['id' => (int) $s['id'], 'name' => (string) $s['name'], 'game' => (string) $s['game'], 'game_name' => SteamCatalog::name((string) $s['game']),
            'status' => $m['status'] ?? 'unknown', 'installed' => $m['installed'] ?? false,
            'address' => $m === null ? '' : $stand['address'], 'port' => $m['port'] ?? null, 'ports' => $m['ports'] ?? [],
            'job' => $job === null ? null : ['error' => $job['state'] === 'failed' ? SteamManager::jobError($job['error']) : ''] + $job,
            'memory_mb' => (int) $s['memory_mb'], 'cpu' => (int) $s['cpu'], 'memory_used' => $m['memory_used'] ?? null, 'disk_used' => $m['size'] ?? null,
            'since' => ($m['since'] ?? 0) > 0 && $m['status'] === 'running' ? gmdate('c', $m['since']) : null,
            'updated' => ($m['updated'] ?? 0) > 0 ? gmdate('c', $m['updated']) : null, 'restarts' => $m['restarts'] ?? 0];
    }

    /** Container der eigenen Webseiten, für Administratoren alle des Servers. @return list<array<string, mixed>> */
    private function containers(): array
    {
        $admin = Auth::isAdmin();
        if (!DockerApps::available()) {
            return [];
        }
        $repository = new WebsiteRepository();
        $seiten = array_filter(array_column($admin ? $repository->all() : $repository->allForUser((int) Auth::id()), null, 'id'), DockerApps::allowedOnWebsite(...));
        $apps = array_intersect_key((new DockerAppRepository())->all(), $seiten);
        if ($apps === [] && !$admin) {
            return [];
        }

        return DockerApps::inventory(DockerApps::overview()['containers'], $apps, $seiten, $admin,
            $admin ? array_column((new ContainerRepository())->all(), 'name', 'id') : []);
    }

    /** Eigene Container des Administrators. @return array<string, mixed> */
    private function containerService(array $params): array
    {
        $c = Auth::isAdmin() ? Containers::find((int) $params['id']) : null;
        if ($c === null) {
            throw new ApiError(404, 'not_found', t('ct.unknown'));
        }
        $params['action'] === 'update' ? Containers::update($c) : Containers::power($c, (string) $params['action']);

        return ['ok' => true];
    }

    /** @return array<string, mixed> */
    private function dockerService(array $params): array
    {
        $site = $this->site($params);
        if (!DockerApps::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', DockerApps::unavailableReason($site));
        }
        $ergebnis = DockerApps::service($site, (string) $params['action']);
        $warnung = $ergebnis['vhost'] ? $this->applyVhost($site) : '';
        if (!$ergebnis['ok']) {
            throw new ApiError(409, 'service_failed', $ergebnis['output'] !== '' ? $ergebnis['output'] : t('docker.service_failed'));
        }

        return ['ok' => true, 'warning' => $warnung];
    }

    /** @return array<string, mixed> */
    private static function ownVm(array $params): array
    {
        return VmManager::find((int) $params['id'], Auth::user() ?? []) ?? throw new ApiError(404, 'not_found', t('vms.error.unknown'));
    }

    /** @param ?array<string, mixed> $stand siehe VmManager::normalize() @return array<string, mixed> */
    private static function vmData(array $vm, ?array $stand): array
    {
        $m = $stand['machines'][(int) $vm['id']] ?? null;

        return ['id' => (int) $vm['id'], 'name' => (string) $vm['name'], 'type' => (string) $vm['type'], 'image' => (string) $vm['image'],
            'cpu' => (int) $vm['cpu'], 'memory_mb' => (int) $vm['memory_mb'], 'disk_gb' => (int) $vm['disk_gb'],
            'status' => $m['status'] ?? 'unknown', 'job' => $m['job'] ?? null, 'address' => $m === null ? '' : ($m['address'] ?: $stand['address']),
            'memory_used' => $m['memory_used'] ?? null, 'disk_used' => $m['disk_used'] ?? null,
            'ports' => $m['ports'] ?? [], 'snapshots' => $m['snapshots'] ?? [], 'created_at' => (string) $vm['created_at']];
    }

    private function plans(): array
    {
        $this->customerAdmin();

        return array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'name' => (string) $p['name'], 'description' => (string) $p['description'],
            'limits' => array_map('intval', array_filter($p, static fn (string $k): bool => str_starts_with($k, 'max_'), ARRAY_FILTER_USE_KEY))], (new PlanRepository())->all());
    }

    private function customers(): array
    {
        $this->customerAdmin();
        $email = is_string($_GET['email'] ?? null) ? trim($_GET['email']) : '';

        return array_map(static fn (array $u): array => Customers::data($u), array_values(array_filter(Customers::all(),
            static fn (array $u): bool => $email === '' || strcasecmp((string) $u['email'], $email) === 0)));
    }

    private function customer(array $params): array
    {
        return Customers::data($this->ownCustomer($params), true);
    }

    private function createCustomer(array $params, array $body): array
    {
        $this->customerAdmin();
        try {
            $user = Customers::create($this->text($body, 'email'), $this->text($body, 'name'), is_string($body['password'] ?? null) ? $body['password'] : '', self::planOf($body));
        } catch (\DomainException) {
            throw new ApiError(409, 'exists', t('flash.user_exists'));
        }

        return Customers::data($user);
    }

    private function customerAction(array $params, array $body): array
    {
        $user = $this->ownCustomer($params);
        set_time_limit(0);
        ignore_user_abort(true);
        $notes = [];
        switch ($params['action']) {
            case 'plan': Customers::changePlan($user, self::planOf($body)); break;
            case 'password': Customers::changePassword($user, is_string($body['password'] ?? null) ? $body['password'] : ''); break;
            case 'suspend': $notes = Customers::suspend($user, $this->text($body, 'reason')); break;
            case 'unsuspend': $notes = Customers::unsuspend($user); break;
            case 'login': return ['url' => Customers::loginLink($user), 'expires_in' => Customers::LINK_SECONDS];
            default:
                // Wie in der Oberfläche: Wer löscht, nennt, was er löscht
                if (strcasecmp($this->text($body, 'confirm'), (string) $user['email']) !== 0) {
                    throw new ApiError(422, 'confirm_required', t('customers.confirm_email'));
                }

                return ['deleted' => true, 'notes' => Customers::delete($user, ($body['purge'] ?? false) === true)];
        }

        return Customers::data((array) Customers::find((int) $user['id'])) + ['notes' => $notes];
    }

    private function customerAdmin(): void
    {
        if (!Customers::mayManage()) {
            throw new ApiError(403, 'forbidden', 'Administrators and resellers only.');
        }
    }

    /** @return array<string, mixed> */
    private function ownCustomer(array $params): array
    {
        $this->customerAdmin();

        return Customers::find((int) $params['id']) ?? throw new ApiError(404, 'not_found', t('flash.user_not_found'));
    }

    private static function planOf(array $body): int|string
    {
        $plan = $body['plan'] ?? '';

        return is_int($plan) || is_string($plan) ? $plan : '';
    }

    private function createWebsite(array $params, array $body): array
    {
        $kunde = isset($body['customer_id']) ? $this->ownCustomer(['id' => $body['customer_id']]) : null;
        if ($kunde === null && Auth::isAdmin()) {
            throw new ApiError(422, 'customer_required', t('customers.website_needs_customer'));
        }
        $wp = is_array($body['wordpress'] ?? null) ? $body['wordpress'] : null;
        $ergebnis = Customers::createWebsite($kunde ?? (array) Auth::user(), $this->text($body, 'domain'), $this->text($body, 'name'), $wp === null ? null : [
            'username' => $this->text($wp, 'username'), 'email' => $this->text($wp, 'email'), 'password' => is_string($wp['password'] ?? null) ? $wp['password'] : '',
        ]);

        return $this->websiteData($ergebnis['site']) + ['problem' => $ergebnis['problem']];
    }

    private function deleteWebsite(array $params, array $body): array
    {
        $site = $this->site($params);
        if (!Auth::isAdmin() && (int) $site['owner_id'] !== Auth::id()) {
            throw new ApiError(403, 'forbidden', t('flash.website_not_found'));
        }
        if (strcasecmp($this->text($body, 'confirm'), (string) $site['domain']) !== 0) {
            throw new ApiError(422, 'confirm_required', t('flash.db_confirm_mismatch', ['name' => (string) $site['domain']]));
        }
        set_time_limit(0);
        ignore_user_abort(true);
        $lock = ClusterHosting::lock();

        return ['deleted' => true, 'notes' => HostedWebsiteController::remove($site)];
    }

    private function createDatabase(array $params, array $body): array
    {
        $site = $this->site($params);
        if (!HostedSite::validKey($site['hosting_key'] ?? null) || (!Auth::isAdmin() && (int) $site['owner_id'] !== Auth::id())) {
            throw new ApiError(409, 'unavailable', t('api.website_not_hosted'));
        }
        $art = $this->text($body, 'kind') ?: 'mysql';

        return HostedWebsiteController::createDatabase($site, $art, strtolower($this->text($body, 'name')));
    }

    private function websites(): array
    {
        $repository = new WebsiteRepository();
        $rows = Auth::isAdmin() ? $repository->all() : $repository->allForUser((int) Auth::id());

        return array_map([$this, 'websiteData'], $rows);
    }

    private function website(array $params): array
    {
        return $this->websiteData($this->site($params));
    }

    /** Das Vorschaubild als PNG, die einzige Antwort ohne JSON; ?size=klein für Listen. */
    private function screenshot(array $params): never
    {
        $id = (int) $this->site($params)['id'];
        $bilder = new ScreenshotManager();
        $datei = $bilder->file($id, ($_GET['size'] ?? '') === 'klein');
        if (!is_file($datei)) {
            $datei = $bilder->file($id);
        }
        if (!ScreenshotManager::isEnabled() || !is_file($datei)) {
            throw new ApiError(404, 'not_found', 'No screenshot yet.');
        }
        header('Content-Type: image/png');
        header('Content-Length: ' . (string) filesize($datei));
        readfile($datei);
        exit;
    }

    private function databases(array $params): array
    {
        $site = $this->site($params);
        if ($this->remote($site)) {
            $data = ClusterHosting::request($site, 'db-inspect', [], 3, 15);
            $list = [];
            foreach ((array) ($data['entries'] ?? []) as $entry) {
                if (is_array($entry)) {
                    $list[] = ['kind' => (string) ($entry['kind'] ?? ''), 'name' => (string) ($entry['name'] ?? $entry['resource'] ?? '')];
                }
            }

            return $list;
        }
        // Lokal wie in der Oberfläche nur für Administratoren
        if (!Auth::isAdmin()) {
            throw new ApiError(403, 'forbidden', 'Databases of local websites are visible to administrators only.');
        }

        return array_map(static fn (array $row): array => ['kind' => 'mysql', 'name' => (string) $row['name'],
            'users' => (int) $row['user_count']], (new DatabaseRepository())->forWebsite((int) $site['id']));
    }

    /** Inhalt eines Ordners im Dokumentenverzeichnis: ?path=ordner/unterordner */
    private function files(array $params): array
    {
        $site = $this->fileSite($params);
        $path = $this->queryPath();
        $liste = SiteFiles::request($site, 'list', ['path' => $path]);

        return ['path' => $path, 'parent' => $path === '' ? null : (string) ($liste['parent'] ?? ''),
            'entries' => array_map(static fn (array $e): array => [
                'name' => (string) $e['name'], 'path' => (string) $e['path'], 'is_dir' => (bool) $e['is_dir'],
                'is_link' => (bool) $e['is_link'], 'outside' => (bool) $e['outside'], 'managed' => (bool) $e['managed'],
                'size' => $e['size'] === null ? null : (int) $e['size'], 'modified' => (int) $e['modified'],
                'writable' => (bool) $e['writable'],
            ], array_values(array_filter((array) ($liste['entries'] ?? []), 'is_array')))];
    }

    /** Inhalt einer Textdatei: ?path=index.php. `hash` geht beim Speichern wieder mit. */
    private function readFile(array $params): array
    {
        $site = $this->fileSite($params);
        $path = $this->queryPath();
        $inhalt = (string) (SiteFiles::request($site, 'read', ['path' => $path])['content'] ?? '');
        // JSON kennt nur UTF-8. Ersetzte Zeichen landeten beim Speichern in der Datei.
        if (!mb_check_encoding($inhalt, 'UTF-8')) {
            throw new ApiError(422, 'not_utf8', t('files.not_utf8'));
        }

        return ['path' => $path, 'content' => $inhalt, 'hash' => sha1($inhalt)];
    }

    /** Textdatei speichern: {"path": "index.php", "content": "…", "hash": "…"} */
    private function saveFile(array $params, array $body): array
    {
        $site = $this->fileSite($params);
        if (!is_string($body['path'] ?? null) || $body['path'] === '' || !is_string($body['content'] ?? null)) {
            throw new ApiError(422, 'invalid', 'path and content are required.');
        }
        $lock = ClusterHosting::lock();
        SiteFiles::change($site, 'save', ['path' => $body['path'], 'content' => $body['content']]
            + (is_string($body['hash'] ?? null) ? ['hash' => $body['hash']] : []));

        return ['saved' => true, 'hash' => sha1($body['content']), 'message' => t('flash.file_saved')];
    }

    /** Anlegen, umbenennen, löschen: {"action": "create-file", "path": "ordner", "name": "neu.txt"} */
    private function changeFile(array $params, array $body): array
    {
        $site = $this->fileSite($params);
        $meldungen = ['create-file' => 'flash.file_created', 'create-directory' => 'flash.folder_created',
            'rename' => 'flash.file_renamed', 'delete' => 'flash.file_deleted', 'unzip' => 'zip.extracted'];
        $aktion = $body['action'] ?? null;
        $path = $body['path'] ?? '';
        $name = $body['name'] ?? '';
        if (!is_string($aktion) || !isset($meldungen[$aktion]) || !is_string($path) || !is_string($name)) {
            throw new ApiError(422, 'invalid', 'action must be one of ' . implode(', ', array_keys($meldungen)) . '.');
        }
        $lock = ClusterHosting::lock();
        $ergebnis = SiteFiles::change($site, $aktion, ['path' => $path, 'name' => trim($name), 'replace' => ($body['replace'] ?? false) === true ? '1' : '']);

        return ['ok' => true, 'message' => $aktion === 'unzip' ? SiteFiles::unzipped($ergebnis) : t($meldungen[$aktion])];
    }

    private function backups(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'backups', false);
        if ($this->remote($site)) {
            $data = HostedBackups::normalize(ClusterHosting::request($site, 'backup-status', [], 3, 15), bytes_text(...));

            return ['busy' => $data['busy'], 'schedule' => $data['schedule'], 'keep' => $data['keep'],
                'backups' => array_map(static fn (array $b): array => ['id' => $b['id'], 'created_at' => $b['created_at'],
                    'size' => $b['size_text'], 'contents' => $b['contents_list'], 'databases' => $b['databases_list'],
                    'exists' => $b['exists']], $data['list'])];
        }
        $manager = new BackupManager();
        $repository = new BackupRepository();
        $id = (int) $site['id'];

        return [
            'busy' => $manager->isRunning($id) || $repository->hasRunningJob($id),
            'schedule' => (string) ($site['backup_schedule'] ?? ''), 'keep' => (int) ($site['backup_keep'] ?? 0),
            'backups' => array_map(static fn (array $b): array => [
                'id' => (int) $b['id'], 'created_at' => (string) $b['created_at'], 'size' => bytes_text((int) $b['size_bytes']),
                'contents' => array_values(array_filter(explode(',', (string) $b['contents']))),
                'databases' => array_values(array_filter(explode(',', (string) $b['databases']))),
                'exists' => $manager->exists($id, (string) $b['filename']),
            ], $repository->forWebsite($id)),
        ];
    }

    private function createBackup(array $params, array $body): array
    {
        $site = $this->site($params);
        $this->feature($site, 'backups', true);
        $scope = array_values(array_filter([
            ($body['files'] ?? true) === true ? 'files' : '',
            ($body['databases'] ?? true) === true ? 'databases' : '',
        ]));
        if ($scope === []) {
            throw new ApiError(422, 'invalid', t('flash.backup_scope_empty'));
        }
        if ($this->remote($site)) {
            ClusterHosting::request($site, 'backup-create', ['scope' => $scope]);
            AuditLog::record('backup_created', (string) $site['domain'], 'api');

            return ['started' => true];
        }
        if (!BackupManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.backup_off'));
        }
        $manager = new BackupManager();
        $repository = new BackupRepository();
        $id = (int) $site['id'];
        if ($manager->isRunning($id) || $repository->hasRunningJob($id)) {
            throw new ApiError(409, 'busy', t('flash.backup_busy'));
        }
        if (($problem = $manager->problem()) !== '') {
            throw new ApiError(409, 'unavailable', $problem);
        }
        $manager->start($repository->startJob($id, BackupManager::ACTION_CREATE, BackupManager::cleanScope($scope),
            'manual', CronManager::stamp()));
        AuditLog::record('backup_created', (string) $site['domain'], 'api');

        return ['started' => true];
    }

    /**
     * Erstes Zertifikat anfordern: {"email": "…"} optional. Prüft vorher die
     * Erreichbarkeit wie der Knopf im Panel (CertActions::request).
     */
    private function requestCertificate(array $params, array $body): array
    {
        $site = $this->site($params);
        $this->feature($site, 'tls', true);
        $email = is_string($body['email'] ?? null) ? mb_substr(trim($body['email']), 0, 254) : '';
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new ApiError(422, 'invalid_email', t('api.invalid_email'));
        }
        if ($this->remote($site)) {
            $ssl = HostedCertificates::normalize(ClusterHosting::request($site, 'cert-request', ['email' => $email]));
            if (!AcmeCheck::passed($ssl['checks'] ?? [])) {
                return ['started' => false, 'message' => t('cert.check_failed'), 'checks' => self::acmeChecks($ssl['checks'] ?? [])];
            }
            AuditLog::record('certificate_requested', (string) $site['domain'], 'api');

            return ['started' => true, 'message' => t('flash.cert_requested'), 'checks' => []];
        }
        if (!CertManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('cert.disabled'));
        }
        try {
            $ergebnis = CertActions::request($site, new CertManager(), $email);
        } catch (RuntimeException $fehler) {
            throw new ApiError(409, 'busy', $fehler->getMessage());
        }

        return ['started' => $ergebnis['started'],
            'message' => implode("\n", array_column(array_filter($ergebnis['messages'], static fn (array $m): bool => $m[0] !== 'output'), 1)),
            'checks' => $ergebnis['started'] ? [] : self::acmeChecks($ergebnis['checks'])];
    }

    /** HTTPS einschalten, sobald ein passendes Zertifikat da ist (CertActions::activate). */
    private function activateCertificate(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'tls', true);
        if ($this->remote($site)) {
            $ssl = HostedCertificates::normalize(ClusterHosting::request($site, 'cert-activate'));
            if (!$ssl['ssl_enabled']) {
                throw new ApiError(409, 'rejected', t('flash.vhost_failed'));
            }

            return ['ok' => true, 'message' => t('flash.cert_activated')];
        }
        if (!CertManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('cert.disabled'));
        }
        $ergebnis = CertActions::activate($site, new CertManager());
        $text = implode("\n", array_column(array_filter($ergebnis['messages'], static fn (array $m): bool => $m[0] !== 'output'), 1));
        if (!$ergebnis['ok']) {
            throw new ApiError(409, 'rejected', $text !== '' ? $text : t('flash.vhost_failed'));
        }
        AuditLog::record('https_enabled', (string) $site['domain'], 'api');

        return ['ok' => true, 'message' => $text];
    }

    /** Prüfpunkte der Erreichbarkeit, schlank für die App. @return list<array<string, mixed>> */
    private static function acmeChecks(array $checks): array
    {
        $liste = [];
        foreach ($checks as $check) {
            if (is_array($check)) {
                $status = (string) ($check['status'] ?? '');
                $liste[] = ['host' => (string) ($check['host'] ?? ''), 'address' => (string) ($check['address'] ?? ''),
                    'ok' => in_array($status, ['ok', 'ok_redirect'], true), 'status' => $status,
                    'message' => t('cert.check_' . preg_replace('/[^a-z_]/', '', $status), [
                        'code' => (int) ($check['code'] ?? 0), 'url' => (string) ($check['location'] ?? '')])];
            }
        }

        return $liste;
    }

    /** Traffic der letzten 30 Tage, Summe des Monats und der Erreichbarkeits-Wächter. */
    private function stats(array $params): array
    {
        $site = $this->site($params);
        $monitor = new MonitorManager();
        $id = (int) $site['id'];
        $tage = array_map(static fn (array $t): array => ['day' => (string) $t['day'], 'bytes' => (int) $t['bytes'],
            'requests' => (int) $t['requests'], 'errors' => (int) $t['errors']], $monitor->trafficDays($id, 30));

        return ['traffic_days' => $tage, 'month' => $monitor->trafficOfMonth($id), 'uptime' => UptimeMonitor::summary($site)];
    }

    /** Erreichbarkeits-Wächter je Webseite ein- oder ausschalten: {"enabled": true} */
    private function setUptime(array $params, array $body): array
    {
        $site = $this->site($params);
        if (!is_bool($body['enabled'] ?? null)) {
            throw new ApiError(422, 'invalid', 'enabled must be true or false.');
        }
        (new UptimeRepository())->setEnabled((int) $site['id'], $body['enabled']);
        AuditLog::record('uptime_settings', (string) $site['domain'], ($body['enabled'] ? 'on' : 'off') . ' api');

        return ['enabled' => $body['enabled'], 'message' => t($body['enabled'] ? 'uptime.enabled_saved' : 'uptime.disabled_saved')];
    }

    /**
     * Sicherung einspielen: {"files": true, "databases": true, "clean": false}.
     * clean leert vorher das Dokumentenverzeichnis, wie das Häkchen in der Oberfläche.
     */
    private function restoreBackup(array $params, array $body): array
    {
        $site = $this->site($params);
        $this->feature($site, 'backups', true);
        $scope = array_values(array_filter([
            ($body['files'] ?? true) === true ? 'files' : '',
            ($body['databases'] ?? true) === true ? 'databases' : '',
        ]));
        if ($scope === []) {
            throw new ApiError(422, 'invalid', t('flash.backup_scope_empty'));
        }
        $clean = ($body['clean'] ?? false) === true;
        $backupId = (int) $params['backup'];
        if ($this->remote($site)) {
            ClusterHosting::request($site, 'backup-restore', ['backup' => $backupId, 'scope' => $scope, 'clean' => $clean]);
            AuditLog::record('backup_restored', (string) $site['domain'], 'api');

            return ['started' => true, 'message' => t('flash.backup_restore_started')];
        }
        if (!BackupManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.backup_off'));
        }
        $manager = new BackupManager();
        $repository = new BackupRepository();
        $id = (int) $site['id'];
        $backup = $repository->find($backupId);
        if ($backup === null || (int) $backup['website_id'] !== $id || !$manager->exists($id, (string) $backup['filename'])) {
            throw new ApiError(404, 'not_found', t('flash.backup_missing'));
        }
        if ($manager->isRunning($id) || $repository->hasRunningJob($id)) {
            throw new ApiError(409, 'busy', t('flash.backup_busy'));
        }
        if (($problem = $manager->problem()) !== '') {
            throw new ApiError(409, 'unavailable', $problem);
        }
        $manager->start($repository->startJob($id, BackupManager::ACTION_RESTORE, BackupManager::cleanScope($scope),
            'manual', CronManager::stamp(), $backupId, $clean));
        AuditLog::record('backup_restored', (string) $site['domain'], 'api');

        return ['started' => true, 'message' => t('flash.backup_restore_started')];
    }

    private function certificate(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'tls', false);
        if ($this->remote($site)) {
            $data = HostedCertificates::normalize(ClusterHosting::request($site, 'cert-status', [], 3, 15));

            return ['state' => $data['cert']['state'], 'domains' => $data['cert']['domains'],
                'expires_at' => $data['cert']['expires_at'], 'days_left' => $data['cert']['days_left'],
                'covers' => $data['covers'], 'https' => $data['ssl_enabled'], 'busy' => (bool) ($data['busy'] ?? false)];
        }
        if (!CertManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('cert.disabled'));
        }
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        $status = $manager->status($domain);
        $needed = array_merge([$domain], Hosting::parseAliases((string) $site['aliases'], $domain));

        return ['state' => $status['state'], 'domains' => $status['domains'], 'expires_at' => $status['expires_at'],
            'days_left' => $status['days_left'], 'covers' => $manager->covers($status, $needed),
            'https' => (bool) $site['ssl_enabled'], 'busy' => $manager->hasUnfinishedJob($domain), 'own' => $status['source'] === 'custom'];
    }

    /** Zertifikat erneuern, wie der Knopf im Reiter Sicherheit. Anfordern bleibt in der Oberfläche (Prüfung der Erreichbarkeit). */
    private function renewCertificate(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'tls', true);
        if ($this->remote($site)) {
            ClusterHosting::request($site, 'cert-renew');
            AuditLog::record('certificate_renewed', (string) $site['domain'], 'api');

            return ['started' => true, 'message' => t('flash.cert_renewing')];
        }
        if (!CertManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('cert.disabled'));
        }
        $manager = new CertManager();
        $domain = (string) $site['domain'];
        if ($manager->status($domain)['state'] === 'none') {
            throw new ApiError(409, 'no_certificate', t('api.cert_none'));
        }
        if ($manager->hasUnfinishedJob($domain)) {
            throw new ApiError(409, 'busy', t('cert.job_exists'));
        }
        $manager->startWorker($manager->createJob('renew', $domain, [], ''));
        AuditLog::record('certificate_renewed', $domain, 'api');

        return ['started' => true, 'message' => t('flash.cert_renewing')];
    }

    private function cron(array $params): array
    {
        $site = $this->site($params);
        if ($this->remote($site)) {
            $keep = array_flip(['id', 'name', 'type', 'target', 'schedule', 'enabled', 'last_status', 'last_run_at', 'next', 'problem']);

            return array_map(static fn (array $task): array => array_intersect_key($task, $keep),
                HostedCron::normalize(ClusterHosting::request($site, 'cron-status', [], 3, 15))['tasks']);
        }

        return array_map(static fn (array $task): array => [
            'id' => (int) $task['id'], 'name' => (string) $task['name'], 'type' => (string) $task['type'],
            'target' => (string) $task['target'], 'schedule' => (string) $task['schedule'], 'enabled' => (int) $task['enabled'],
            'last_status' => (string) ($task['last_status'] ?? ''), 'last_run_at' => (string) ($task['last_run_at'] ?? ''),
        ], (new CronRepository())->forWebsite((int) $site['id']));
    }

    private function runCron(array $params): array
    {
        $site = $this->site($params);
        $taskId = (int) $params['task'];
        if ($this->remote($site)) {
            ClusterHosting::request($site, 'cron-run', ['task' => $taskId]);

            return ['started' => true];
        }
        if (!CronManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.cron_off'));
        }
        $task = (new CronRepository())->find($taskId);
        if ($task === null || (int) $task['website_id'] !== (int) $site['id']) {
            throw new ApiError(404, 'not_found', t('flash.cron_not_found'));
        }
        if ((string) ($task['running_since'] ?? '') !== '') {
            throw new ApiError(409, 'busy', t('flash.cron_busy'));
        }
        $cron = new CronManager();
        if (($problem = $cron->problem($task, $site)) !== '') {
            throw new ApiError(409, 'unavailable', $problem);
        }
        $cron->startTask($taskId);

        return ['started' => true];
    }

    /** Aufgabe ein- oder ausschalten; Antwort mit dem neuen Zustand. */
    private function toggleCron(array $params): array
    {
        $site = $this->site($params);
        $taskId = (int) $params['task'];
        if ($this->remote($site)) {
            ClusterHosting::request($site, 'cron-toggle', ['task' => $taskId]);
            $task = array_values(array_filter(HostedCron::normalize(ClusterHosting::request($site, 'cron-status', [], 3, 15))['tasks'],
                static fn (array $t): bool => (int) ($t['id'] ?? 0) === $taskId))[0] ?? null;

            return ['enabled' => $task === null ? null : (bool) $task['enabled']];
        }
        if (!CronManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.cron_off'));
        }
        $repository = new CronRepository();
        $task = $repository->find($taskId);
        if ($task === null || (int) $task['website_id'] !== (int) $site['id']) {
            throw new ApiError(404, 'not_found', t('flash.cron_not_found'));
        }
        $an = (int) $task['enabled'] !== 1;
        if ($an && ($problem = (new CronManager())->problem($task, $site)) !== '') {
            throw new ApiError(409, 'unavailable', $problem);
        }
        $repository->setEnabled($taskId, $an);

        return ['enabled' => $an, 'message' => $an ? t('flash.cron_enabled') : t('flash.cron_disabled')];
    }

    private function git(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'git', false);
        if ($this->remote($site)) {
            $data = HostedGit::normalize(ClusterHosting::request($site, 'git-status', [], 3, 15));
            $repo = $data['repository'];

            return $repo === null ? ['connected' => false] : [
                'connected' => true, 'url' => $repo['url'], 'branch' => $repo['branch'], 'cloned' => $data['cloned'],
                'deployed_commit' => $repo['last_commit'], 'deployed_at' => $repo['last_deployed_at'],
                'behind' => $data['behind'], 'busy' => $data['busy'],
            ];
        }
        $repo = (new GitRepository())->forWebsite((int) $site['id']);
        if ($repo === null) {
            return ['connected' => false];
        }
        $git = new GitManager();

        return [
            'connected' => true, 'url' => (string) $repo['url'], 'branch' => (string) $repo['branch'],
            'cloned' => $git->isCloned($site) || $git->needsReclone($repo, $site), 'deployed_commit' => (string) ($repo['last_commit'] ?? ''),
            'deployed_at' => (string) ($repo['last_deployed_at'] ?? ''), 'behind' => $git->behind($repo, $site),
            'busy' => $git->hasUnfinishedJob((int) $repo['id']),
        ];
    }

    private function pullGit(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'git', true);
        if ($this->remote($site)) {
            $messages = HostedGit::messages(ClusterHosting::request($site, 'git-queue'));
        } else {
            if (!GitManager::isEnabled()) {
                throw new ApiError(409, 'disabled', t('flash.git_disabled'));
            }
            $repo = (new GitRepository())->findWithSecretForWebsite((int) $site['id']);
            if ($repo === null) {
                throw new ApiError(409, 'not_connected', t('flash.git_not_connected'));
            }
            $messages = GitActions::queue($site, $repo, null);
        }
        foreach ($messages as [$type, $text]) {
            if ($type === 'error') {
                throw new ApiError(409, 'rejected', $text);
            }
        }

        return ['queued' => true, 'messages' => array_column($messages, 1)];
    }

    /**
     * Node.js-Anwendung: Einstellungen ohne die Werte der Umgebung, dazu der Zustand.
     * Die Werte bleiben in der Oberfläche: darin stehen Zugangsdaten.
     */
    private function nodejs(array $params): array
    {
        $site = $this->site($params);
        if (!NodeApps::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', NodeApps::unavailableReason($site));
        }
        if ($this->remote($site)) {
            $info = ClusterHosting::request($site, 'nodejs-status', ['since' => 0])['info'] ?? [];
            $config = is_array($info['config'] ?? null) ? $info['config'] : NodeApps::defaults();
        } else {
            $config = NodeApps::config($site);
        }
        $status = (bool) ($config['configured'] ?? false) ? NodeApps::status($site) : null;

        return [
            'configured' => (bool) ($config['configured'] ?? false),
            'enabled' => (bool) ($config['enabled'] ?? false),
            'app_dir' => (string) ($config['app_dir'] ?? ''),
            'mode' => (string) ($config['mode'] ?? 'file'),
            'entry' => (string) ($config['entry'] ?? ''),
            'script' => (string) ($config['script'] ?? ''),
            'port' => isset($config['port']) ? (int) $config['port'] : null,
            'memory_mb' => (int) ($config['memory'] ?? 0),
            'env_names' => array_keys((array) ($config['env'] ?? [])),
            'state' => $status === null ? null : [
                'active' => (string) ($status['active'] ?? ''), 'pid' => (int) ($status['pid'] ?? 0),
                'memory_bytes' => $status['memory'] ?? null, 'restarts' => (int) ($status['restarts'] ?? 0),
                'since' => (string) ($status['since'] ?? ''),
            ],
        ];
    }

    private function nodejsService(array $params): array
    {
        $site = $this->site($params);
        $result = NodeApps::service($site, (string) $params['action']);
        if (!$result['ok']) {
            throw new ApiError(409, 'service_failed', $result['message'] !== '' ? $result['message'] : t('nodejs.service_failed'));
        }

        return ['ok' => true, 'active' => (string) ($result['status']['active'] ?? ''), 'warning' => $result['message']];
    }

    /** WordPress auf allen eigenen Webseiten: Version, offene Aktualisierungen, Prüfpunkte. */
    private function wordpressOverview(array $params): array
    {
        $repo = new WebsiteRepository();
        $liste = WordPress::overview(Auth::isAdmin() ? $repo->all() : $repo->ownedBy((int) Auth::id()));

        return ['sites' => array_map(fn (array $e): array => [
            'website_id' => (int) $e['website']['id'], 'domain' => (string) $e['website']['domain'],
            'version' => (string) $e['info']['version'], 'scanned_at' => (int) $e['info']['scanned'] ?: null,
        ] + $e['summary'] + ['checks' => array_column(WordPress::checks($e['info']), 'level', 'key'),
            'job' => $e['job']['state'] ?? null], $liste)];
    }

    /** WordPress einer Webseite: Stand des letzten Laufs, Einstellungen, laufender Vorgang. */
    private function wordpress(array $params): array
    {
        $site = $this->site($params);
        if (!WordPress::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', WordPress::unavailableReason($site));
        }
        $info = WordPress::info($site);
        $job = WordPress::state($site)['job'] ?? null;
        $einstellungen = $info['settings'];
        $behebbar = $info['installed'] ? WordPress::fixable($info) : [];

        return [
            'installed' => $info['installed'], 'version' => $info['version'], 'scanned_at' => $info['scanned'] ?: null,
            'summary' => WordPress::summary($info),
            'plugins' => $info['scan']['plugins'] ?? [], 'themes' => $info['scan']['themes'] ?? [],
            'checks' => array_map(static fn (array $p): array => ['title' => t('wordpress.check_' . $p['key'] . '_title'), 'text' => t('wordpress.check_' . $p['key']),
                'fix' => isset($behebbar[$p['key']]), 'warning' => isset($behebbar[$p['key']]) ? WordPress::fixWarning([$behebbar[$p['key']]]) : ''] + $p, WordPress::checks($info)),
            'fix_warning' => WordPress::fixWarning($behebbar),
            'settings' => ['harden' => (int) $einstellungen['harden'] === 1, 'xmlrpc' => (int) $einstellungen['xmlrpc'] === 1,
                'auto_update' => (string) $einstellungen['auto_update'], 'smart' => (int) $einstellungen['smart'] === 1,
                'cron_by_panel' => WordPress::cronActive($site)],
            'snapshots' => WordPress::snapshots((int) $site['id']),
            'job' => $job === null ? null : ['action' => (string) ($job['action'] ?? ''), 'state' => (string) ($job['state'] ?? ''),
                'exit' => isset($job['exit']) ? (int) $job['exit'] : null],
        ];
    }

    /**
     * Einen WordPress-Vorgang einreihen:
     * {"action": "wp-update", "parts": ["core","plugins"], "smart": true, "slugs": ["akismet"]}
     */
    private function wordpressRun(array $params, array $body): array
    {
        $site = $this->site($params);
        if (!WordPress::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', WordPress::unavailableReason($site));
        }
        $liste = static fn (mixed $w): array => is_array($w) ? array_values(array_filter($w, 'is_string')) : [];
        $aktion = is_string($body['action'] ?? null) ? $body['action'] : '';
        if ($aktion === 'wp-fix') {
            try {
                $ergebnis = WordPress::fix($site, $liste($body['checks'] ?? []));
            } catch (\RuntimeException $fehler) {
                throw new ApiError(409, 'not_queued', $fehler->getMessage());
            }
            AuditLog::record('wordpress_job', (string) $site['domain'], 'wp-fix api');
            $warnung = '';
            if ($ergebnis['webserver'] && (int) $site['vhost_managed'] === 1) {
                $warnung = HostedProtection::applyVhost($site);
            }

            return ['queued' => $ergebnis['queued'], 'action' => $aktion, 'warning' => $warnung];
        }
        try {
            WordPress::queue($site, $aktion, $liste($body['slugs'] ?? []), [
                'parts' => array_values(array_intersect($liste($body['parts'] ?? []), ['core', 'plugins', 'themes'])),
                'smart' => ($body['smart'] ?? false) === true, 'minor' => ($body['minor'] ?? false) === true,
                'salts' => ($body['salts'] ?? false) === true,
                'from' => is_string($body['from'] ?? null) ? strtolower($body['from']) : '',
                'to' => is_string($body['to'] ?? null) ? strtolower($body['to']) : '',
                'snapshot' => is_string($body['snapshot'] ?? null) ? $body['snapshot'] : '',
                'activate' => ($body['activate'] ?? false) === true,
            ]);
        } catch (\RuntimeException $fehler) {
            throw new ApiError(409, 'not_queued', $fehler->getMessage());
        }
        AuditLog::record('wordpress_job', (string) $site['domain'], $aktion . ' api');

        return ['queued' => true, 'action' => $aktion];
    }

    /** Ergebnis der letzten Schadcode-Suche. */
    private function malware(array $params): array
    {
        $site = $this->site($params);
        if (!MalwareScan::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', MalwareScan::unavailableReason($site));
        }
        $info = MalwareScan::info($site);
        $job = MalwareScan::state($site)['job'] ?? null;

        return ['scanned_at' => $info['scanned'] ?: null, 'files' => $info['files'], 'clamav' => $info['clamav'],
            'findings' => $info['findings'], 'running' => in_array($job['state'] ?? '', ['queued', 'running'], true)];
    }

    private function malwareRun(array $params, array $body): array
    {
        $site = $this->site($params);
        if (!MalwareScan::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', MalwareScan::unavailableReason($site));
        }
        try {
            MalwareScan::queue($site, 'malware-scan');
        } catch (\RuntimeException $fehler) {
            throw new ApiError(409, 'not_queued', $fehler->getMessage());
        }

        return ['queued' => true];
    }

    /** Sicherheitsprüfung über Server und Webseiten (nur Administratoren). */
    private function securityAudit(array $params): array
    {
        $this->admin();
        $audit = SecurityAudit::run();
        // Wohin die App für die Behebung springen kann; leer, wenn es den Bereich nur im Browser gibt
        $ziel = static function (string $url): string {
            $url = explode('#', $url)[0];

            return $url !== '' && AppBridge::allows('GET', explode('?', $url)[0]) ? $url : '';
        };

        return [
            'counts' => $audit['counts'],
            'server' => array_map(static fn (array $p): array => ['key' => $p['key'], 'level' => $p['level'],
                'title' => t('secaudit.server_' . $p['key'] . '_title', $p['params']), 'path' => $ziel($p['url'])], $audit['server']),
            'sites' => array_map(static fn (array $z): array => ['website_id' => (int) $z['website']['id'],
                'domain' => (string) $z['website']['domain'], 'light' => $z['light'],
                'items' => array_map(static fn (array $p): array => ['level' => $p['level'], 'title' => t($p['key'], $p['params']),
                    'path' => $ziel($p['url'])], $z['items'])],
                $audit['sites']),
        ];
    }

    /** robots.txt einer Webseite: Art, Inhalt, noindex und die Prüfung. */
    private function robots(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'robots', false);
        if ($this->remote($site)) {
            throw new ApiError(409, 'not_supported', t('robots.remote'));
        }
        $s = RobotsTxt::settings($site);

        return ['mode' => $s['mode'], 'content' => $s['content'], 'noindex' => $s['noindex'],
            'site_file' => RobotsTxt::siteFile($site), 'lint' => array_map(static fn (array $h): array => [
                'level' => $h['level'], 'line' => $h['line'], 'message' => t('robots.' . $h['key'], $h['params'])], RobotsTxt::lint($s['content']))];
    }

    /** robots.txt speichern: {"mode": "managed"|"site", "content": "…", "noindex": false} */
    private function saveRobots(array $params, array $body): array
    {
        $site = $this->site($params);
        $this->feature($site, 'robots', true);
        if ($this->remote($site)) {
            throw new ApiError(409, 'not_supported', t('robots.remote'));
        }
        $bisher = RobotsTxt::settings($site);
        $modus = is_string($body['mode'] ?? null) ? $body['mode'] : $bisher['mode'];
        $inhalt = is_string($body['content'] ?? null) ? $body['content'] : $bisher['content'];
        $noindex = is_bool($body['noindex'] ?? null) ? $body['noindex'] : $bisher['noindex'];
        RobotsTxt::save($site, $modus, $inhalt, $noindex);
        AuditLog::record('robots_saved', (string) $site['domain'], $modus . ($noindex ? ' noindex' : '') . ' api');
        $warnung = $this->applyVhost($site);

        return ['saved' => true, 'warning' => $warnung] + $this->robots($params);
    }

    /** Wartungsmodus einer Webseite: an/aus und die eigene Adressliste. */
    private function maintenance(array $params): array
    {
        $site = $this->site($params);
        $this->feature($site, 'robots', false);
        if ($this->remote($site)) {
            throw new ApiError(409, 'not_supported', t('maintenance.remote'));
        }

        return MaintenanceMode::settings($site) + ['your_ip' => LoginGuard::clientIp()];
    }

    /** Wartungsmodus speichern: {"enabled": true, "ips": ["203.0.113.7"]} */
    private function saveMaintenance(array $params, array $body): array
    {
        $site = $this->site($params);
        $this->feature($site, 'robots', true);
        if ($this->remote($site)) {
            throw new ApiError(409, 'not_supported', t('maintenance.remote'));
        }
        $bisher = MaintenanceMode::settings($site);
        $enabled = is_bool($body['enabled'] ?? null) ? $body['enabled'] : $bisher['enabled'];
        $roh = is_array($body['ips'] ?? null) ? implode("\n", array_map('strval', $body['ips'])) : implode("\n", $bisher['ips']);
        $liste = BotBlocker::parseIps($roh);
        if ($liste['invalid'] !== []) {
            throw new ApiError(422, 'invalid_ips', t('maintenance.invalid_ips', ['list' => implode(', ', array_slice($liste['invalid'], 0, 5))]));
        }
        if (count($liste['ips']) > MaintenanceMode::MAX_IPS) {
            throw new ApiError(422, 'too_many_ips', t('maintenance.too_many', ['max' => MaintenanceMode::MAX_IPS]));
        }
        MaintenanceMode::save($site, $enabled, $liste['ips']);
        AuditLog::record('maintenance_saved', (string) $site['domain'], ($enabled ? 'an' : 'aus') . ' ips=' . count($liste['ips']) . ' api');
        $warnung = $this->applyVhost($site);

        return ['saved' => true, 'warning' => $warnung] + $this->maintenance($params);
    }

    /** Seiten-Cache einer Webseite. `available` ist aus, wenn es ihn hier nicht gibt (Apache, Knoten, Paket). */
    private function cache(array $params): array
    {
        $site = $this->site($params);
        $werte = PageCache::settings($site);

        return ['available' => PageCache::allowedOnWebsite($site), 'enabled' => (int) $werte['enabled'] === 1,
            'minutes' => (int) $werte['minutes'], 'max_minutes' => PageCache::MAX_MINUTES];
    }

    /** {"enabled": true, "minutes": 10} */
    private function saveCache(array $params, array $body): array
    {
        $site = $this->cacheSite($params);
        $bisher = PageCache::settings($site);
        $an = is_bool($body['enabled'] ?? null) ? $body['enabled'] : (int) $bisher['enabled'] === 1;
        PageCache::save($site, $an, is_int($body['minutes'] ?? null) ? $body['minutes'] : (int) $bisher['minutes']);
        AuditLog::record('cache_settings', (string) $site['domain'], ($an ? 'on' : 'off') . ' api');

        return ['saved' => true, 'warning' => $this->applyVhost($site)] + $this->cache($params);
    }

    private function purgeCache(array $params): array
    {
        $site = $this->cacheSite($params);
        PageCache::purge($site);
        AuditLog::record('cache_purge', (string) $site['domain'], 'api');
        $warnung = $this->applyVhost($site);

        return ['ok' => $warnung === '', 'message' => $warnung === '' ? t('cache.purged') : $warnung];
    }

    /** DNS-Diagnose wie in der Oberfläche: eigene Domains, beim Administrator jede. */
    private function diagnoseDns(array $params): array
    {
        $zone = DnsRecords::zone((string) $params['domain']);
        if ($zone === null) {
            throw new ApiError(422, 'invalid_domain', t('dnsdiag.invalid_domain'));
        }
        $domain = rtrim($zone, '.');
        if (!CustomerAccess::ownsDomain($domain)) {
            throw new ApiError(404, 'not_found', t('dnsdiag.not_yours'));
        }
        $kontext = DnsDiagnosis::context($domain);
        $ergebnis = (new DnsDiagnosis(DnsLookup::fromConfig()))->run($domain, $kontext);

        return $ergebnis + ['context' => [
            'website_here' => $kontext['website'], 'mail_here' => $kontext['mail'] !== null, 'zone_here' => $kontext['zone_local'],
        ]];
    }

    private function logs(array $params): array
    {
        $site = $this->site($params);
        $key = (string) $params['key'];
        $lines = max(1, min(1000, (int) ($_GET['lines'] ?? 100)));
        if ($this->remote($site)) {
            $read = HostedLogs::normalizeRead(ClusterHosting::request($site, 'log-read', ['key' => $key, 'offset' => -1], 3, 15));
        } else {
            if (!LogManager::isEnabled() || !LogManager::isValidKey($key)) {
                throw new ApiError(404, 'not_found', t('flash.log_unknown'));
            }
            $read = (new LogManager())->read($site, $key, -1);
        }

        return ['lines' => array_slice(array_values($read['lines']), -$lines), 'size' => $read['size'],
            'exists' => $read['exists'], 'readable' => $read['readable']];
    }

    /** Suche in den Protokollen der eigenen Webseiten: ?q=…&log=error|access|all */
    private function logSearch(): array
    {
        $term = trim((string) ($_GET['q'] ?? ''));
        $log = (string) ($_GET['log'] ?? 'all');
        if (mb_strlen($term) < 2 || mb_strlen($term) > 200) {
            throw new ApiError(422, 'invalid', t('api.search_term'));
        }
        if (!LogManager::isEnabled() || ($log !== 'all' && !LogManager::isValidKey($log))) {
            throw new ApiError(404, 'not_found', t('flash.log_unknown'));
        }
        $repository = new WebsiteRepository();

        return LogSearch::run(Auth::isAdmin() ? $repository->all() : $repository->allForUser((int) Auth::id()),
            $log === 'all' ? LogManager::keys() : [$log], $term);
    }

    // --- Terminal der App -------------------------------------------------

    /**
     * Nur Apps, nur mit Schreibrecht und nur, wenn jemand dieses Gerät im Browser
     * mit seinem Passwort freigegeben hat (Kontoseite). Geprüft bei jedem Abruf:
     * Eine entzogene Freigabe beendet auch eine offene Shell.
     */
    private function terminalAllowed(): bool
    {
        return ($this->token['kind'] ?? '') === 'app' && ($this->token['scope'] ?? '') === 'write'
            && (int) ($this->token['terminal'] ?? 0) === 1;
    }

    private function requireTerminal(): void
    {
        if (!$this->terminalAllowed()) {
            throw new ApiError(403, 'terminal_locked', t('api.terminal_locked'));
        }
    }

    /** Was sich öffnen lässt. Antwortet auch ohne Freigabe, damit die App erklären kann, was fehlt. */
    private function terminalTargets(): array
    {
        $repository = new WebsiteRepository();
        $bereit = Terminal::available();
        $webseiten = array_filter(Auth::isAdmin() ? $repository->all() : $repository->allForUser((int) Auth::id()),
            static fn (array $w): bool => ($bereit || Terminal::isRemote($w)) && Terminal::allowedOnWebsite($w));
        $server = [];
        if (Auth::isAdmin()) {
            $server[] = ['id' => 0, 'name' => (string) gethostname()];
            foreach (ClusterHosting::nodes() as $id => $knoten) {
                $server[] = ['id' => (int) $id, 'name' => (string) $knoten['name']];
            }
        }

        return ['allowed' => $this->terminalAllowed(), 'servers' => $server, 'websites' => array_values(array_map(
            static fn (array $w): array => ['id' => (int) $w['id'], 'domain' => (string) $w['domain']], $webseiten))];
    }

    private function terminalOpen(array $params, array $body): array
    {
        $this->requireTerminal();
        $website = null;
        if (isset($body['website_id'])) {
            $website = (new WebsiteRepository())->find((int) $body['website_id']);
            if ($website === null || !Terminal::allowedOnWebsite($website)) {
                throw new ApiError(404, 'not_found', t('terminal.not_allowed'));
            }
        } else {
            $this->admin();
        }
        $token = Terminal::begin(Auth::user() ?? [], $website, max(0, (int) ($body['server'] ?? 0)),
            (int) ($body['columns'] ?? 80), (int) ($body['rows'] ?? 24));
        AuditLog::record('app_terminal', $website === null ? 'server ' . (int) ($body['server'] ?? 0) : (string) $website['domain'],
            (string) $this->token['name']);

        return ['token' => $token];
    }

    private function terminalSession(array $params): string
    {
        $this->requireTerminal();
        [$meta, $grund] = Terminal::check((string) $params['token'], Auth::user() ?? []);
        if ($meta === null) {
            throw new ApiError($grund === 'session' ? 404 : 403, 'terminal_' . $grund, t('api.terminal_ended'));
        }

        return (string) $params['token'];
    }

    private function terminalOutput(array $params): array
    {
        $token = $this->terminalSession($params);
        $seit = (string) ($_GET['since'] ?? '0');
        $aus = Terminal::read($token, preg_match('/^\d{1,18}$/D', $seit) === 1 ? (int) $seit : 0);

        return ['data' => base64_encode($aus['data']), 'offset' => $aus['offset'], 'closed' => $aus['closed'], 'reason' => $aus['reason']];
    }

    private function terminalInput(array $params, array $body): array
    {
        $token = $this->terminalSession($params);
        $roh = is_string($body['data'] ?? null) ? base64_decode($body['data'], true) : false;
        if ($roh === false) {
            throw new ApiError(422, 'invalid', 'data must be Base64.');
        }
        Terminal::write($token, $roh);

        return ['ok' => true];
    }

    private function terminalClose(array $params): array
    {
        Terminal::stop($this->terminalSession($params));

        return ['ok' => true];
    }

    // --- Push-Mitteilungen ------------------------------------------------

    private function push(): array
    {
        return ['available' => PushSender::isEnabled() && ($this->token['kind'] ?? '') === 'app',
            'registered' => (new PushDeviceRepository())->find((int) $this->token['id']) !== null];
    }

    /**
     * Dieses Gerät anmelden: {"device": "<Hex von Apple>", "secret": "<32 Bytes, Base64>",
     * "sandbox": false, "label": "<Kennung des Panels in der App>"}. Was jetzt schon offen
     * ist, gilt als gemeldet.
     */
    private function pushRegister(array $params, array $body): array
    {
        if (($this->token['kind'] ?? '') !== 'app') {
            throw new ApiError(403, 'app_only', 'Only for keys issued to the app.');
        }
        if (!PushSender::isEnabled()) {
            throw new ApiError(409, 'push_disabled', t('api.push_disabled'));
        }
        $geraet = strtolower(is_string($body['device'] ?? null) ? $body['device'] : '');
        $geheimnis = is_string($body['secret'] ?? null) ? base64_decode($body['secret'], true) : false;
        $marke = is_string($body['label'] ?? null) ? $body['label'] : '';
        if (preg_match(PushSender::DEVICE, $geraet) !== 1 || $geheimnis === false || strlen($geheimnis) !== 32
            || preg_match('/^[A-Za-z0-9-]{0,64}$/D', $marke) !== 1) {
            throw new ApiError(422, 'invalid', 'device, secret or label is invalid.');
        }
        (new PushDeviceRepository())->save((int) $this->token['id'], $geraet, Crypto::encrypt(base64_encode($geheimnis)),
            ($body['sandbox'] ?? false) === true, $marke, Translator::locale(), array_column($this->alerts(), 'key'));

        return ['registered' => true];
    }

    private function pushRemove(): array
    {
        (new PushDeviceRepository())->delete((int) $this->token['id']);

        return ['registered' => false];
    }

    private function zones(): array
    {
        $api = $this->dns();

        return array_values(array_filter($api->zones(), static fn (string $zone): bool => CustomerAccess::ownsZone($zone)));
    }

    private function zone(array $params): array
    {
        [$api, $zone] = $this->ownZone($params);

        return ['zone' => $zone, 'records' => DnsRecords::flatten($api->zone($zone)), 'types' => DnsRecords::TYPES];
    }

    /** {"type": "A", "name": "www", "content": "203.0.113.7", "ttl": 3600} */
    private function addDnsRecord(array $params, array $body): array
    {
        [$api, $zone] = $this->ownZone($params);
        DnsActions::addRecord($api, $zone, $this->text($body, 'type'), $this->text($body, 'name'),
            $this->text($body, 'content'), $this->text($body, 'ttl'));

        return ['ok' => true, 'message' => t('dns.record_saved')];
    }

    /** `name` und `content` wie von der Zone genannt, dazu `new_content` und `ttl`. */
    private function updateDnsRecord(array $params, array $body): array
    {
        [$api, $zone] = $this->ownZone($params);
        DnsActions::updateRecord($api, $zone, $this->text($body, 'type'), $this->text($body, 'name'),
            $this->text($body, 'content'), $this->text($body, 'new_content'), $this->text($body, 'ttl'));

        return ['ok' => true, 'message' => t('dns.record_saved')];
    }

    /** Name und Inhalt genau so, wie GET /dns/zones/{zone} sie nennt. */
    private function deleteDnsRecord(array $params, array $body): array
    {
        [$api, $zone] = $this->ownZone($params);
        DnsActions::deleteRecord($api, $zone, $this->text($body, 'type'), $this->text($body, 'name'), $this->text($body, 'content'));

        return ['ok' => true, 'message' => t('dns.record_deleted')];
    }

    private function mailDomains(): array
    {
        if (!CustomerAccess::may('mail')) {
            throw new ApiError(403, 'forbidden', t('mail.no_access'));
        }
        $repository = new MailRepository();
        $domains = array_values(array_filter($repository->domains(),
            static fn (array $domain): bool => CustomerAccess::ownsDomain((string) $domain['domain'])));
        $verbrauch = MailManager::usage();
        $konten = $aliase = [];
        foreach ($repository->accounts() as $k) {
            $adresse = $k['local_part'] . '@' . $k['domain'];
            $konten[(int) $k['domain_id']][] = ['id' => (int) $k['id'], 'address' => $adresse, 'quota_mb' => (int) $k['quota_mb'],
                'used_bytes' => isset($verbrauch[$adresse]) ? $verbrauch[$adresse]['used_kb'] * 1024 : null,
                'forward_to' => (string) $k['forward_to'], 'forward_keep' => (bool) $k['forward_keep'], 'vacation' => (string) $k['vacation_text'] !== '',
                'vacation_subject' => (string) $k['vacation_subject'], 'vacation_text' => (string) $k['vacation_text']];
        }
        foreach ($repository->aliases() as $a) {
            $aliase[(int) $a['domain_id']][] = ['id' => (int) $a['id'], 'address' => $a['local_part'] . '@' . $a['domain'],
                'destination' => (string) $a['destination']];
        }

        return array_map(static fn (array $domain): array => ['id' => (int) $domain['id'], 'domain' => (string) $domain['domain'],
            'mailboxes' => array_column($konten[(int) $domain['id']] ?? [], 'address'),
            'accounts' => $konten[(int) $domain['id']] ?? [], 'aliases' => $aliase[(int) $domain['id']] ?? [],
            'can_set_quota' => self::maySetQuota((string) $domain['domain']), 'min_password' => MailManager::MIN_PASSWORD], $domains);
    }

    /** Wie in MailController::updateMailbox: ohne Grenze am Konto entscheidet nur der Administrator. */
    private static function maySetQuota(string $domain): bool
    {
        $quelle = Auth::isAdmin() ? null : MailQuota::accountFor($domain);

        return Auth::isAdmin() || ($quelle !== null && MailQuota::limited($quelle['limits']));
    }

    /** {"local_part": "info", "password": "…"} */
    private function addMailbox(array $params, array $body): array
    {
        return ['ok' => true, 'message' => MailActions::addAccount((int) $params['id'], $this->text($body, 'local_part'),
            is_string($body['password'] ?? null) ? $body['password'] : '')];
    }

    private function deleteMailbox(array $params): array
    {
        return ['ok' => true, 'message' => MailActions::deleteAccount((int) $params['id'])];
    }

    /** {"enabled": true, "subject": "…", "text": "…"} */
    private function saveVacation(array $params, array $body): array
    {
        return ['ok' => true, 'message' => MailActions::setVacation((int) $params['id'], ($body['enabled'] ?? false) === true,
            $this->text($body, 'subject'), $this->text($body, 'text'))];
    }

    /** {"local_part": "vertrieb", "destination": "info@example.com"} */
    private function addMailAlias(array $params, array $body): array
    {
        return ['ok' => true, 'message' => MailActions::addAlias((int) $params['id'], $this->text($body, 'local_part'),
            $this->text($body, 'destination'))];
    }

    private function deleteMailAlias(array $params): array
    {
        return ['ok' => true, 'message' => MailActions::deleteAlias((int) $params['id'])];
    }

    /** Systempakete: was ansteht, ob ein Neustart nötig ist und der letzte Auftrag. */
    private function updates(): array
    {
        $this->admin();
        if (!UpdateManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.update_off'));
        }
        $manager = new UpdateManager();
        $bereit = $manager->readiness();
        $letzter = $manager->jobs(1)[0] ?? null;

        return $manager->status() + ['busy' => $manager->busy(), 'ready' => $bereit['ok'], 'reason' => $bereit['reason'],
            'last_job' => $letzter === null ? null : ['action' => $letzter['action'], 'created_at' => $letzter['created_at'],
                'status' => $letzter['status'], 'log' => mb_strcut(mb_scrub($letzter['log'], 'UTF-8'), -8000)]];
    }

    private function runUpdate(array $params): array
    {
        $this->admin();
        if (!UpdateManager::isEnabled()) {
            throw new ApiError(409, 'disabled', t('flash.update_off'));
        }
        $upgrade = $params['action'] === 'upgrade';
        $manager = new UpdateManager();
        $manager->startWorker($manager->createJob($upgrade ? UpdateManager::ACTION_UPGRADE : UpdateManager::ACTION_CHECK));

        return ['started' => true, 'message' => t($upgrade ? 'flash.update_started' : 'flash.update_check_started')];
    }

    /** Angriffsschutz: gesperrte Adressen je Dienst, Sicherheitsupdates, Neustart nötig. */
    private function protection(): array
    {
        $this->admin();

        return ServerProtect::status();
    }

    /** {"ip": "203.0.113.7"} */
    private function unban(array $params, array $body): array
    {
        $this->admin();
        $ip = $this->text($body, 'ip');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new ApiError(422, 'invalid', 'ip must be an IP address.');
        }
        ServerProtect::unban($ip);
        AuditLog::record('protect_unban', $ip, 'api');

        return ['ok' => true, 'message' => t('protect.unbanned', ['ip' => $ip])];
    }

    /** Was der Server nach außen anbietet; nur lesen, geschlossen wird im Panel. */
    private function ports(): array
    {
        $this->admin();
        $ports = FirewallManager::openPorts();
        if ($ports === null) {
            throw new ApiError(409, 'unavailable', t('ports.unavailable'));
        }

        return $ports;
    }

    private function server(): array
    {
        $this->admin();
        $metrics = new SystemMetrics();

        return ['hostname' => (string) gethostname(), 'load' => $metrics->load(), 'cores' => $metrics->cores(),
            'memory' => $metrics->memory(), 'disk' => $metrics->disk('/'), 'uptime' => $metrics->uptime(),
            'services' => (new MonitorManager())->services()];
    }

    /** Alle Server des Verbunds, dieser zuerst (nur Administratoren). */
    private function servers(): array
    {
        $this->admin();

        return array_map(static function (array $s): array {
            $w = $s['status']['values'] ?? [];

            return ['id' => $s['id'], 'name' => $s['name'], 'local' => $s['local'], 'role' => $s['role'],
                'role_label' => t('website_sync.role_' . $s['role']), 'address' => $s['address'], 'public_ip' => $s['public_ip'],
                'state' => ClusterOverview::state($s), 'taken_at' => $s['status']['taken_at'] ?? null,
                'cpu' => $w['cpu_percent'] ?? null, 'load1' => $w['load1'] ?? null, 'cores' => $w['cores'] ?? null,
                'mem_used' => $w['mem_used'] ?? null, 'mem_total' => $w['mem_total'] ?? null,
                'disk_used' => $w['disk_used'] ?? null, 'disk_total' => $w['disk_total'] ?? null, 'uptime' => $w['uptime'] ?? null,
                'services' => array_map(static fn (array $d): array => ['id' => (string) $d['name'], 'name' => (string) $d['name'],
                    'running' => (bool) $d['running']], $s['status']['services'] ?? []),
                'version' => ($s['status']['version'] ?? '') ?: null, 'problems' => ClusterOverview::notes($s)];
        }, ClusterOverview::servers(true));
    }

    /**
     * Verlauf des Servers (nur Administratoren): ?hours=1…720, höchstens 240 Punkte,
     * bei mehr Messwerten jeder n-te.
     */
    private function serverHistory(): array
    {
        $this->admin();
        $stunden = max(1, min(720, (int) ($_GET['hours'] ?? 24)));
        $werte = (new MonitorManager())->history($stunden);
        $schritt = max(1, (int) ceil(count($werte) / 240));
        $punkte = [];
        foreach ($werte as $i => $w) {
            if ($i % $schritt !== 0 && $i !== count($werte) - 1) {
                continue;
            }
            $zahl = static fn (string $k): int|float|null => isset($w[$k]) && is_numeric($w[$k]) ? $w[$k] + 0 : null;
            $punkte[] = ['at' => (string) $w['taken_at'], 'load1' => $zahl('load1'), 'cpu' => $zahl('cpu_percent'),
                'mem_used' => $zahl('mem_used'), 'mem_total' => $zahl('mem_total'), 'disk_used' => $zahl('disk_used'),
                'disk_total' => $zahl('disk_total'), 'net_rx' => $zahl('net_rx'), 'net_tx' => $zahl('net_tx')];
        }

        return ['hours' => $stunden, 'points' => $punkte];
    }

    /** Ereignisprotokoll (nur Administratoren): ?page=1, je Seite 50, neueste zuerst. */
    private function events(): array
    {
        $this->admin();
        $repo = new AuditRepository();
        $seite = max(1, (int) ($_GET['page'] ?? 1));
        $gesamt = $repo->count();

        return ['page' => $seite, 'pages' => max(1, (int) ceil($gesamt / 50)), 'total' => $gesamt,
            'events' => array_map(static fn (array $e): array => [
                'id' => (int) $e['id'], 'at' => (string) $e['created_at'], 'action' => (string) $e['action'],
                'label' => t('audit.action.' . (string) $e['action']), 'target' => (string) $e['target'],
                'detail' => (string) ($e['detail'] ?? ''), 'user' => (string) $e['user_email'], 'ip' => (string) $e['ip'],
            ], $repo->page(50, ($seite - 1) * 50))];
    }

    // --- Bausteine --------------------------------------------------------

    /** Webseite, die das Konto sehen darf; sonst 404 wie in der Oberfläche. @return array<string, mixed> */
    private function site(array $params): array
    {
        $id = (int) ($params['id'] ?? 0);
        $repository = new WebsiteRepository();
        $site = Auth::isAdmin() ? $repository->find($id) : $repository->findForUser($id, (int) Auth::id());
        if ($site === null) {
            throw new ApiError(404, 'not_found', t('flash.website_not_found'));
        }

        return $site;
    }

    /** Liegt die Webseite auf einem Hosting-Knoten? Dann muss er erreichbar eingerichtet sein. */
    private function remote(array $site): bool
    {
        if ($site['hosting_server_id'] === null) {
            return false;
        }
        if ($site['status'] !== 'active' || !HostedSite::validKey($site['hosting_key'] ?? null)
            || !isset(ClusterHosting::nodes()[(int) $site['hosting_server_id']])) {
            throw new ApiError(409, 'node_unavailable', t('hosting.unavailable'));
        }

        return true;
    }

    private function feature(array $site, string $feature, bool $operate): void
    {
        if (!($operate ? FeatureAccess::canOperate($site, $feature) : FeatureAccess::onWebsite($site, $feature))) {
            throw new ApiError(403, 'forbidden', 'This feature is not enabled for your account.');
        }
    }

    private function admin(): void
    {
        if (!Auth::isAdmin()) {
            throw new ApiError(403, 'forbidden', 'Administrators only.');
        }
    }

    /** Dateien: bereitgestellte Webseiten nur für Besitzer und Administratoren, wie in der Oberfläche. */
    private function fileSite(array $params): array
    {
        $site = $this->site($params);
        if (SiteFiles::hosted($site) && !Auth::isAdmin() && (int) $site['owner_id'] !== Auth::id()) {
            throw new ApiError(404, 'not_found', t('flash.website_not_found'));
        }
        $this->remote($site);

        return $site;
    }

    private function cacheSite(array $params): array
    {
        $site = $this->site($params);
        if (!PageCache::allowedOnWebsite($site)) {
            throw new ApiError(403, 'forbidden', t('cache.not_allowed'));
        }

        return $site;
    }

    private function queryPath(): string
    {
        return is_string($_GET['path'] ?? null) ? $_GET['path'] : '';
    }

    /** Ein Textfeld aus dem Rumpf; Zahlen sind erlaubt, alles andere ist leer. */
    private function text(array $body, string $key): string
    {
        $value = $body[$key] ?? '';

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    /** Konfiguration schreiben und anwenden. Rückgabe ist eine Warnung oder leer. */
    private function applyVhost(array $site): string
    {
        if (!(bool) $site['vhost_managed']) {
            return t('maintenance.not_managed');
        }
        $vhost = new VhostManager();
        $vhost->write($site);

        return $vhost->apply()['ok'] ? '' : t('flash.vhost_failed');
    }

    /** @return array{0: PowerDns, 1: string} */
    private function ownZone(array $params): array
    {
        $api = $this->dns();
        $zone = DnsRecords::zone((string) $params['zone']);
        if ($zone === null || !in_array($zone, $api->zones(), true) || !CustomerAccess::ownsZone($zone)) {
            throw new ApiError(404, 'not_found', 'Unknown zone.');
        }

        return [$api, $zone];
    }

    private function dns(): PowerDns
    {
        $api = PowerDns::fromConfig();
        if ($api === null || !CustomerAccess::may('dns')) {
            throw new ApiError(403, 'forbidden', 'DNS is not available.');
        }

        return $api;
    }

    /** @return array<string, mixed> */
    private function websiteData(array $site): array
    {
        $node = $site['hosting_server_id'] === null ? null
            : (ClusterHosting::nodes()[(int) $site['hosting_server_id']]['name'] ?? null);

        return [
            'id' => (int) $site['id'], 'name' => (string) $site['name'], 'domain' => (string) $site['domain'],
            'aliases' => Hosting::parseAliases((string) $site['aliases'], (string) $site['domain']),
            'status' => (string) $site['status'], 'php_version' => (string) $site['php_version'],
            'https' => (bool) $site['ssl_enabled'], 'owner_id' => $site['owner_id'] === null ? null : (int) $site['owner_id'],
            'hosting_server' => $node, 'created_at' => (string) $site['created_at'],
            // Aufnahmezeit des Vorschaubilds; ändert sie sich, ist das Bild neu
            'screenshot' => ScreenshotManager::isEnabled() ? (new ScreenshotManager())->capturedAt((int) $site['id']) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function body(int $limit = self::MAX_BODY): array
    {
        $raw = (string) file_get_contents('php://input', false, null, 0, $limit + 1);
        if (strlen($raw) > $limit) {
            $this->fail(413, 'too_large', 'Request body too large.');
        }
        if (trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true, 16);
        if (!is_array($data)) {
            $this->fail(400, 'invalid_json', 'The request body must be a JSON object.');
        }

        return $data;
    }

    private function send(int $status, array $payload): never
    {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    private function fail(int $status, string $code, string $message): never
    {
        $this->send($status, ['error' => ['code' => $code, 'message' => $message]]);
    }
}
