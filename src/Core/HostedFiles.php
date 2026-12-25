<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class HostedFiles
{
    public static function perform(array $site, string $operation, array $input): array
    {
        $id = (int) $site['id'];
        if (!in_array($operation, ['usage', 'list', 'read', 'download'], true)) {
            $lock = CmsInstaller::lockWebsite($id);
            if (CmsInstaller::busy($id)) {
                throw new RuntimeException(t('hosting.cms_busy'));
            }
        }

        return self::apply(new FileManager(HostedSite::fileRoot($site)), $operation, $input);
    }

    /** Die eigentliche Dateioperation, auch für Webseiten ohne Hosting-Weg (SiteFiles). */
    public static function apply(FileManager $files, string $operation, array $input): array
    {
        $path = self::text($input, 'path');
        if ($operation === 'list') {
            return ['entries' => $files->listDirectory($path), 'parent' => $files->parentOf($path)];
        }
        if ($operation === 'usage') {
            return (new QuotaManager())->measureDir($files->root());
        }
        if ($operation === 'read') {
            return ['content' => $files->read($path), 'parent' => $files->parentOf($path)];
        }
        if ($operation === 'download') {
            $file = $files->resolve($path);
            if (!is_file($file)) {
                throw new RuntimeException(t('hosting.invalid_request'));
            }
            $content = file_get_contents($file, false, null, 0, ClusterHosting::MAX_FILE + 1);
            if ($content === false || strlen($content) > ClusterHosting::MAX_FILE) {
                throw new RuntimeException(t('hosting.file_too_large'));
            }
            return ['name' => basename($file), 'contents' => base64_encode($content)];
        }

        $name = self::text($input, 'name');
        switch ($operation) {
            case 'save':
                $content = self::text($input, 'content', ClusterHosting::MAX_FILE);
                $files->read($path);
                $files->write($path, $content);
                break;
            case 'create-file':
                $files->createFile($path, $name);
                break;
            case 'create-directory':
                $files->createDirectory($path, $name);
                break;
            case 'rename':
                $files->rename($path, $name);
                break;
            case 'delete':
                $files->delete($path);
                break;
            case 'upload':
                $encoded = self::text($input, 'contents', ClusterHosting::MAX_MESSAGE);
                $contents = base64_decode($encoded, true);
                if ($contents === false || strlen($contents) > ClusterHosting::MAX_FILE) {
                    throw new RuntimeException(t('hosting.file_too_large'));
                }
                $target = $files->resolveNew($path, $name);
                // Nur auf ausdrücklichen Wunsch (App: „Ersetzen“, Dateien-App); sonst bleibt Vorhandenes stehen
                if (($input['replace'] ?? '') === '1' && is_file($target) && !is_link($target)) {
                    $files->write(ltrim($path . '/' . $name, '/'), $contents);
                    break;
                }
                $handle = @fopen($target, 'xb');
                if ($handle === false) {
                    throw new RuntimeException(t('hosting.file_exists'));
                }
                try {
                    $ok = fwrite($handle, $contents) === strlen($contents);
                } finally {
                    fclose($handle);
                }
                if (!$ok) {
                    @unlink($target);
                    throw new RuntimeException(t('hosting.unavailable'));
                }
                Hosting::share($target);
                break;
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        return [];
    }

    private static function text(array $input, string $key, int $limit = 4096): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value) || strlen($value) > $limit) {
            throw new RuntimeException(t('hosting.invalid_request'));
        }

        return $value;
    }
}
