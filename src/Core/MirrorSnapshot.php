<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class MirrorSnapshot
{
    public readonly array $manifest;
    public readonly string $files;
    public readonly ?string $shared;
    public readonly array $databases;

    public function __construct(public readonly string $directory, int $id, string $domain, bool $websiteCopy = false)
    {
        $file = $directory . '/manifest.json';
        $raw = is_file($file) && !is_link($file) ? file_get_contents($file, false, null, 0, 65536) : false;
        $manifest = is_string($raw) ? json_decode($raw, true, 16) : null;
        if (($manifest['website_id'] ?? null) !== $id || ($manifest['domain'] ?? null) !== $domain) {
            throw new RuntimeException('Snapshot does not match this website');
        }
        $this->manifest = $manifest;
        $files = $manifest['files_dir'] ?? null;
        if (!is_string($files) || in_array($files, ['databases', 'shared'], true) || (!$websiteCopy && $files === 'current')
            || (str_contains($files, '/') && preg_match('#^releases/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$#D', $files) !== 1)) {
            throw new RuntimeException('Invalid website layout in the snapshot');
        }
        $this->files = $this->checkDirectory($files);
        $this->shared = ($manifest['shared_dir'] ?? '') === 'shared' ? $this->checkDirectory('shared') : null;
        if ($this->shared !== null && (!isset($manifest['release_base']) || !str_contains($files, '/'))) {
            throw new RuntimeException('Invalid shared directory in the snapshot');
        }
        $dir = $this->checkDirectory('databases');
        $names = $manifest['databases'] ?? null;
        if (!is_array($names) || !array_is_list($names) || count($names) > 100) {
            throw new RuntimeException('Invalid database list');
        }
        $databases = [];
        foreach ($names as $name) {
            $sql = is_string($name) ? $dir . '/' . $name . '.sql' : '';
            if (!is_string($name)
                || !($websiteCopy ? MysqlManager::isValidIdentifier($name) : MysqlManager::isValidName($name))
                || isset($databases[$name])
                || !is_file($sql) || is_link($sql)) {
                throw new RuntimeException('Invalid database in the snapshot');
            }
            $databases[$name] = $sql;
        }
        $this->databases = $databases;
    }

    public function normalizeLinks(): void
    {
        $roots = array_filter([$this->files, $this->shared]);
        $links = [];
        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST) as $item) {
                $path = $item->getPathname();
                if ($item->isLink()) {
                    $links[] = $path;
                    $target = readlink($path);
                    if ($target === false) {
                        throw new RuntimeException('Cannot read a mirror link');
                    }
                    if (str_starts_with($target, '/')) {
                        $sourceBase = $this->manifest['release_base'] ?? null;
                        $sourceRoot = $this->manifest['document_root'] ?? null;
                        if (is_string($sourceBase) && $sourceBase !== '/' && str_starts_with($target, $sourceBase . '/')) {
                            $relative = substr($target, strlen($sourceBase) + 1);
                        } elseif (is_string($sourceRoot) && $sourceRoot !== '/' && str_starts_with($target, $sourceRoot . '/')) {
                            $relative = $this->manifest['files_dir'] . '/' . substr($target, strlen($sourceRoot) + 1);
                        } else {
                            throw new RuntimeException('A link points outside the website');
                        }
                        $depth = substr_count(substr($path, strlen($this->directory) + 1), '/');
                        if (!unlink($path) || !symlink(str_repeat('../', $depth) . $relative, $path)) {
                            throw new RuntimeException('Cannot rebase a mirror link');
                        }
                    }
                } elseif (!$item->isFile() && !$item->isDir()) {
                    throw new RuntimeException('Invalid file in the snapshot');
                }
            }
        }
        clearstatcache(true);
        foreach ($links as $link) {
            $resolved = realpath($link);
            if ($resolved !== false && $this->inside($resolved, $roots)) {
                continue;
            }
            throw new RuntimeException('A mirror link does not resolve inside the website');
        }
    }

    public function revision(): string
    {
        $entries = [];
        foreach (['files' => $this->files, 'shared' => $this->shared] as $type => $root) {
            if ($root === null) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST) as $item) {
                $key = $type . '/' . substr($item->getPathname(), strlen($root) + 1);
                $entries[$key] = match (true) {
                    $item->isLink() => 'link:' . readlink($item->getPathname()),
                    $item->isDir() => 'dir',
                    $item->isFile() => self::hash($item->getPathname()),
                    default => throw new RuntimeException('Invalid file in the snapshot'),
                };
            }
        }
        foreach ($this->databases as $name => $path) {
            $entries['db/' . $name] = self::hash($path);
        }
        ksort($entries, SORT_STRING);

        return hash('sha256', serialize([$entries, $this->manifest['website'] ?? []]));
    }

    private static function hash(string $file): string
    {
        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new RuntimeException('Cannot read a snapshot file');
        }

        return $hash;
    }

    private function checkDirectory(mixed $relative): string
    {
        if (!is_string($relative) || preg_match('#^(?:[a-zA-Z0-9_-][a-zA-Z0-9_.-]*/)*[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$#D', $relative) !== 1) {
            throw new RuntimeException('Invalid directory in the snapshot');
        }
        $path = $this->directory . '/' . $relative;
        if (!is_dir($path) || realpath($path) !== $path) {
            throw new RuntimeException('Missing directory in the snapshot');
        }

        return $path;
    }

    private function inside(string $path, array $roots): bool
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, $root . '/')) {
                return true;
            }
        }

        return false;
    }
}
