<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\DatabaseRepository;
use Sernuvio\Repositories\HostedDatabaseRepository;
use Throwable;

final class HostedDatabases
{
    public static function valid(string $kind, string $name): bool
    {
        return match ($kind) {
            'mysql' => MysqlManager::isValidName($name),
            'sqlite' => WebsiteSqlite::validName($name),
            default => false,
        };
    }

    public static function resource(array $site, string $kind, string $name): string
    {
        return $kind === 'mysql' ? 'svh_' . substr(hash('sha256', $site['hosting_key'] . ':' . $name), 0, 24) : $name;
    }

    public static function inspect(array $site): array
    {
        $repository = new DatabaseRepository();
        $entries = [];
        foreach ($repository->forWebsite((int) $site['id']) as $entry) {
            $entries[] = ['kind' => 'mysql', 'resource' => $entry['name'], 'name' => $entry['name']];
        }
        foreach (WebsiteSqlite::managed($site) as $entry) {
            $entries[] = ['kind' => 'sqlite', 'resource' => $entry['name'], 'name' => $entry['name'], 'path' => $entry['path']];
        }

        return [
            'entries' => $entries,
            'mysql' => MysqlManager::isEnabled() && (new MysqlManager())->check() === null,
            'sqlite' => WebsiteSqlite::available(),
        ];
    }

    public static function count(array $site): int
    {
        $id = (int) $site['id'];
        $requests = (new HostedDatabaseRepository())->forWebsite($id);
        $count = count($requests);
        $cms = !empty($site['hosted_cms']);
        if ($site['hosting_server_id'] !== null) {
            return $count + (int) $cms;
        }

        $requestsByResource = [];
        foreach ($requests as $request) {
            $requestsByResource[$request['kind']][$request['resource']] = true;
        }
        $mysqlCount = 0;
        foreach ((new DatabaseRepository())->forWebsite($id) as $entry) {
            if (!isset($requestsByResource['mysql'][$entry['name']])) {
                $mysqlCount++;
            }
        }
        foreach (WebsiteSqlite::managed($site) as $entry) {
            $count += (int) !isset($requestsByResource['sqlite'][$entry['name']]);
        }

        return $count + max((int) $cms, $mysqlCount)
            + (int) (WebsiteSqlite::info((string) $site['domain']) !== null);
    }

    public static function create(array $site, string $kind, string $name): void
    {
        if (!self::valid($kind, $name)) {
            throw new RuntimeException(t('hosting.database_name_invalid'));
        }
        if ($kind === 'sqlite') {
            foreach (WebsiteSqlite::managed($site) as $entry) {
                if ($entry['name'] === $name) {
                    return;
                }
            }
            $site['document_root'] = HostedSite::fileRoot($site);
            WebsiteSqlite::create($site, $name, $site['status'] !== 'active');
            return;
        }

        $id = (int) $site['id'];
        $resource = self::resource($site, $kind, $name);
        $repository = new DatabaseRepository();
        $existing = $repository->findByName($resource);
        if ($existing !== null && (int) $existing['website_id'] === $id) {
            return;
        }
        $mysql = new MysqlManager();
        $host = MysqlManager::userHost();
        if ($existing !== null || !MysqlManager::isEnabled() || $mysql->check() !== null
            || $mysql->databaseExists($resource) || $mysql->userExists($resource, $host)) {
            throw new RuntimeException(t('hosting.database_failed'));
        }
        $password = $mysql->generatePassword();
        $mysql->createDatabase($resource);
        $userCreated = false;
        $db = Database::connection();
        try {
            $mysql->createUser($resource, $host, $password, $resource);
            $userCreated = true;
            $db->beginTransaction();
            $databaseId = $repository->create($id, $resource);
            $repository->createUser($databaseId, $resource, $host, Crypto::encrypt($password));
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($userCreated) {
                $mysql->dropUser($resource, $host);
            }
            $mysql->dropDatabase($resource);
            throw $error;
        }
    }

    public static function connection(array $site, string $resource): array
    {
        $repository = new DatabaseRepository();
        $database = self::findMysql($repository, $site, $resource);
        $user = $database === null ? null : ($repository->users((int) $database['id'])[0] ?? null);
        if ($user === null) {
            throw new RuntimeException(t('flash.db_not_found'));
        }

        $mysql = new MysqlManager();
        return ['host' => $mysql->host(), 'port' => $mysql->port(), 'name' => $database['name'],
            'username' => $user['username'], 'password' => Crypto::decrypt($repository->findUserSecret((int) $user['id']) ?? '')];
    }

    public static function remove(array $site, string $kind, string $resource): void
    {
        if ($kind === 'sqlite' && WebsiteSqlite::validName($resource)) {
            WebsiteSqlite::archive($site, $resource);
            return;
        }
        if ($kind !== 'mysql') {
            throw new RuntimeException(t('hosting.invalid_request'));
        }

        $repository = new DatabaseRepository();
        $database = self::findMysql($repository, $site, $resource);
        if ($database === null) {
            return;
        }

        $mysql = new MysqlManager();
        foreach ($repository->users((int) $database['id']) as $user) {
            $mysql->dropUser((string) $user['username'], (string) $user['host']);
        }
        $mysql->dropDatabase((string) $database['name']);
        $repository->delete((int) $database['id']);
    }

    private static function findMysql(DatabaseRepository $repository, array $site, string $resource): ?array
    {
        $database = $repository->findByName($resource);
        if ($database !== null && (int) $database['website_id'] !== (int) $site['id']) {
            throw new RuntimeException(t('flash.db_not_found'));
        }
        return $database;
    }
}
