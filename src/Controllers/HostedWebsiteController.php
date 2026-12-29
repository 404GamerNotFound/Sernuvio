<?php
declare(strict_types=1);

namespace Sernuvio\Controllers;

use RuntimeException;
use Sernuvio\Core\AuditLog;
use Sernuvio\Core\Auth;
use Sernuvio\Core\ClusterHosting;
use Sernuvio\Core\CmsInstaller;
use Sernuvio\Core\CustomerAccess;
use Sernuvio\Core\Database;
use Sernuvio\Core\Flash;
use Sernuvio\Core\HostedDatabases;
use Sernuvio\Core\HostedSite;
use Sernuvio\Core\Hosting;
use Sernuvio\Core\Input;
use Sernuvio\Core\PlanManager;
use Sernuvio\Core\Response;
use Sernuvio\Core\SiteFiles;
use Sernuvio\Core\SiteIsolation;
use Sernuvio\Core\Subdomains;
use Sernuvio\Core\View;
use Sernuvio\Core\WebsiteRemoval;
use Sernuvio\Core\WebsiteRename;
use Sernuvio\Repositories\HostedDatabaseRepository;
use Sernuvio\Repositories\OwnershipRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;

final class HostedWebsiteController
{
    public static function create(string $name, string $domain, array $owner, ?array $wordpress = null): void
    {
        try {
            $id = self::reserve($name, $domain, $owner, $wordpress);
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites');
        }
        $site = (new WebsiteRepository())->find($id);
        if ($site !== null) {
            self::provision($site);
        }
        Response::redirect('/websites/' . $id);
    }

    /**
     * Webseite im Panel eintragen, geprüft gegen Paket, Domain und Server. Eingerichtet wird sie danach (setUp).
     * Der Aufrufer hält ClusterHosting::lock().
     *
     * @param array<string, mixed> $owner
     * @param bool $ordered Den Namen hat ein Kunde bestellt (API, WHMCS), auch wenn ein Administrator den Auftrag schickt
     */
    public static function reserve(string $name, string $domain, array $owner, ?array $wordpress = null, bool $ordered = false): int
    {
        // WebsiteController holds the account/website placement lock.
        $owner = (new UserRepository())->find((int) ($owner['id'] ?? 0));
        if ($owner === null || $owner['role'] !== 'user') {
            throw new RuntimeException(t('hosting.account_required'));
        }

        $placement = (int) ($owner['hosting_server_id'] ?? 0);
        $manager = new PlanManager();
        $plan = $manager->planOf($owner);
        if (!Auth::isAdmin() && $plan === null) {
            throw new RuntimeException(t('hosting.account_required'));
        }
        if ($placement > 0 ? !isset(ClusterHosting::nodes()[$placement]) : !SiteIsolation::available()) {
            throw new RuntimeException(t('hosting.unavailable'));
        }
        if ($name === '' || strlen($name) > 180 || !Hosting::isValidHostname($domain)) {
            throw new RuntimeException(t('flash.website_invalid'));
        }
        $limit = $manager->check($owner, 'websites');
        if ($limit === '' && $wordpress !== null) {
            $limit = $manager->check($owner, 'databases');
        }
        if ($limit !== '') {
            throw new RuntimeException($limit);
        }
        HostedSite::assertDomainAvailable($domain);
        Auth::isAdmin() && !$ordered || self::assertOwn($domain, (int) $owner['id']);
        $key = bin2hex(random_bytes(32));
        $capabilities = $placement > 0
            ? ClusterHosting::request(['hosting_server_id' => $placement, 'hosting_key' => $key],
                'check-domain', ['domain' => $domain])
            : ['wordpress' => CmsInstaller::availableForHosted()];
        if ($wordpress !== null && ($capabilities['wordpress'] ?? false) !== true) {
            throw new RuntimeException(t('hosting.wordpress_unavailable'));
        }

        $repository = new WebsiteRepository();
        $connection = Database::connection();
        $id = null;
        $connection->beginTransaction();
        try {
            $id = $repository->reserveHosted($name, $domain, $key, (int) $owner['id'],
                $placement ?: null, $wordpress === null ? null : 'wordpress');
            $quotas = PlanManager::websiteQuotas($plan);
            if ($quotas !== []) {
                $repository->updateQuotas($id, $quotas);
            }
            if ($wordpress !== null) {
                CmsInstaller::queue($id, 'wordpress', $wordpress);
            }
            $connection->commit();
        } catch (Throwable $error) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            if ($id !== null && $wordpress !== null) {
                CmsInstaller::forget($id);
            }
            throw $error;
        }

        return $id;
    }

    /** Eine Unterdomain gehört dem, dem die Domain darüber gehört, E-Mail und DNS-Zone dem, der sie schon hat. */
    public static function assertOwn(string $domain, int $ownerId): void
    {
        $namen = new OwnershipRepository();
        $eltern = Subdomains::closestParent($domain, $namen->websiteNames(null));
        if ($eltern !== null && !in_array($eltern, $namen->domainsOf($ownerId), true)) {
            throw new RuntimeException(t('hosting.parent_taken', ['domain' => $eltern]));
        }
        $problem = CustomerAccess::nameProblem($domain, $ownerId);
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
    }

    /** Domain ändern, für lokale Webseiten und die auf Hosting-Servern. Darf der Administrator und der Besitzer. */
    public function rename(array $params): void
    {
        $lock = ClusterHosting::lock();
        $id = (int) ($params['id'] ?? 0);
        $site = (new WebsiteRepository())->find($id);
        if ($site === null || (!Auth::isAdmin() && ((int) ($site['owner_id'] ?? 0) !== Auth::id() || !HostedSite::validKey($site['hosting_key'] ?? null)))) {
            Flash::set('error', t('flash.website_not_found'));
            Response::redirect('/websites');
        }
        $neu = strtolower(trim(Input::text('domain'), " ."));
        $alias = Input::text('alias') === '1';
        $cmsLock = CmsInstaller::lockWebsite($id);
        try {
            Auth::isAdmin() || self::assertOwn($neu, (int) ($site['owner_id'] ?? 0));
            if ($site['hosting_server_id'] === null) {
                $hinweise = WebsiteRename::run($site, $neu, $alias);
            } else {
                if ($site['status'] !== 'active') {
                    throw new RuntimeException(t('hosting.unavailable'));
                }
                in_array($neu, Hosting::parseAliases((string) $site['aliases'], (string) $site['domain']), true) || HostedSite::assertDomainAvailable($neu);
                $hinweise = array_filter((array) (ClusterHosting::request($site, 'site-rename', ['domain' => $neu, 'alias' => $alias], 4, 240)['left'] ?? []), 'is_string');
                $zeile = WebsiteRename::renamed($site, $neu, $alias);
                (new WebsiteRepository())->rename($id, $zeile);
            }
            (new OwnershipRepository())->keepNames($site);
            unset($_SESSION['website_nav']);
            AuditLog::record('website_renamed', (string) $site['domain'], $neu);
            Flash::set('success', t('rename.done', ['domain' => $neu]));
            foreach ($hinweise as $hinweis) {
                Flash::set('info', $hinweis);
            }
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        Response::redirect('/websites/' . $id);
    }

    public function retry(array $params): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->visible($params);
        if ($site !== null) {
            self::provision($site);
            Response::redirect('/websites/' . (int) $site['id']);
        }
    }

    private static function provision(array $site): void
    {
        if ($site['status'] === 'active') {
            return;
        }
        try {
            self::setUp($site);
            Flash::set('success', t('hosting.provisioned'));
        } catch (Throwable $error) {
            error_log('Sernuvio hosting provision ' . $site['id'] . ': ' . $error->getMessage());
            Flash::set('error', $error instanceof RuntimeException ? $error->getMessage() : t('hosting.unavailable'));
        }
    }

    /** Eine eingetragene Webseite auf ihrem Server einrichten. @param array<string, mixed> $site */
    public static function setUp(array $site): void
    {
        $wordpress = ($site['hosted_cms'] ?? null) === 'wordpress';
        if ($site['hosting_server_id'] === null) {
            HostedSite::provision($site, !$wordpress);
        } else {
            $data = ClusterHosting::request($site, 'provision', [
                'name' => $site['name'], 'domain' => $site['domain'],
                'starter' => $wordpress ? 'wordpress' : 'empty',
            ]);
            $root = $data['root'] ?? null;
            $version = $data['php_version'] ?? null;
            if (!is_string($root) || !SiteIsolation::isPath($root) || !is_string($version)
                || !preg_match('/^8\.[2-9][0-9]?$/D', $version)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            (new WebsiteRepository())->publishHosted((int) $site['id'], '', $version);
        }
        if ($wordpress) {
            CmsInstaller::start();
        }
    }

    public function detail(array $site): array
    {
        $node = $site['hosting_server_id'] === null ? null : (ClusterHosting::nodes()[(int) $site['hosting_server_id']] ?? null);
        $path = Input::query('path');
        $edit = Input::query('edit');
        $listing = ['entries' => [], 'parent' => null];
        $contents = null;
        $error = null;
        $filesAvailable = $node !== null || $site['hosting_server_id'] === null;
        $tab = Input::query('tab');
        if ($tab === '' && ($path !== '' || $edit !== '')) {
            $tab = 'files';
        }
        $exists = true;
        if ($site['status'] !== 'active' && in_array($tab, ['files', 'databases'], true)) {
            $lock = ClusterHosting::lock();
            $latest = (new WebsiteRepository())->find((int) $site['id']);
            $exists = $latest !== null;
            $site = $latest ?? $site;
            $filesAvailable = $filesAvailable && $exists;
        }
        if ($filesAvailable && $tab === 'files') {
            try {
                self::prepareRemote($site);
                $listing = SiteFiles::request($site, 'list', ['path' => $path]);
                if ($edit !== '') {
                    $contents = SiteFiles::request($site, 'read', ['path' => $edit])['content'] ?? null;
                }
            } catch (RuntimeException $failure) {
                $error = $failure->getMessage();
            }
        }
        $database = ['entries' => [], 'mysql' => false, 'sqlite' => false];
        $databaseError = null;
        if ($tab === 'databases') {
            try {
                if (!$exists) {
                    throw new RuntimeException(t('flash.website_not_found'));
                }
                self::prepareRemote($site);
                $database = self::databaseRequest($site, 'db-inspect');
                $indices = [];
                foreach ($database['entries'] as $index => $entry) {
                    $indices[$entry['kind']][$entry['resource']] = $index;
                }
                foreach ((new HostedDatabaseRepository())->forWebsite((int) $site['id']) as $request) {
                    $index = $indices[$request['kind']][$request['resource']] ?? null;
                    if ($index === null) {
                        $database['entries'][] = $request + ['pending' => true];
                    } else {
                        $database['entries'][$index]['name'] = $request['name'];
                    }
                }
            } catch (Throwable $failure) {
                $databaseError = $failure instanceof \PDOException ? t('hosting.database_failed') : $failure->getMessage();
            }
        }

        // Reiter, deren Arbeit auf dem Knoten geschieht. Erfragt wird nur der
        // geöffnete: jeder Abruf ist ein Auftrag an den Knoten.
        $remoteTabs = [
            'ssl' => HostedCertController::available($site),
            'backups' => HostedBackupController::available($site),
            'cron' => HostedCronController::available($site),
            // Kein Reiter, eine eigene Seite; der Eintrag schaltet die Kachel frei
            'logs' => HostedLogController::available($site),
            'protected' => HostedRulesController::protectionAvailable($site),
            'routing' => HostedRulesController::routingAvailable($site),
            'git' => HostedGitController::available($site),
        ];
        $remote = ['ssl' => null, 'sslError' => null, 'sslReadonly' => true,
            'backups' => null, 'backupsError' => null, 'backupsReadonly' => true,
            'cron' => null, 'cronError' => null,
            'protected' => null, 'protectedError' => null, 'protectedReadonly' => true,
            'routing' => null, 'routingError' => null,
            'git' => null, 'gitError' => null, 'gitReadonly' => true];
        if ($remoteTabs['ssl'] && $tab === 'ssl') {
            $remote = HostedCertController::panel($site) + $remote;
        }
        if ($remoteTabs['backups'] && $tab === 'backups') {
            $remote = HostedBackupController::panel($site) + $remote;
        }
        if ($remoteTabs['cron'] && $tab === 'cron') {
            $remote = HostedCronController::panel($site) + $remote;
        }
        if ($remoteTabs['protected'] && $tab === 'protected') {
            $remote = HostedRulesController::protectionPanel($site) + $remote;
        }
        if ($remoteTabs['git'] && $tab === 'git') {
            $remote = HostedGitController::panel($site) + $remote;
        }
        if ($remoteTabs['routing'] && $tab === 'routing') {
            $remote = HostedRulesController::routingPanel($site) + $remote;
        }

        return $remote + [
            'remoteTabs' => $remoteTabs,
            'title' => (string) $site['name'],
            'website' => $site, 'node' => $node, 'path' => $path,
            'entries' => $listing['entries'], 'parent' => $listing['parent'],
            'filesAvailable' => $filesAvailable, 'edit' => $edit, 'contents' => $contents, 'error' => $error,
            'cmsJob' => CmsInstaller::status((int) $site['id']),
            'cmsBusy' => CmsInstaller::busy((int) $site['id']),
            'pending' => $site['status'] === 'suspended' && ($site['hosting_server_id'] !== null || !SiteIsolation::enabled($site)),
            'address' => $node['public_ip'] ?? ($site['hosting_server_id'] === null ? Hosting::accessHost() : null),
            'tab' => $tab, 'database' => $database, 'databaseError' => $databaseError,
            'databaseCount' => HostedDatabases::count($site),
        ];
    }

    private static function prepareRemote(array $site): void
    {
        if ($site['hosting_server_id'] !== null && $site['status'] !== 'active') {
            ClusterHosting::request($site, 'prepare-site', ['name' => $site['name'], 'domain' => $site['domain']]);
        }
    }

    /**
     * Webseite mit allem löschen, hier oder auf ihrem Hosting-Server.
     *
     * @param array<string, mixed> $site
     * @return list<string> Was übrig blieb
     */
    public static function remove(array $site): array
    {
        $id = (int) $site['id'];
        $cmsLock = CmsInstaller::lockWebsite($id);
        if (CmsInstaller::busy($id) && $site['status'] === 'active') {
            throw new RuntimeException(t('cms.working'));
        }
        \Sernuvio\Core\Plugins::emit('website.deleting', ['website' => $site]);
        if ($site['hosting_server_id'] === null) {
            $rest = WebsiteRemoval::run($site);
        } else {
            // Ein Knoten mit älterer Fassung kennt 'purge' nicht: Er behält die Dateien und lehnt bei Datenbanken ab
            $rest = array_filter((array) (ClusterHosting::request($site, 'site-retire', ['purge' => true], 4, 240)['left'] ?? []), 'is_string');
            $rest = [...$rest, ...WebsiteRemoval::forget($site)];
        }
        AuditLog::record('website_deleted', (string) $site['domain']);

        return array_values($rest);
    }

    public function destroy(array $params): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->visible($params);
        if ($site === null) {
            return;
        }
        $id = (int) $site['id'];
        if (strtolower(Input::text('confirm')) !== (string) $site['domain']) {
            Flash::set('error', t('flash.db_confirm_mismatch', ['name' => (string) $site['domain']]));
            Response::redirect('/websites/' . $id);
        }
        try {
            $rest = self::remove($site);
            Flash::set('success', t('flash.website_deleted'));
            foreach ($rest as $hinweis) {
                Flash::set('info', $hinweis);
            }
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites/' . $id);
        }
        Response::redirect('/websites');
    }

    public function database(array $params): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->visible($params);
        if ($site === null) {
            return;
        }
        $id = (int) $site['id'];
        $back = '/websites/' . $id . '?tab=databases';
        $cmsLock = CmsInstaller::lockWebsite($id);
        $operation = Input::text('operation');
        $kind = Input::text('kind');
        $name = Input::text('name');
        if ($operation === 'create') {
            $name = strtolower($name);
        }
        $requests = new HostedDatabaseRepository();
        try {
            self::prepareRemote($site);
            if ($operation === 'connection') {
                $record = self::databaseRequest($site, 'db-connection', $kind, $name);
                header('Cache-Control: no-store, max-age=0');
                View::render('databases/reveal', [
                    'title' => t('db.connection_info'),
                    'user' => ['username' => $record['username'], 'database_name' => $record['name'], 'website_id' => $id],
                    'back' => $back, 'host' => $record['host'], 'port' => $record['port'],
                    'password' => $record['password'], 'isNew' => false, 'grants' => [],
                ]);
                return;
            }
            if ($site['status'] === 'active' && CmsInstaller::busy($id)) {
                throw new RuntimeException(t('cms.working'));
            }
            if ($operation === 'create' && HostedDatabases::valid($kind, $name)) {
                self::addDatabase($site, $kind, $name);
                Flash::set('success', t('hosting.database_created', ['name' => $name]));
            } elseif ($operation === 'remove' && in_array($kind, ['mysql', 'sqlite'], true)) {
                $resource = Input::text('resource');
                $request = $requests->find($id, $kind, $name);
                if ($resource === '' || $resource !== ($request['resource'] ?? $name) || Input::text('confirm') !== $name) {
                    throw new RuntimeException(t('flash.db_confirm_mismatch', ['name' => $name]));
                }
                self::databaseRequest($site, 'db-remove', $kind, $resource);
                $requests->forget($id, $kind, $name);
                Flash::set('success', t('hosting.database_removed', ['name' => $name]));
            } else {
                throw new RuntimeException(t('hosting.database_name_invalid'));
            }
        } catch (\PDOException $error) {
            Flash::set('error', t('hosting.database_failed'));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        Response::redirect($back);
    }

    /** Reserviert im Panel, damit das Paket zählt, und legt sie auf ihrem Server an. Der Aufrufer hält die Sperren. */
    private static function addDatabase(array $site, string $kind, string $name): void
    {
        $requests = new HostedDatabaseRepository();
        if ($requests->find((int) $site['id'], $kind, $name) === null) {
            $limit = PlanManager::withQuota($site, 'db_count');
            if ($limit !== '') {
                throw new RuntimeException($limit);
            }
            $requests->reserve((int) $site['id'], $kind, $name, HostedDatabases::resource($site, $kind, $name));
        }
        self::databaseRequest($site, 'db-create', $kind, $name);
    }

    /**
     * Für die API: Datenbank anlegen und die Zugangsdaten zurückgeben.
     *
     * @param array<string, mixed> $site
     * @return array<string, mixed>
     */
    public static function createDatabase(array $site, string $kind, string $name): array
    {
        if (!HostedDatabases::valid($kind, $name)) {
            throw new RuntimeException(t('hosting.database_name_invalid'));
        }
        $lock = ClusterHosting::lock();
        $cmsLock = CmsInstaller::lockWebsite((int) $site['id']);
        if ($site['status'] === 'active' && CmsInstaller::busy((int) $site['id'])) {
            throw new RuntimeException(t('cms.working'));
        }
        self::prepareRemote($site);
        self::addDatabase($site, $kind, $name);

        return ['kind' => $kind] + ($kind === 'sqlite' ? ['name' => $name]
            : self::databaseRequest($site, 'db-connection', $kind, HostedDatabases::resource($site, $kind, $name)));
    }

    private static function databaseRequest(array $site, string $operation, string $kind = '', string $name = ''): array
    {
        if ($site['hosting_server_id'] !== null) {
            return ClusterHosting::request($site, $operation, ['kind' => $kind, 'name' => $name]);
        }
        return match ($operation) {
            'db-inspect' => HostedDatabases::inspect($site),
            'db-connection' => HostedDatabases::connection($site, $name),
            'db-create' => HostedDatabases::create($site, $kind, $name) ?? [],
            'db-remove' => HostedDatabases::remove($site, $kind, $name) ?? [],
        };
    }

    public function mutate(array $params): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->visible($params);
        if ($site === null) {
            http_response_code(404);
            return;
        }
        if (CmsInstaller::busy((int) $site['id'])) {
            Flash::set('error', t('hosting.cms_busy'));
            Response::redirect('/websites/' . (int) $site['id'] . '?tab=files');
        }

        $path = Input::text('path');
        $folder = Input::text('folder');
        $operation = Input::text('operation');
        $input = ['path' => $path, 'name' => Input::text('name')];
        try {
            self::prepareRemote($site);
            if ($operation === 'save') {
                $input['content'] = Input::raw('contents');
                if (strlen($input['content']) > ClusterHosting::MAX_FILE) {
                    throw new RuntimeException(t('hosting.file_too_large'));
                }
            } elseif ($operation === 'upload') {
                $file = $_FILES['upload'] ?? [];
                $temporary = $file['tmp_name'] ?? null;
                if (($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($temporary) || !is_uploaded_file($temporary)) {
                    throw new RuntimeException(t('hosting.invalid_request'));
                }
                $contents = file_get_contents($temporary, false, null, 0, ClusterHosting::MAX_FILE + 1);
                if ($contents === false || strlen($contents) > ClusterHosting::MAX_FILE) {
                    throw new RuntimeException(t('hosting.file_too_large'));
                }
                $input['name'] = basename(str_replace('\\', '/', (string) $file['name']));
                $input['contents'] = base64_encode($contents);
                $input['replace'] = Input::bool('replace') ? '1' : '';
            } elseif ($operation === 'unzip') {
                $input['replace'] = Input::bool('replace') ? '1' : '';
            }
            $ergebnis = SiteFiles::change($site, $operation, $input);
            Flash::set('success', $operation === 'unzip' ? SiteFiles::unzipped($ergebnis) : t('hosting.files_saved'));
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
        }
        Response::redirect('/websites/' . (int) $site['id'] . '?tab=files&path=' . rawurlencode($folder));
    }

    public function download(array $params): void
    {
        $lock = ClusterHosting::lock();
        $site = $this->visible($params);
        if ($site === null) {
            http_response_code(404);
            return;
        }
        try {
            $download = SiteFiles::request($site, Input::query('zip') === '1' ? 'zip' : 'download', ['path' => Input::query('path')]);
            $content = base64_decode((string) ($download['contents'] ?? ''), true);
            if ($content === false) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename*=UTF-8\'\'' . rawurlencode((string) $download['name']));
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            echo $content;
        } catch (RuntimeException $error) {
            Flash::set('error', $error->getMessage());
            Response::redirect('/websites/' . (int) $site['id']);
        }
    }

    private function visible(array $params): ?array
    {
        $site = (new WebsiteRepository())->find((int) ($params['id'] ?? 0));
        if ($site === null || !HostedSite::validKey($site['hosting_key'] ?? null)
            || (!Auth::isAdmin() && (int) $site['owner_id'] !== Auth::id())) {
            http_response_code(404);
            return null;
        }

        return $site;
    }
}
