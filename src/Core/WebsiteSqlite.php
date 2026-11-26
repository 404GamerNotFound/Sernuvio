<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use FilesystemIterator;
use PDO;
use RuntimeException;

/** Central SQLite files for hosted websites and their existing operator-registered databases. */
final class WebsiteSqlite
{
    public const CONFIG = '/etc/sernuvio/website-sqlite.json';
    private const DIRECTORY = '/var/lib/sernuvio/website-sqlite';
    private const MANAGED = '/var/lib/sernuvio/managed-sqlite';

    public static function available(): bool
    {
        return extension_loaded('pdo_sqlite') && SiteIsolation::available();
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,62}$/D', $name);
    }

    public static function overlapsDocumentRoot(string $path): bool
    {
        foreach ([$path, realpath($path)] as $candidate) {
            if ($candidate === false || !str_starts_with($candidate, '/')) {
                continue;
            }
            $root = rtrim($candidate, '/') . '/';
            foreach ([self::MANAGED . '/', self::DIRECTORY . '/'] as $storage) {
                if (str_starts_with($storage, $root) || str_starts_with($root, $storage)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function directory(array $website): string
    {
        return self::MANAGED . '/' . SiteIsolation::account($website);
    }

    /** @return list<array{name: string, path: string, size: int, updated: int}> */
    public static function managed(array $website): array
    {
        $directory = self::directory($website);
        if (!is_dir($directory) || !is_readable($directory) || realpath($directory) !== $directory) {
            return [];
        }

        $databases = [];
        foreach (new FilesystemIterator($directory) as $file) {
            $filename = $file->getFilename();
            $name = substr($filename, 0, -strlen('.sqlite'));
            if (!str_ends_with($filename, '.sqlite') || !self::validName($name)) {
                continue;
            }
            $path = $file->getPathname();
            $stat = @lstat($path);
            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                continue;
            }
            $databases[$name] = ['name' => $name, 'path' => $path, 'size' => $stat['size'], 'updated' => $stat['mtime']];
        }
        ksort($databases);

        return array_values($databases);
    }

    public static function create(array $website, string $name, bool $prepareOnly = false, ?string $snapshot = null): string
    {
        if (!self::available()) {
            throw new RuntimeException(t('sqlite.unavailable'));
        }
        if (!self::validName($name)) {
            throw new RuntimeException(t('sqlite.name_invalid'));
        }
        if (self::overlapsDocumentRoot((string) $website['document_root'])) {
            throw new RuntimeException(t('flash.document_root_invalid'));
        }

        $directory = self::directory($website);
        $path = $directory . '/' . $name . '.sqlite';
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException(t('sqlite.exists'));
        }

        (new SiteIsolation())->run($website, 'sqlite-prepare', [
            'isolated' => SiteIsolation::enabled($website), 'prepare_only' => $prepareOnly,
        ]);
        if (realpath($directory) !== $directory || !is_writable($directory)) {
            throw new RuntimeException(t('sqlite.create_failed'));
        }

        $temp = tempnam($directory, '.new-');
        if ($temp === false || dirname($temp) !== $directory) {
            if ($temp !== false) {
                @unlink($temp);
            }
            throw new RuntimeException(t('sqlite.create_failed'));
        }
        try {
            if ($snapshot === null) {
                $db = new PDO('sqlite:' . $temp, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                // Opening an empty SQLite database alone may leave a zero-byte file.
                $db->exec('VACUUM');
                $db = null;
            } elseif (!copy($snapshot, $temp)) {
                throw new RuntimeException(t('sqlite.create_failed'));
            }
            self::verify($temp);

            if (!chmod($temp, 0660)) {
                throw new RuntimeException(t('sqlite.create_failed'));
            }
            // Publish in the same directory with an exclusive link. Existing
            // databases, including matches from concurrent requests, stay intact.
            if (!@link($temp, $path)) {
                throw new RuntimeException(t(file_exists($path) || is_link($path) ? 'sqlite.exists' : 'sqlite.create_failed'));
            }
        } finally {
            @unlink($temp);
        }
        return $path;
    }

    public static function archive(array $website, string $name): void
    {
        foreach (self::managed($website) as $entry) {
            if ($entry['name'] === $name) {
                (new SiteIsolation())->run($website, 'sqlite-archive', ['name' => $name]);
                return;
            }
        }
    }

    /** @return array<string, int> Source website ID on a mirror, zero for a primary. */
    public static function registrations(): array
    {
        if (!is_file(self::CONFIG)) {
            return [];
        }
        $json = file_get_contents(self::CONFIG, false, null, 0, 65537);
        if ($json === false || strlen($json) > 65536) {
            throw new RuntimeException('Cannot read website SQLite configuration');
        }
        $sites = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($sites)) {
            throw new RuntimeException('Invalid website SQLite configuration');
        }
        foreach ($sites as $domain => $source) {
            if (!is_string($domain) || !Hosting::isValidHostname($domain) || !is_int($source) || $source < 0) {
                throw new RuntimeException('Invalid website SQLite registration');
            }
        }

        return $sites;
    }

    public static function path(string $domain): string
    {
        if (!Hosting::isValidHostname($domain)) {
            throw new RuntimeException('Invalid SQLite website domain');
        }

        return self::DIRECTORY . '/' . $domain . '/website.sqlite';
    }

    public static function info(string $domain): ?array
    {
        $source = self::registrations()[$domain] ?? null;
        if ($source === null) {
            return null;
        }
        $path = self::path($domain);
        $present = is_file($path) && realpath($path) === $path;

        return ['path' => $path, 'mirror' => $source > 0,
            'size' => $present ? filesize($path) : false, 'updated' => $present ? filemtime($path) : false];
    }

    /** Make a transactionally consistent, standalone copy including committed WAL data. */
    public static function snapshot(string $source, string $target): void
    {
        if (file_exists($target) || is_link($target)) {
            throw new RuntimeException('SQLite snapshot already exists');
        }
        $db = self::open($source);
        $db->exec('PRAGMA busy_timeout=5000');
        $db->exec('VACUUM INTO ' . $db->quote($target));
        self::verify($target);
    }

    public static function verify(string $path): void
    {
        $db = self::open($path);
        if ($db->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN) !== ['ok']
            || $db->query('PRAGMA foreign_key_check')->fetchColumn() !== false) {
            throw new RuntimeException('SQLite snapshot failed integrity checks');
        }
    }

    private static function open(string $path): PDO
    {
        if (!is_file($path) || realpath($path) !== $path) {
            throw new RuntimeException('SQLite database is missing or its path has changed');
        }

        return new PDO('sqlite:' . $path, options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
    }
}
