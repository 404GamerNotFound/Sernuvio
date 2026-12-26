<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use ZipArchive;

/** Plugins auf den Server bringen und entfernen. Läuft als root aus bin/plugin.php, ohne Datenbank. */
final class PluginInstaller
{
    private const MAX_FILES = 5000;
    private const MAX_BYTES = 100 * 1024 * 1024;

    /**
     * Aus einem Ordner oder einer ZIP-Datei einspielen, auch über eine vorhandene Fassung.
     *
     * @return array<string, mixed> plugin.json
     */
    public static function install(string $source, string $target): array
    {
        if (!is_dir($target) && !mkdir($target, 0755, true)) {
            throw new RuntimeException('Cannot create ' . $target);
        }
        $neu = $target . '/.neu-' . bin2hex(random_bytes(4));
        mkdir($neu, 0755);
        try {
            is_dir($source) ? self::copyTree(rtrim($source, '/'), $neu) : self::unzip($source, $neu);
            // Viele ZIP-Dateien enthalten genau einen Ordner, darin das Plugin
            $inhalt = array_values(array_diff(scandir($neu) ?: [], ['.', '..', '__MACOSX']));
            $wurzel = !is_file($neu . '/plugin.json') && count($inhalt) === 1 ? $neu . '/' . $inhalt[0] : $neu;
            $m = Plugins::manifest($wurzel) ?? throw new RuntimeException('plugin.json is missing');
            if ($m['error'] !== '') {
                throw new RuntimeException($m['error']);
            }
            if (($fehler = self::lint($wurzel)) !== '') {
                throw new RuntimeException($fehler);
            }
            $ziel = $target . '/' . $m['key'];
            $alt = $target . '/.alt-' . bin2hex(random_bytes(4));
            if (is_file($ziel . '/.off')) {
                touch($wurzel . '/.off');
            }
            chmod($wurzel, 0755);
            $gab = is_dir($ziel);
            if (($gab && !rename($ziel, $alt)) || !rename($wurzel, $ziel)) {
                if ($gab && !is_dir($ziel)) {
                    @rename($alt, $ziel);
                }
                throw new RuntimeException('Cannot write ' . $ziel);
            }
            self::remove($alt);

            return ['dir' => $ziel] + $m;
        } finally {
            self::remove($neu);
        }
    }

    /** Alle PHP-Dateien auf Schreibfehler prüfen. Ausgeführt wird dabei nichts. */
    public static function lint(string $dir): string
    {
        foreach (self::files($dir) as $datei) {
            if (str_ends_with($datei, '.php')) {
                $aus = [];
                exec(escapeshellarg(App::phpCli()) . ' -n -d display_errors=1 -l ' . escapeshellarg($datei) . ' 2>&1', $aus, $code);
                if ($code !== 0) {
                    return str_replace($dir . '/', '', trim(implode(' ', $aus)));
                }
            }
        }

        return '';
    }

    public static function remove(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            return;
        }
        $baum = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($baum as $e) {
            $e->isDir() && !$e->isLink() ? rmdir($e->getPathname()) : unlink($e->getPathname());
        }
        rmdir($dir);
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $aus = [];
        $menge = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $e) {
            if ($e->isLink()) {
                throw new RuntimeException('Symbolic links are not allowed: ' . $e->getFilename());
            }
            $aus[] = $e->getPathname();
            if (count($aus) > self::MAX_FILES || ($menge += $e->getSize()) > self::MAX_BYTES) {
                throw new RuntimeException('Too large');
            }
        }

        return $aus;
    }

    private static function copyTree(string $von, string $nach): void
    {
        foreach (self::files($von) as $datei) {
            $relativ = substr($datei, strlen($von) + 1);
            if (preg_match('#(^|/)\.#', $relativ) !== 1) {
                self::write($nach, $relativ, (string) file_get_contents($datei));
            }
        }
    }

    private static function unzip(string $archiv, string $nach): void
    {
        $zip = new ZipArchive();
        if (!is_file($archiv) || $zip->open($archiv, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new RuntimeException('Not a ZIP file: ' . $archiv);
        }
        $menge = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            if ($s === false || $i >= self::MAX_FILES || ($menge += $s['size']) > self::MAX_BYTES) {
                throw new RuntimeException('Too large');
            }
            if (str_ends_with($s['name'], '/') || str_starts_with($s['name'], '__MACOSX/')) {
                continue;
            }
            // Nur der Inhalt zählt: Verknüpfungen und Rechte aus dem Archiv werden nicht übernommen
            $inhalt = $zip->getFromIndex($i);
            if ($inhalt === false || strlen($inhalt) !== $s['size']) {
                throw new RuntimeException('Damaged ZIP file');
            }
            self::write($nach, $s['name'], $inhalt);
        }
        $zip->close();
    }

    private static function write(string $basis, string $relativ, string $inhalt): void
    {
        if (preg_match('#^[A-Za-z0-9_@+][A-Za-z0-9_@+ .-]*(/[A-Za-z0-9_@+][A-Za-z0-9_@+ .-]*)*$#D', $relativ) !== 1) {
            throw new RuntimeException('File name not allowed: ' . $relativ);
        }
        for ($ordner = $basis, $teile = explode('/', dirname($relativ)); $teile !== [] && $teile !== ['.'];) {
            $ordner .= '/' . array_shift($teile);
            if (!is_dir($ordner) && (!mkdir($ordner) || !chmod($ordner, 0755))) {
                throw new RuntimeException('Cannot create ' . $ordner);
            }
        }
        if (file_put_contents($basis . '/' . $relativ, $inhalt) === false || !chmod($basis . '/' . $relativ, 0644)) {
            throw new RuntimeException('Cannot write ' . $relativ);
        }
    }
}
