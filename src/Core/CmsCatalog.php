<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use ZipArchive;

/** The catalog selects releases at install time. Every network destination is fixed here. */
final class CmsCatalog
{
    public const ENTRIES = [
        'wordpress' => ['name' => 'WordPress', 'login' => '/wp-login.php'],
        'drupal' => ['name' => 'Drupal', 'login' => '/user/login'],
    ];

    /** @return array{version: string, root: string} */
    public static function unpack(string $cms, string $phpVersion, string $directory): array
    {
        $checksums = null;
        $checksum = null;
        if ($cms === 'wordpress') {
            $offers = self::json('https://api.wordpress.org/core/version-check/1.7/?version=0.0&locale=en_US&php=' . rawurlencode($phpVersion));
            $version = '';
            foreach (($offers['offers'] ?? []) as $offer) {
                if (($offer['response'] ?? '') === 'upgrade' && ($offer['locale'] ?? '') === 'en_US'
                    && self::stableVersion((string) ($offer['version'] ?? ''))
                    && is_string($offer['php_version'] ?? null)
                    && version_compare($phpVersion, $offer['php_version'], '>=')
                    && ($version === '' || version_compare((string) $offer['version'], $version, '>'))) {
                    $version = (string) $offer['version'];
                }
            }
            if ($version === '') {
                throw new RuntimeException('release');
            }
            $url = 'https://downloads.wordpress.org/release/wordpress-' . $version . '.zip';
            $base = 'wordpress';
            $checksums = self::json('https://api.wordpress.org/core/checksums/1.0/?locale=en_US&version=' . $version)['checksums'] ?? null;
            if (!is_array($checksums) || !isset($checksums['index.php'], $checksums['wp-includes/version.php'])) {
                throw new RuntimeException('release');
            }
        } elseif ($cms === 'drupal') {
            [$version, $checksum] = self::drupalRelease($phpVersion);
            $base = 'drupal-' . $version;
            $url = 'https://ftp.drupal.org/files/projects/' . $base . '.zip';
        } else {
            throw new RuntimeException('release');
        }

        $archive = $directory . '/package.zip';
        self::request($url, 100 * 1024 * 1024, $archive);
        if ($checksum !== null && !hash_equals($checksum, (string) hash_file('md5', $archive))) {
            throw new RuntimeException('archive');
        }

        $root = $directory . '/site';
        if (!mkdir($root, 0750)) {
            throw new RuntimeException('files');
        }
        self::extract($archive, $base, $root, $checksums);

        return ['version' => $version, 'root' => $root];
    }

    private static function drupalRelease(string $phpVersion): array
    {
        $xml = @simplexml_load_string(self::request('https://updates.drupal.org/release-history/drupal/current', 8 * 1024 * 1024), 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false || (string) $xml->short_name !== 'drupal') {
            throw new RuntimeException('release');
        }

        $releases = [];
        $branches = explode(',', (string) $xml->supported_branches);
        foreach ($xml->releases->release as $release) {
            $version = (string) $release->version;
            if (!self::stableVersion($version) || (string) $release->status !== 'published'
                || (string) $release->security['covered'] !== '1') {
                continue;
            }
            [$major, $minor] = explode('.', $version);
            $minimum = match ($major) {
                '10' => '8.1', '11' => '8.3', '12' => '8.5', default => null,
            };
            if (!in_array($major . '.' . $minor . '.', $branches, true)
                || ($minimum !== null && version_compare($phpVersion, $minimum, '<'))) {
                continue;
            }
            foreach ($release->terms->term as $term) {
                if ((string) $term->value === 'Insecure') {
                    continue 2;
                }
            }
            foreach ($release->files->file as $file) {
                $checksum = (string) $file->md5;
                if ((string) $file->archive_type === 'zip' && preg_match('/^[a-f0-9]{32}$/D', $checksum)) {
                    $releases[$version] = $checksum;
                    break;
                }
            }
        }
        if ($releases === []) {
            throw new RuntimeException('release');
        }
        uksort($releases, 'version_compare');
        $version = (string) array_key_last($releases);

        return [$version, $releases[$version]];
    }

    private static function stableVersion(string $version): bool
    {
        return preg_match('/^\d+\.\d+(?:\.\d+)?$/D', $version) === 1;
    }

    private static function json(string $url): array
    {
        $data = json_decode(self::request($url, 4 * 1024 * 1024), true);
        if (!is_array($data)) {
            throw new RuntimeException('release');
        }

        return $data;
    }

    private static function request(string $url, int $limit, ?string $destination = null): string
    {
        $stream = $destination === null ? fopen('php://temp', 'w+b') : @fopen($destination, 'xb');
        if ($stream === false) {
            throw new RuntimeException('files');
        }
        $bytes = 0;
        $curl = curl_init($url);
        try {
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 100,
                CURLOPT_FAILONERROR => true,
                CURLOPT_USERAGENT => 'Sernuvio CMS Installer',
                CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use ($stream, &$bytes, $limit): int {
                    $bytes += strlen($data);

                    return $bytes <= $limit ? (int) fwrite($stream, $data) : 0;
                },
            ]);
            if (curl_exec($curl) !== true || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || $bytes === 0) {
                throw new RuntimeException('download');
            }
            if ($destination === null) {
                rewind($stream);

                return (string) stream_get_contents($stream);
            }

            return '';
        } finally {
            fclose($stream);
        }
    }

    private static function extract(string $archive, string $base, string $to, ?array $checksums): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('archive');
        }

        try {
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false || $i >= 40000 || ($total += $stat['size']) > 350 * 1024 * 1024) {
                    throw new RuntimeException('archive');
                }
                $name = $stat['name'];
                if (!str_starts_with($name, $base . '/')) {
                    throw new RuntimeException('archive');
                }
                $relative = substr($name, strlen($base) + 1);
                if ($relative === '') {
                    continue;
                }
                $path = $to . '/' . rtrim($relative, '/');
                if (str_starts_with($relative, '/') || !preg_match('#^[A-Za-z0-9/._,@~-]+$#D', $relative)
                    || preg_match('#(?:^|/)\.{1,2}(?:/|$)|//#', $relative)) {
                    throw new RuntimeException('archive');
                }

                // Copy every file as regular data. Never restore archive metadata or links.
                if (str_ends_with($relative, '/')) {
                    self::ensureDirectory($path);
                    continue;
                }

                self::ensureDirectory(dirname($path));
                $source = $zip->getStream($name);
                $target = @fopen($path, 'xb');
                if ($source === false || $target === false) {
                    throw new RuntimeException('archive');
                }
                try {
                    if (stream_copy_to_stream($source, $target, $stat['size'] + 1) !== $stat['size']) {
                        throw new RuntimeException('archive');
                    }
                } finally {
                    fclose($target);
                    fclose($source);
                }
                if ($checksums !== null) {
                    if (!is_string($checksums[$relative] ?? null)
                        || !hash_equals($checksums[$relative], (string) hash_file('md5', $path))) {
                        throw new RuntimeException('archive');
                    }
                    unset($checksums[$relative]);
                }
            }
            if (($checksums !== null && $checksums !== []) || !is_file($to . '/index.php')) {
                throw new RuntimeException('archive');
            }
        } finally {
            $zip->close();
        }
    }

    private static function ensureDirectory(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0755, true)) {
            throw new RuntimeException('files');
        }
    }
}
