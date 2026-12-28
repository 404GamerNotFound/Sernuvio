<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use ZipArchive;

/**
 * ZIP-Archive im Dateimanager: im Ordner der Webseite entpacken und Ordner als ZIP herunterladen.
 *
 * Archive stammen von Fremden. Deshalb zählt nur, was nachgemessen ist: Kein Eintrag verlässt den Zielordner,
 * Verknüpfungen werden ausgelassen, und jede Datei darf genau so groß werden, wie das Archiv vorher angibt. Geschrieben
 * wird erst, wenn alles geprüft ist; ein abgelehntes Archiv hinterlässt nichts.
 */
final class SiteArchive
{
    public const MAX_ENTRIES = 50000;
    public const MAX_BYTES = 2147483648;

    /** @param string $root aufgelöster Wurzelordner (SafeFiles::root) */
    public function __construct(private readonly FileManager $files, private readonly string $root)
    {
    }

    public static function canExtract(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /**
     * Was ein Entpacken täte, ohne etwas zu schreiben.
     *
     * @return array{files: int, bytes: int, growth: int, existing: int, skipped: int}
     */
    public function inspect(string $archive): array
    {
        return $this->withArchive($archive, function (ZipArchive $zip, string $target): array {
            $plan = $this->plan($zip, $target);
            unset($plan['entries'], $plan['folders']);

            return $plan;
        });
    }

    /** In den Ordner entpacken, in dem das Archiv liegt. @return array{files: int, skipped: int} */
    public function extract(string $archive, bool $replace): array
    {
        return $this->withArchive($archive, function (ZipArchive $zip, string $target) use ($replace): array {
            $plan = $this->plan($zip, $target);
            if ($plan['existing'] > 0 && !$replace) {
                throw new RuntimeException(t('zip.exists', ['count' => $plan['existing']]));
            }
            $free = @disk_free_space($this->root);
            if ($free !== false && $plan['growth'] > $free * 0.95) {
                throw new RuntimeException(t('zip.no_space'));
            }
            @set_time_limit(600);
            foreach ($plan['folders'] as $folder) {
                SafeFiles::enter($this->root, $folder, static fn () => null, true);
            }
            foreach ($plan['entries'] as [$index, $folder, $name, $size]) {
                $source = $zip->getStreamIndex($index);
                if ($source === false) {
                    throw new RuntimeException(t('zip.broken'));
                }
                try {
                    SafeFiles::enter($this->root, $folder, static fn () => SafeFiles::put($name, $source, null, $size), true);
                } finally {
                    fclose($source);
                }
            }

            return ['files' => $plan['files'], 'skipped' => $plan['skipped']];
        });
    }

    /**
     * Eine Datei oder einen Ordner als ZIP. Das Archiv entsteht im Panel, nicht in der Webseite: Dort könnte es jeder
     * herunterladen, samt Konfiguration und Kennwörtern.
     *
     * @return array{handle: resource, name: string, size: int}
     */
    public function pack(string $relative): array
    {
        $path = $this->files->resolve($relative);
        $temporary = self::temporary();
        $target = fopen($temporary, 'w+b');
        // Ohne Namen: verschwindet von selbst, auch wenn der Browser abbricht
        unlink($temporary);
        if ($target === false) {
            throw new RuntimeException(t('zip.write_failed'));
        }
        @set_time_limit(600);
        $zip = new ZipWriter($target);
        $name = basename($path);
        if (is_dir($path)) {
            SafeFiles::at($path, $this->root, fn () => $this->add($zip, $relative === '' ? '' : $name . '/'));
        } else {
            $file = $this->files->open($relative);
            $zip->file($file['name'], $file['handle'], (int) (fstat($file['handle'])['mtime'] ?? time()));
            fclose($file['handle']);
        }
        $zip->finish();
        $size = (int) (fstat($target)['size'] ?? 0);
        rewind($target);

        return ['handle' => $target, 'name' => ($relative === '' ? 'webseite' : $name) . '.zip', 'size' => $size];
    }

    /** Den betretenen Ordner samt Unterordnern aufnehmen. Verknüpfungen bleiben draußen. */
    private function add(ZipWriter $zip, string $prefix): void
    {
        $names = array_values(array_diff(@scandir('.') ?: [], ['.', '..']));
        if ($prefix !== '') {
            $zip->directory($prefix, (int) (@filemtime('.') ?: time()));
        }
        foreach ($names as $name) {
            clearstatcache(true);
            $stat = @lstat('./' . $name);
            $type = $stat === false ? 0 : $stat['mode'] & 0170000;
            if ($type === 0040000) {
                SafeFiles::at('./' . $name, $this->root, fn () => $this->add($zip, $prefix . $name . '/'));
            } elseif ($type === 0100000) {
                $handle = SafeFiles::open($name);
                try {
                    $zip->file($prefix . $name, $handle, (int) $stat['mtime']);
                } finally {
                    fclose($handle);
                }
            }
        }
    }

    /**
     * @template T
     * @param callable(ZipArchive, string): T $fn bekommt das Archiv und seinen Ordner, relativ zur Wurzel
     * @return T
     */
    private function withArchive(string $relative, callable $fn): mixed
    {
        if (!self::canExtract()) {
            throw new RuntimeException(t('zip.unavailable'));
        }
        $file = $this->files->open($relative);
        // Eine eigene Kopie: Das Original könnte die Webseite zwischen Prüfen und Entpacken austauschen
        $copy = self::temporary();
        $target = fopen($copy, 'wb');
        $zip = new ZipArchive();
        try {
            if ($target === false || stream_copy_to_stream($file['handle'], $target) !== $file['size'] || !fclose($target)) {
                throw new RuntimeException(t('zip.write_failed'));
            }
            if ($file['size'] === 0 || $zip->open($copy, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException(t('zip.not_a_zip'));
            }
            try {
                return $fn($zip, $this->files->parentOf($relative));
            } finally {
                $zip->close();
            }
        } finally {
            fclose($file['handle']);
            @unlink($copy);
        }
    }

    /** Eine leere Datei im Panel. Nicht in /tmp: Das liegt oft im Arbeitsspeicher und wäre schnell voll. */
    private static function temporary(): string
    {
        $dir = App::root() . '/storage/tmp';
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(t('zip.write_failed'));
        }
        $file = tempnam($dir, 'zip-');
        if ($file === false) {
            throw new RuntimeException(t('zip.write_failed'));
        }

        return $file;
    }

    /** @return array{files: int, bytes: int, growth: int, existing: int, skipped: int, folders: list<string>, entries: list<array{int, string, string, int}>} */
    private function plan(ZipArchive $zip, string $target): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException(t('zip.too_many', ['count' => self::MAX_ENTRIES]));
        }
        $aus = ['files' => 0, 'bytes' => 0, 'growth' => 0, 'existing' => 0, 'skipped' => 0, 'folders' => [], 'entries' => []];
        $dateien = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw new RuntimeException(t('zip.broken'));
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            // Beilagen von macOS, die auf einem Server niemand braucht
            if (str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                continue;
            }
            if (($stat['encryption_method'] ?? 0) !== 0) {
                throw new RuntimeException(t('zip.encrypted'));
            }
            $teile = $this->files->segments($name);
            if ($teile === []) {
                continue;
            }
            foreach ($teile as $teil) {
                $this->files->assertValidName($teil);
            }
            $system = $attribute = 0;
            $zip->getExternalAttributesIndex($i, $system, $attribute);
            if ($system === ZipArchive::OPSYS_UNIX && (($attribute >> 16) & 0170000) === 0120000) {
                $aus['skipped']++;
                continue;
            }
            $voll = ltrim($target . '/' . implode('/', $teile), '/');
            if (str_ends_with($name, '/')) {
                $aus['folders'][$voll] = $voll;
                continue;
            }
            // Diese Datei im Wurzelordner schreibt das Panel selbst
            if (in_array($voll, FileManager::managedNames(), true)) {
                $aus['skipped']++;
                continue;
            }
            $datei = (string) array_pop($teile);
            $da = @lstat($this->root . '/' . $voll);
            if ($da !== false) {
                if (($da['mode'] & 0170000) === 0040000) {
                    throw new RuntimeException(t('zip.folder_in_the_way', ['name' => $voll]));
                }
                $aus['existing']++;
            }
            $groesse = (int) $stat['size'];
            $aus['files']++;
            $aus['bytes'] += $groesse;
            $aus['growth'] += max(0, $groesse - (int) ($da['size'] ?? 0));
            if ($groesse < 0 || $aus['bytes'] > self::MAX_BYTES) {
                throw new RuntimeException(t('zip.too_large', ['size' => bytes_text(self::MAX_BYTES)]));
            }
            $dateien[$voll] = [$i, ltrim($target . '/' . implode('/', $teile), '/'), $datei, $groesse];
        }
        foreach ($dateien as [, $ordner]) {
            // Ein Name kann nicht zugleich Datei und Ordner sein
            for ($o = $ordner; $o !== '' && $o !== '.'; $o = dirname($o)) {
                $da = @lstat($this->root . '/' . $o);
                if (isset($dateien[$o]) || ($da !== false && ($da['mode'] & 0170000) === 0100000)) {
                    throw new RuntimeException(t('zip.folder_in_the_way', ['name' => $o]));
                }
            }
        }
        if ($aus['files'] === 0 && $aus['folders'] === []) {
            throw new RuntimeException(t('zip.empty'));
        }
        $aus['folders'] = array_values($aus['folders']);
        $aus['entries'] = array_values($dateien);

        return $aus;
    }
}
