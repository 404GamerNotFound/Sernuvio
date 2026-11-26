<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;

/** Mounts the distribution's phpMyAdmin frontend behind the panel session. */
final class PhpMyAdmin
{
    public const PREFIX = '/tools/phpmyadmin/';
    private const PACKAGE = '/usr/share/phpmyadmin';
    private const CONFIG = '/etc/phpmyadmin/conf.d/90-sernuvio.php';
    private const SESSION = 'phpmyadmin_databases';
    private const LIFETIME = 1800;

    private static ?array $settings = null;
    private static array $credentials = ['', ''];

    public static function available(): bool
    {
        return MysqlManager::isEnabled() && Security::isHttps() && Security::cookieSecure()
            && extension_loaded('mysqli') && is_readable(self::PACKAGE . '/index.php')
            && is_readable('/etc/phpmyadmin/config.inc.php') && is_readable(self::CONFIG)
            && is_writable(App::root() . '/storage/phpmyadmin');
    }

    public static function launch(array $database): ?string
    {
        $id = (int) $database['id'];
        $repository = new DatabaseRepository();
        foreach ($repository->users($id) as $user) {
            if (self::password($repository, $user, (string) $database['name']) === null) {
                continue;
            }
            $grants = array_filter($_SESSION[self::SESSION] ?? [],
                static fn (array $grant): bool => $grant['expires'] > time());
            $grants[$id] = [
                'user' => (int) $user['id'],
                'session' => hash('sha256', session_id()),
                'expires' => time() + self::LIFETIME,
            ];
            $_SESSION[self::SESSION] = $grants;
            $mount = self::PREFIX . $id . '/';
            // Start with a fresh phpMyAdmin session for this database and panel login.
            setcookie('__Secure-phpMyAdmin_https', '', [
                'expires' => 1, 'path' => $mount, 'secure' => true, 'httponly' => true, 'samesite' => 'Strict',
            ]);

            return $mount . 'index.php?route=/database/structure&db=' . rawurlencode($database['name']);
        }

        return null;
    }

    /** Returns a fixed package entry point to include, or serves a static asset. */
    public static function serve(string $root, string $path): ?string
    {
        App::init($root);
        if (!self::available() || !preg_match('~^' . self::PREFIX . '([1-9][0-9]*)/(.*)$~D', $path, $parts)
            || (string) (int) $parts[1] !== $parts[1]) {
            http_response_code(404);
            return null;
        }
        $id = (int) $parts[1];
        $entry = $parts[2] === '' ? 'index.php' : $parts[2];
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($entry, ['index.php', 'url.php', 'close'], true)) {
            self::asset($entry, $method);
            return null;
        }
        if (!in_array($method, ['GET', 'POST'], true)) {
            http_response_code(405);
            return null;
        }

        App::startSession();
        header('Cache-Control: no-store');
        if (!Auth::isAdmin()) {
            http_response_code(403);
            return null;
        }
        $repository = new DatabaseRepository();
        $database = $repository->find($id);
        if ($database === null) {
            unset($_SESSION[self::SESSION][$id]);
            http_response_code(404);
            return null;
        }
        $back = self::websiteUrl((int) $database['website_id']);
        if ($entry === 'close') {
            unset($_SESSION[self::SESSION][$id]);
            Response::redirect($back);
        }
        $grant = $_SESSION[self::SESSION][$id] ?? null;
        if (!is_array($grant) || $grant['expires'] <= time()
            || !hash_equals($grant['session'], hash('sha256', session_id()))) {
            Response::redirect($back);
        }
        $user = $repository->findUser($grant['user']);
        $password = $user !== null && (int) $user['site_database_id'] === $id
            ? self::password($repository, $user, (string) $database['name']) : null;
        if ($password === null) {
            unset($_SESSION[self::SESSION][$id]);
            Flash::set('error', t('db.phpmyadmin_account'));
            Response::redirect($back);
        }

        session_write_close();
        session_id('');
        $_SESSION = [];

        $mysql = new MysqlManager();
        $mount = self::PREFIX . $id . '/';
        self::$settings = ['name' => $database['name'], 'host' => $mysql->host(), 'port' => $mysql->port(),
            'close' => $mount . 'close'];
        self::$credentials = [(string) $user['username'], $password];
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $mount . $entry;
        $_SERVER['SCRIPT_FILENAME'] = self::PACKAGE . '/' . $entry;
        unset($_SERVER['PATH_INFO'], $_SERVER['ORIG_PATH_INFO']);

        chdir(self::PACKAGE);

        return $_SERVER['SCRIPT_FILENAME'];
    }

    public static function websiteUrl(int $websiteId): string
    {
        return '/websites/' . $websiteId . '?tab=databases#sv-databases';
    }

    public static function settings(): ?array
    {
        return self::$settings;
    }

    public static function credentials(): array
    {
        return self::$credentials;
    }

    private static function password(DatabaseRepository $repository, array $user, string $database): ?string
    {
        try {
            $encrypted = $repository->findUserSecret((int) $user['id']);
            $password = $encrypted === null ? '' : Crypto::decrypt($encrypted);

            return (new MysqlManager())->canManageOnly($user, $password, $database) ? $password : null;
        } catch (RuntimeException) {
            return null;
        }
    }

    private static function asset(string $entry, string $method): void
    {
        $types = [
            'css' => 'text/css', 'js' => 'text/javascript', 'json' => 'application/json',
            'svg' => 'image/svg+xml', 'png' => 'image/png', 'gif' => 'image/gif', 'jpg' => 'image/jpeg',
            'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        ];
        $extension = pathinfo($entry, PATHINFO_EXTENSION);
        if (!in_array($method, ['GET', 'HEAD'], true) || !isset($types[$extension])
            || ($entry !== 'favicon.ico' && !preg_match('~^(?:js|themes)/(?:[a-zA-Z0-9_-][a-zA-Z0-9._-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9._-]*$~D', $entry))) {
            http_response_code(404);
            return;
        }
        $file = realpath(self::PACKAGE . '/' . $entry);
        if ($file === false || (!str_starts_with($file, self::PACKAGE . '/') && !str_starts_with($file, '/usr/share/javascript/'))
            || pathinfo($file, PATHINFO_EXTENSION) !== $extension || !is_file($file) || !is_readable($file)) {
            http_response_code(404);
            return;
        }

        header('Content-Type: ' . $types[$extension]);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=3600');
        header('Content-Length: ' . filesize($file));
        if ($method === 'GET') {
            readfile($file);
        }
    }
}
