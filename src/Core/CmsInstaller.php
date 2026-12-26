<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\UserRepository;
use Sernuvio\Repositories\WebsiteRepository;
use Throwable;
use ZipArchive;

final class CmsInstaller
{
    private const ERRORS = ['archive', 'download', 'files', 'mysql', 'php', 'release', 'setup', 'webserver', 'quota'];

    public static function available(string $cms): bool
    {
        return self::prerequisites(self::needsDatabase($cms)) && is_writable(Hosting::fpmSocket(''));
    }

    /** @return list<string> CMS, die sich auf diesem Server installieren lassen */
    public static function ready(): array
    {
        return array_values(array_filter(array_keys(CmsCatalog::entries()), self::available(...)));
    }

    /** Nur ein CMS aus einem Plugin kann ohne Datenbank auskommen. */
    private static function needsDatabase(string $cms): bool
    {
        return (bool) (Plugins::cms()[$cms]['database'] ?? true);
    }

    public static function availableForHosted(): bool
    {
        return self::prerequisites(true) && SiteIsolation::available();
    }

    private static function prerequisites(bool $database): bool
    {
        return (!$database || (MysqlManager::isEnabled() && extension_loaded('pdo_mysql') && (string) App::config('mysql.admin_password', '') !== ''))
            && extension_loaded('curl') && class_exists(ZipArchive::class) && function_exists('simplexml_load_string')
            && trim((string) App::config('hosting.apply_command')) !== '';
    }

    public static function validAccount(string $username, string $email, string $password): bool
    {
        return preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{2,59}$/D', $username) === 1
            && strlen($email) <= 100 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            && strlen($password) >= 12 && strlen($password) <= 64 && trim($password) === $password
            && preg_match('/^[^\x00-\x1f\x7f]+$/Du', $password) === 1;
    }

    public static function queue(int $id, string $cms, array $account, ?string $dispatchId = null, ?int $diskLimit = null): void
    {
        self::write($id, [
            'cms' => $cms,
            'state' => 'queued',
            'dispatch_id' => $dispatchId ?? bin2hex(random_bytes(16)),
            'disk_limit' => $diskLimit,
            'account' => Crypto::encrypt(json_encode($account, JSON_THROW_ON_ERROR)),
        ]);
    }

    public static function retry(int $id, array $account): void
    {
        $lock = self::lockWebsite($id);
        if ($lock === null) {
            throw new RuntimeException('files');
        }
        try {
            $job = self::read($id);
            if (($job['state'] ?? '') !== 'failed' || (new WebsiteRepository())->find($id) === null) {
                throw new RuntimeException('files');
            }
            self::queue($id, (string) $job['cms'], $account);
        } finally {
            fclose($lock);
        }
    }

    /** @return resource Held until the website action completes. */
    public static function lockWebsite(int $id)
    {
        if (!is_dir(self::directory()) && !@mkdir(self::directory(), 0700) && !is_dir(self::directory())) {
            throw new RuntimeException('files');
        }
        $lock = @fopen(self::directory() . '/' . $id . '.lock', 'ce');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('files');
        }

        return $lock;
    }

    public static function status(int $id): ?array
    {
        $job = self::read($id);
        unset($job['account'], $job['dispatch_id'], $job['disk_limit']);
        if (($job['state'] ?? null) === 'delegated') {
            $job['state'] = 'installing';
        }

        return $job ?: null;
    }

    public static function busy(int $id): bool
    {
        return in_array(self::status($id)['state'] ?? '', ['queued', 'installing'], true);
    }

    public static function forget(int $id): void
    {
        @unlink(self::directory() . '/' . $id . '.json');
    }

    /** Accept one submission from the primary, and make retries of that submission idempotent. */
    public static function acceptHostedWordPress(array $site, string $requestId, array $account, ?int $diskLimit): void
    {
        $id = (int) $site['id'];
        $lock = self::lockWebsite($id);
        try {
            $previous = self::read($id);
            if (($previous['dispatch_id'] ?? null) === $requestId) {
                return;
            }
            if ($site['status'] !== 'active' || !SiteIsolation::enabled($site)
                || !self::availableForHosted() || !self::emptyRoot((string) $site['document_root'])
                || ($previous !== null && $previous['state'] !== 'failed')) {
                throw new RuntimeException(t('cms.unavailable'));
            }
            self::queue($id, 'wordpress', $account, $requestId, $diskLimit);
        } finally {
            fclose($lock);
        }
        self::start();
    }

    public static function start(): void
    {
        if (function_exists('popen')) {
            $command = escapeshellarg(App::phpCli()) . ' ' . escapeshellarg(App::root() . '/bin/cms-install.php');
            $process = @popen($command . ' > /dev/null 2>&1 &', 'r');
            if ($process !== false) {
                pclose($process);
            }
        }
    }

    public function run(): void
    {
        $directory = self::directory();
        if (!is_dir($directory)) {
            return;
        }
        $lock = fopen($directory . '/worker.lock', 'ce');
        if ($lock === false) {
            return;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return;
            }
            $websites = new WebsiteRepository();
            foreach (glob($directory . '/[0-9]*.json') ?: [] as $file) {
                $id = (int) basename($file, '.json');
                $job = self::read($id);
                if ($job === null || !isset(CmsCatalog::entries()[$job['cms'] ?? ''])) {
                    continue;
                }
                if ($job['state'] === 'installing') {
                    // A previous worker exited while preparing or publishing. Keep all data for recovery.
                    self::write($id, ['cms' => $job['cms'], 'state' => 'interrupted', 'dispatch_id' => $job['dispatch_id'] ?? null]);
                } elseif (in_array($job['state'], ['queued', 'delegated'], true)) {
                    $website = $websites->find($id);
                    if ($website === null || (!empty($website['hosted_cms']) && $website['status'] !== 'active')) {
                        continue;
                    }
                    $websiteLock = self::lockWebsite($id);
                    try {
                        if ($website['hosting_server_id'] !== null) {
                            $this->dispatch($website, $job);
                        } else {
                            $this->install($website, $job);
                        }
                    } finally {
                        fclose($websiteLock);
                    }
                }
            }
        } finally {
            fclose($lock);
        }
    }

    private function dispatch(array $website, array $job): void
    {
        $id = (int) $website['id'];
        try {
            if ($job['state'] === 'queued') {
                $account = json_decode(Crypto::decrypt((string) $job['account']), true, flags: JSON_THROW_ON_ERROR);
                ClusterHosting::request($website, 'cms-queue', [
                    'account' => $account, 'request_id' => $job['dispatch_id'],
                    'disk_limit' => self::hostedDiskLimit($website),
                ]);
                self::write($id, ['cms' => 'wordpress', 'state' => 'delegated']);
                return;
            }
            $status = ClusterHosting::request($website, 'cms-status');
            if (in_array($status['state'] ?? null, ['installed', 'failed', 'interrupted'], true)) {
                self::write($id, [
                    'cms' => 'wordpress', 'state' => $status['state'],
                    'version' => (string) ($status['version'] ?? ''), 'error' => (string) ($status['error'] ?? ''),
                ]);
            }
        } catch (RuntimeException $failure) {
            if ($job['state'] === 'queued' && $failure->getMessage() === t('cms.unavailable')) {
                self::write($id, ['cms' => 'wordpress', 'state' => 'failed', 'error' => 'setup']);
            }
            error_log('Sernuvio CMS dispatch ' . $id . ': ' . $failure->getMessage());
        }
    }

    private static function hostedDiskLimit(array $website): ?int
    {
        $limits = [];
        $siteLimit = (new QuotaManager())->limits($website)['disk'];
        if ($siteLimit > 0) {
            $limits[] = $siteLimit;
        }
        $id = (int) ($website['owner_id'] ?? 0);
        $user = $id > 0 ? (new UserRepository())->find($id) : null;
        if ($user !== null) {
            $plans = new PlanManager();
            $accountLimit = $plans->limits($plans->planOf($user))['disk'];
            if ($accountLimit > 0) {
                $limits[] = max(0, $accountLimit - $plans->usage($id)['disk']);
            }
        }

        return $limits === [] ? null : min($limits);
    }

    private function install(array $website, array $job): void
    {
        $id = (int) $website['id'];
        $cms = (string) $job['cms'];
        $identity = ['cms' => $cms, 'dispatch_id' => $job['dispatch_id'] ?? null];
        $state = $identity + ['state' => 'installing'];
        self::write($id, $state);

        $mysql = new MysqlManager();
        $repository = new DatabaseRepository();
        $workspace = '';
        $dbName = '';
        $databaseCreated = false;
        $userAttempted = false;
        $databaseId = null;
        $published = false;
        $plugin = Plugins::cms()[$cms] ?? null;
        $mitDatenbank = self::needsDatabase($cms);
        $host = MysqlManager::userHost();
        $stage = 'setup';

        try {
            $account = json_decode(Crypto::decrypt((string) $job['account']), true, flags: JSON_THROW_ON_ERROR);
            unset($job['account']);
            $root = (string) $website['document_root'];
            $domain = (string) $website['domain'];
            $isolated = SiteIsolation::enabled($website);
            $socket = $isolated ? SiteIsolation::socket($website) : Hosting::fpmSocket((string) $website['php_version']);
            if (!self::prerequisites($mitDatenbank) || !is_writable($socket) || !Hosting::isValidPath($socket)
                || str_contains(basename(realpath($socket) ?: $socket), 'sernuvio-panel')) {
                throw new RuntimeException('php');
            }
            if ($mitDatenbank && ($mysql->check() !== null || (new QuotaManager())->check($website, 'db_count') !== '')) {
                throw new RuntimeException('mysql');
            }
            if ((!$isolated && $root !== Hosting::documentRoot($domain)) || !Hosting::isValidHostname($domain)
                || !Hosting::isValidPath($root) || !self::emptyRoot($root)) {
                throw new RuntimeException('files');
            }

            $workspace = $isolated ? $this->isolatedWorkspace($website) : $this->workspace($root);
            if (!is_dir($root)) {
                if (!@mkdir($root, Hosting::dirMode(), true)) {
                    throw new RuntimeException('files');
                }
                Hosting::share($root);
            }
            $package = CmsCatalog::unpack($cms, Hosting::phpVersion((string) $website['php_version']), $workspace);
            $site = $package['root'];
            if ($isolated) {
                $diskLimit = $job['disk_limit'] ?? self::hostedDiskLimit($website);
                if ($diskLimit !== null && (new QuotaManager())->measureDir($site)['bytes'] > $diskLimit) {
                    throw new RuntimeException('quota');
                }
            }
            $dbPassword = '';
            if ($mitDatenbank) {
                $stage = 'mysql';
                $dbName = $mysql->fullName('cms_' . bin2hex(random_bytes(8)));
                if ($mysql->databaseExists($dbName) || $mysql->userExists($dbName, $host)) {
                    throw new RuntimeException('mysql');
                }
                $dbPassword = $mysql->generatePassword(32);
                $mysql->createDatabase($dbName);
                $databaseCreated = true;
                $userAttempted = true;
                $mysql->createUser($dbName, $host, $dbPassword, $dbName);
            }
            $stage = 'files';
            $angaben = $account + ['cms' => $cms, 'name' => (string) $website['name'], 'domain' => $domain];
            $installer = $workspace . '/install.php';
            $eigene = [];
            if ($plugin === null) {
                $config = [$this->configure($site, $cms, $domain, $dbName, $dbPassword, $mysql)];
            } else {
                $angaben['database'] = $mitDatenbank ? ['name' => $dbName, 'user' => $dbName, 'password' => $dbPassword,
                    'host' => $mysql->host(), 'port' => $mysql->port()] : null;
                $config = self::pluginFiles($site, $plugin['configure'] === null ? [] : (array) ($plugin['configure'])($angaben));
                // Neben das Webverzeichnis: Das PHP der Webseite darf den Ordner der Plugins nicht lesen
                $eigene = [$workspace . '/plugin-install.php'];
                if (!copy($plugin['install'], $eigene[0])) {
                    throw new RuntimeException('files');
                }
            }
            $token = bin2hex(random_bytes(24));
            $script = file_get_contents(App::root() . '/resources/cms/install.php');
            if ($script === false || file_put_contents($installer, str_replace('__SERNUVIO_INSTALL_TOKEN__', $token, $script)) === false
                || (!$isolated && !Hosting::shareTree($site))) {
                throw new RuntimeException('files');
            }
            foreach ([$installer, ...$eigene] as $datei) {
                if ((!$isolated && !self::shareWorkspace($datei)) || !chmod($datei, 0640)) {
                    throw new RuntimeException('files');
                }
            }
            foreach ($config as $datei) {
                if (!chmod($datei, 0640)) {
                    throw new RuntimeException('files');
                }
            }

            $stage = 'setup';
            $result = CmsFastCgi::install($socket, $installer, $site, $angaben + ['token' => $token]);
            unset($account, $angaben, $token);
            if ($result !== 'installed') {
                throw new RuntimeException($result === 'php' ? 'php' : 'setup');
            }

            $stage = 'webserver';
            $vhost = new VhostManager();
            $vhost->write($website + ['installing_cms' => $cms]);
            if (!$vhost->apply()['ok']) {
                throw new RuntimeException('webserver');
            }

            if ($mitDatenbank) {
                $stage = 'mysql';
                $pdo = Database::connection();
                $pdo->beginTransaction();
                try {
                    $newDatabaseId = $repository->create($id, $dbName);
                    $repository->createUser($newDatabaseId, $dbName, $host, Crypto::encrypt($dbPassword));
                    $pdo->commit();
                    $databaseId = $newDatabaseId;
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $error;
                }
            }

            $stage = 'files';
            clearstatcache(true, $root);
            if (!self::emptyRoot($root)) {
                throw new RuntimeException('files');
            }
            if ($isolated) {
                self::publishIsolated($site, $root);
            } elseif (!@rename($site, $root)) {
                throw new RuntimeException('files');
            }
            $published = true;
            $state = $identity + ['state' => 'installed', 'version' => $package['version']];
        } catch (Throwable $error) {
            $code = $error->getMessage();
            $state = $identity + ['state' => 'failed', 'error' => in_array($code, self::ERRORS, true) ? $code : $stage];
            if (!$published && $databaseCreated) {
                try {
                    if ($userAttempted) {
                        $mysql->dropUser($dbName, $host);
                    }
                    $mysql->dropDatabase($dbName);
                    if ($databaseId !== null) {
                        $repository->delete($databaseId);
                    }
                } catch (Throwable) {
                    $state = $identity + ['state' => 'interrupted'];
                }
            }
        } finally {
            if ($workspace !== '') {
                (new BackupManager())->removeTree($workspace);
            }
        }

        self::write($id, $state);
        if ($state['state'] === 'installed') {
            Plugins::emit('cms.installed', ['website' => $website, 'cms' => $cms, 'version' => $state['version']]);
        }
    }

    /**
     * Dateien, die ein Plugin vor der Installation ablegt.
     *
     * @param array<string, mixed> $files Pfad im Webverzeichnis => Inhalt
     * @return list<string>
     */
    public static function pluginFiles(string $site, array $files): array
    {
        $aus = [];
        foreach ($files as $pfad => $inhalt) {
            if (!is_string($inhalt) || preg_match('#^[A-Za-z0-9_][A-Za-z0-9_.-]*(/[A-Za-z0-9_][A-Za-z0-9_.-]*)*$#D', (string) $pfad) !== 1) {
                throw new RuntimeException('files');
            }
            $datei = $site . '/' . $pfad;
            if ((!is_dir(dirname($datei)) && !mkdir(dirname($datei), 0755, true)) || file_put_contents($datei, $inhalt) === false) {
                throw new RuntimeException('files');
            }
            $aus[] = $datei;
        }

        return $aus;
    }

    private function isolatedWorkspace(array $website): string
    {
        $base = SiteIsolation::cmsRoot($website);
        $directory = $base . '/' . bin2hex(random_bytes(16));
        if (realpath($base) !== $base || !@mkdir($directory, 02750)) {
            throw new RuntimeException('files');
        }

        return $directory;
    }

    private static function publishIsolated(string $source, string $root): void
    {
        $tree = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($tree as $entry) {
            if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile())
                || !chmod($entry->getPathname(), $entry->isDir() ? 02770 : 0660)) {
                throw new RuntimeException('files');
            }
        }
        $entries = array_values(array_diff(scandir($source), ['.', '..', 'index.php']));
        $entries[] = 'index.php';
        $moved = [];
        foreach ($entries as $entry) {
            if (@lstat($root . '/' . $entry) !== false || !@rename($source . '/' . $entry, $root . '/' . $entry)) {
                foreach (array_reverse($moved) as $published) {
                    rename($root . '/' . $published, $source . '/' . $published);
                }
                throw new RuntimeException('files');
            }
            $moved[] = $entry;
        }
    }

    private function workspace(string $root): string
    {
        $base = rtrim((string) App::config('hosting.vhost_root'), '/');
        if ($base === '' || realpath($base) !== $base || !str_starts_with($root, $base . '/')) {
            throw new RuntimeException('files');
        }
        foreach ((new WebsiteRepository())->all() as $website) {
            $servedRoot = realpath((string) $website['document_root']);
            if ($servedRoot !== false && str_starts_with($base . '/', rtrim($servedRoot, '/') . '/')) {
                throw new RuntimeException('files');
            }
        }
        $directory = $base . '/.sv-cms-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0750)) {
            throw new RuntimeException('files');
        }
        if (!self::shareWorkspace($directory)) {
            @rmdir($directory);
            throw new RuntimeException('files');
        }

        return $directory;
    }

    private static function emptyRoot(string $path): bool
    {
        for ($parent = dirname($path); $parent !== '/'; $parent = dirname($parent)) {
            if (is_link($parent)) {
                return false;
            }
        }

        return !is_link($path) && (!file_exists($path)
            || (is_dir($path) && @scandir($path) === ['.', '..']));
    }

    private static function shareWorkspace(string $path): bool
    {
        $group = Hosting::webGroup();

        return $group === '' || @chgrp($path, $group);
    }

    private function configure(string $site, string $cms, string $domain, string $database, string $password, MysqlManager $mysql): string
    {
        if ($cms === 'wordpress') {
            $file = $site . '/wp-config.php';
            $host = $mysql->host();
            if ($host !== 'localhost' || $mysql->port() !== 3306) {
                $host = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $mysql->port();
            }
            $body = "<?php\n";
            $constants = [
                'DB_NAME' => $database, 'DB_USER' => $database, 'DB_PASSWORD' => $password,
                'DB_HOST' => $host, 'DB_CHARSET' => 'utf8mb4', 'DB_COLLATE' => '',
            ];
            foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY',
                'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $key) {
                $constants[$key] = bin2hex(random_bytes(32));
            }
            foreach ($constants as $key => $value) {
                $body .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
            }
            $body .= '$table_prefix = ' . "'wp_';\n"
                . '$site_url = (!empty($_SERVER[\'HTTPS\']) && $_SERVER[\'HTTPS\'] !== \'off\' ? \'https://\' : \'http://\') . '
                . var_export($domain, true) . ";\n"
                . "define('WP_HOME', \$site_url);\ndefine('WP_SITEURL', \$site_url);\n"
                . "if (!defined('ABSPATH')) { define('ABSPATH', __DIR__ . '/'); }\nrequire_once ABSPATH . 'wp-settings.php';\n";
        } else {
            $file = $site . '/sites/default/settings.php';
            $sync = 'sites/default/files/config_' . bin2hex(random_bytes(16)) . '/sync';
            if (!mkdir($site . '/' . $sync, 0775, true)) {
                throw new RuntimeException('files');
            }
            $options = [
                'database' => $database, 'username' => $database, 'password' => $password,
                'host' => $mysql->host(), 'port' => (string) $mysql->port(), 'prefix' => '',
                'driver' => 'mysql', 'namespace' => 'Drupal\\mysql\\Driver\\Database\\mysql',
                'autoload' => 'core/modules/mysql/src/Driver/Database/mysql/',
            ];
            $body = "<?php\n"
                . '$databases[\'default\'][\'default\'] = ' . var_export($options, true) . ";\n"
                . '$settings[\'hash_salt\'] = ' . var_export(bin2hex(random_bytes(32)), true) . ";\n"
                . '$settings[\'config_sync_directory\'] = ' . var_export($sync, true) . ";\n"
                . '$settings[\'trusted_host_patterns\'] = ' . var_export(['^' . preg_quote($domain) . '$'], true) . ";\n";
        }

        if (file_put_contents($file, $body) === false) {
            throw new RuntimeException('files');
        }

        return $file;
    }

    private static function directory(): string
    {
        return App::root() . '/storage/cms-install';
    }

    private static function read(int $id): ?array
    {
        $path = self::directory() . '/' . $id . '.json';
        $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;

        return is_array($data) ? $data : null;
    }

    private static function write(int $id, array $job): void
    {
        $directory = self::directory();
        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('files');
        }
        $temp = tempnam($directory, '.job-');
        if ($temp === false || dirname($temp) !== realpath($directory)) {
            if (is_string($temp)) {
                @unlink($temp);
            }
            throw new RuntimeException('files');
        }
        try {
            if (file_put_contents($temp, json_encode($job, JSON_THROW_ON_ERROR)) === false
                || !rename($temp, $directory . '/' . $id . '.json')) {
                throw new RuntimeException('files');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
