<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Hochladen der ISO-Datei von Windows Server. Microsoft erlaubt niemandem, sie weiterzugeben; deshalb bringt sie der
 * Betreiber selbst mit. Die Datei kommt in Stücken: So gelten die Grenzen von PHP und Webserver nicht für das Ganze,
 * und ein abgerissener Upload geht an derselben Stelle weiter. Danach übernimmt sie der root-Helfer.
 */
final class VmWindows
{
    public const CHUNK = 16777216;
    public const MIN_BYTES = 1000000000;
    public const MAX_BYTES = 21474836480;
    private const KEEP_HOURS = 48;

    private static function folder(): string
    {
        $ordner = App::root() . '/storage/vm-iso';
        if (!is_dir($ordner) && !@mkdir($ordner, 0700, true) && !is_dir($ordner)) {
            throw new RuntimeException(t('vms.error.write'));
        }

        return $ordner;
    }

    /**
     * Beginnt einen Upload oder setzt ihn fort. Dieselbe Datei erkennt es an Name und Größe.
     *
     * @return array{id: string, offset: int, chunk: int}
     */
    public static function start(string $name, int $size): array
    {
        if (preg_match('/\.iso$/Di', $name) !== 1) {
            throw new RuntimeException(t('vms.windows_not_iso'));
        }
        if ($size < self::MIN_BYTES || $size > self::MAX_BYTES) {
            throw new RuntimeException(t('vms.windows_size'));
        }
        self::prune();
        $id = substr(hash('sha256', $name . "\0" . $size), 0, 16);
        $datei = self::folder() . '/' . $id . '.part';
        $da = is_file($datei) ? (int) filesize($datei) : 0;
        // Neben der Datei selbst braucht das Vorbereiten noch etwa 4 GB
        if ((float) disk_free_space(self::folder()) < $size - $da + 4 * 1024 ** 3) {
            throw new RuntimeException(t('vms.windows_no_space', ['size' => bytes_text($size - $da + 4 * 1024 ** 3)]));
        }
        if (!is_file($datei) && @file_put_contents($datei, '') === false) {
            throw new RuntimeException(t('vms.error.write'));
        }

        return ['id' => $id, 'offset' => $da, 'chunk' => self::CHUNK];
    }

    /**
     * Hängt ein Stück an. Passt die Stelle nicht, etwa nach einer verlorenen Antwort, sagt die Rückgabe, wo es weitergeht.
     *
     * @return int neue Länge
     */
    public static function append(string $id, int $offset, string $source): int
    {
        $ziel = @fopen(self::part($id), 'r+b');
        if ($ziel === false || !flock($ziel, LOCK_EX)) {
            throw new RuntimeException(t('vms.windows_upload_failed'));
        }
        $da = (int) fstat($ziel)['size'];
        if ($offset !== $da) {
            return $da;
        }
        $quelle = @fopen($source, 'rb');
        if ($quelle === false || $da + (int) filesize($source) > self::MAX_BYTES) {
            throw new RuntimeException(t('vms.windows_upload_failed'));
        }
        fseek($ziel, $da);
        $neu = stream_copy_to_stream($quelle, $ziel);
        if ($neu !== (int) filesize($source) || !fflush($ziel)) {
            ftruncate($ziel, $da);
            throw new RuntimeException(t('vms.error.write'));
        }

        return $da + $neu;
    }

    /** Vollständig: dem Helfer übergeben. */
    public static function finish(string $id, int $size): void
    {
        $teil = self::part($id);
        clearstatcache(true, $teil);
        if ((int) filesize($teil) !== $size) {
            throw new RuntimeException(t('vms.windows_upload_failed'));
        }
        $fertig = self::folder() . '/' . $id . '.iso';
        if (!rename($teil, $fertig)) {
            throw new RuntimeException(t('vms.error.write'));
        }
        try {
            VmManager::importWindows($id);
        } catch (RuntimeException $e) {
            // Sonst müsste man 5 GB noch einmal hochladen
            if (is_file($fertig)) {
                rename($fertig, $teil);
            }
            throw $e;
        }
        AuditLog::record('vm_windows_upload', bytes_text($size));
    }

    /** Liegengebliebene Uploads belegen sonst für immer mehrere GB. */
    public static function prune(): void
    {
        foreach (glob(App::root() . '/storage/vm-iso/*.{part,iso}', GLOB_BRACE) ?: [] as $datei) {
            if (time() - (int) filemtime($datei) > self::KEEP_HOURS * 3600) {
                @unlink($datei);
            }
        }
    }

    private static function part(string $id): string
    {
        $datei = self::folder() . '/' . $id . '.part';
        if (preg_match('/^[0-9a-f]{16}$/D', $id) !== 1 || !is_file($datei) || is_link($datei)) {
            throw new RuntimeException(t('vms.windows_upload_failed'));
        }

        return $datei;
    }
}
