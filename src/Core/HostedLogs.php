<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Protokolle für Webseiten auf einem Hosting-Knoten.
 *
 * Die Dateien liegen auf dem Knoten, der Webserver dort schreibt sie. Der
 * Hauptserver fragt nur ab: die Ansicht, die neuen Zeilen seit dem letzten
 * Abruf, die Auswertung, und gedrehte Kopien in Stücken wie bei den
 * Sicherungen. Der Pfad kommt nie aus dem Auftrag — nur der Schlüssel
 * (`access`, `error`) und bei gedrehten Kopien ein Name, der in der Liste des
 * Ordners stehen muss.
 */
final class HostedLogs
{
    public const OPERATIONS = ['log-index', 'log-read', 'log-clear', 'log-stats', 'log-chunk'];

    public const CHUNK = 6 * 1024 * 1024;

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!LogManager::isEnabled()) {
            throw new RuntimeException(t('flash.log_disabled'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        $logs = new LogManager();
        $key = is_string($input['key'] ?? null) ? $input['key'] : '';

        switch ($operation) {
            case 'log-index':
                if (!LogManager::isValidKey($key)) {
                    $key = (string) (LogManager::keys()[0] ?? 'access');
                }
                $path = $logs->path($site, $key);
                $files = [];
                foreach ($logs->available($site) as $file) {
                    $files[] = ['key' => (string) $file['key'], 'exists' => (bool) $file['exists'],
                        'readable' => (bool) $file['readable'], 'size' => (int) $file['size']];
                }

                return [
                    'files' => $files, 'current' => $key, 'dir' => $path === null ? '' : dirname($path),
                    'any' => $logs->anyReadable($site),
                    'rotated' => $path === null ? [] : LogManager::rotated($path),
                ];
            case 'log-read':
                $offset = $input['offset'] ?? -1;
                if (!LogManager::isValidKey($key) || !is_int($offset)) {
                    throw new RuntimeException(t('flash.log_unknown'));
                }

                return $logs->read($site, $key, max(-1, $offset));
            case 'log-clear':
                if (!LogManager::isValidKey($key)) {
                    throw new RuntimeException(t('flash.log_unknown'));
                }
                if (!$logs->clear($site, $key)) {
                    throw new RuntimeException(t('flash.log_not_writable'));
                }

                return [];
            case 'log-stats':
                $path = LogManager::isValidKey('access') ? $logs->path($site, 'access') : null;
                $readable = $path !== null && is_file($path) && is_readable($path);

                return ['readable' => $readable, 'stats' => $readable ? AccessStats::fromFile($path) : null];
            case 'log-chunk':
                return self::chunk($logs, $site, $key, $input);
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }
    }

    /** @return array{data: string, offset: int, size: int, done: bool, name: string} */
    private static function chunk(LogManager $logs, array $site, string $key, array $input): array
    {
        $active = LogManager::isValidKey($key) ? $logs->path($site, $key) : null;
        $name = is_string($input['name'] ?? null) ? $input['name'] : '';
        $offset = $input['offset'] ?? null;
        $found = null;
        foreach ($active === null ? [] : LogManager::rotated($active) as $file) {
            if ($file['name'] === $name) {
                $found = $file;
            }
        }
        if ($found === null || !is_int($offset) || $offset < 0) {
            throw new RuntimeException(t('logs.rotated_missing'));
        }
        $path = dirname((string) $active) . '/' . $found['name'];
        $size = (int) filesize($path);
        $handle = $offset <= $size ? LogManager::open($path) : null;
        if ($handle === null || fseek($handle, $offset) !== 0) {
            throw new RuntimeException(t('logs.rotated_missing'));
        }
        $data = $offset === $size ? '' : (string) fread($handle, self::CHUNK);
        fclose($handle);
        $next = $offset + strlen($data);

        return ['data' => base64_encode($data), 'offset' => $next, 'size' => $size, 'done' => $next >= $size,
            'name' => $found['name']];
    }

    // --- Hauptserver ----------------------------------------------------

    /** Für logs/index.php. @return array<string, mixed> */
    public static function normalizeIndex(array $data): array
    {
        $files = [];
        foreach (is_array($data['files'] ?? null) ? $data['files'] : [] as $file) {
            if (!is_array($file) || !LogManager::isValidKey((string) ($file['key'] ?? ''))) {
                continue;
            }
            $files[] = ['key' => $file['key'], 'label' => $file['key'], 'path' => '',
                'exists' => ($file['exists'] ?? false) === true, 'readable' => ($file['readable'] ?? false) === true,
                'size' => is_int($file['size'] ?? null) ? max(0, $file['size']) : 0, 'modified' => null];
        }
        $rotated = [];
        foreach (is_array($data['rotated'] ?? null) ? $data['rotated'] : [] as $file) {
            if (is_array($file) && is_string($file['name'] ?? null) && preg_match('/^[A-Za-z0-9._-]{1,200}$/D', $file['name']) === 1) {
                $rotated[] = ['name' => $file['name'], 'size' => is_int($file['size'] ?? null) ? $file['size'] : 0,
                    'modified' => is_int($file['modified'] ?? null) ? $file['modified'] : 0];
            }
        }
        $current = (string) ($data['current'] ?? '');

        return [
            'files' => $files,
            'current' => LogManager::isValidKey($current) ? $current : (string) (LogManager::keys()[0] ?? 'access'),
            'dir' => is_string($data['dir'] ?? null) ? $data['dir'] : '',
            'any' => ($data['any'] ?? false) === true,
            'rotated' => $rotated,
        ];
    }

    /** Für die Abrufe des Browsers, in der Form von LogManager::read(). @return array<string, mixed> */
    public static function normalizeRead(array $data): array
    {
        return [
            'lines' => array_values(array_filter(is_array($data['lines'] ?? null) ? $data['lines'] : [], 'is_string')),
            'offset' => is_int($data['offset'] ?? null) ? max(0, $data['offset']) : 0,
            'size' => is_int($data['size'] ?? null) ? max(0, $data['size']) : 0,
            'rotated' => ($data['rotated'] ?? false) === true,
            'exists' => ($data['exists'] ?? false) === true,
            'readable' => ($data['readable'] ?? false) === true,
            'truncated' => ($data['truncated'] ?? false) === true,
        ];
    }
}
