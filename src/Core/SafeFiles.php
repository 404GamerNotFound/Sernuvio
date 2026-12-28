<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Dateien in Ordnern, die der Code einer Webseite verändern kann.
 *
 * Das Panel hat dort mehr Rechte als die Webseite. Einen Pfad zu prüfen und ihn danach noch einmal über seinen Namen zu
 * öffnen genügt deshalb nicht: Dazwischen lässt sich jeder Ordner gegen eine Verknüpfung tauschen, etwa auf die Datenbank
 * des Panels. Hier wird der Ordner erst betreten und dann gefragt, wo man wirklich steht (getcwd). Alles Weitere geschieht
 * relativ dazu, ein Tausch weiter oben ändert daran nichts mehr. Eine geöffnete Datei wird mit dem Eintrag im Ordner
 * verglichen (Gerät und Inode), bevor gelesen oder geschrieben wird.
 *
 * Alle Methoden ohne $root arbeiten im gerade betretenen Ordner und nehmen nur einen Namen, nie einen Pfad.
 */
final class SafeFiles
{
    /** Orte, an die eine Verknüpfung im Pfad einer Webseite nie führen darf. */
    private const FORBIDDEN = ['/etc', '/root', '/proc', '/sys', '/dev', '/run', '/boot', '/usr', '/var/lib', '/var/log', '/var/backups', '/var/spool'];

    /**
     * Das wirkliche Verzeichnis hinter dem Wurzelpfad einer Webseite.
     *
     * Der Pfad darf eine Verknüpfung sein (…/current auf ein Release). Er darf aber nie in das Panel führen und als
     * Verknüpfung auch nicht in das System: Wer den Ordner der Webseite tauschen kann, tauschte sonst die Wurzel selbst.
     */
    public static function root(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_gibt_es_nicht', ['v1' => $path]));
        }
        $real = rtrim($real, '/');

        $verboten = [realpath(App::root()), realpath('/etc/sernuvio')];
        foreach (['backups.dir', 'git.run_dir', 'backups.run_dir'] as $key) {
            $ordner = (string) App::config($key, '');
            $verboten[] = $ordner === '' ? false : realpath($ordner);
        }
        foreach ($verboten as $ort) {
            if ($ort !== false && (self::inside($real, $ort) || self::inside($ort, $real === '' ? '/' : $real))) {
                throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
            }
        }
        if ($real !== rtrim($path, '/')) {
            foreach (self::FORBIDDEN as $ort) {
                if (self::inside($real, $ort)) {
                    throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
                }
            }
        }

        return $real;
    }

    public static function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    /**
     * Einen Ordner betreten, nachsehen, wo er wirklich liegt, und dort etwas tun. $root ist ein aufgelöster Pfad (root()).
     *
     * @template T
     * @param callable(string): T $fn bekommt den wirklichen Pfad des Ordners
     * @return T
     */
    public static function at(string $dir, string $root, callable $fn): mixed
    {
        $vorher = getcwd();
        if (!@chdir($dir)) {
            throw new RuntimeException(t('msg.kein_verzeichnis_2'));
        }
        try {
            $hier = getcwd();
            if ($hier === false || !self::inside($hier, $root)) {
                throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
            }
            clearstatcache(true);

            return $fn($hier);
        } finally {
            $zurueck = $vorher === false ? '/' : $vorher;
            // Auch der Rückweg geht über einen Namen. Führt er woanders hin, darf der Aufrufer nicht weiterarbeiten
            if (!@chdir($zurueck) || getcwd() !== $zurueck) {
                @chdir('/');
                throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
            }
            clearstatcache(true);
        }
    }

    /**
     * Einen Ordner unterhalb von $root Ebene für Ebene betreten, fehlende auf Wunsch anlegen.
     *
     * @template T
     * @param callable(string): T $fn
     * @return T
     */
    public static function enter(string $root, string $relative, callable $fn, bool $create = false): mixed
    {
        $teile = array_values(array_filter(explode('/', $relative), static fn (string $t): bool => $t !== '' && $t !== '.'));
        if (in_array('..', $teile, true)) {
            throw new RuntimeException(t('msg.ungueltiger_pfad'));
        }
        $weiter = static function (int $i) use (&$weiter, $teile, $root, $fn, $create): mixed {
            if ($i === count($teile)) {
                return $fn((string) getcwd());
            }
            if ($create && @lstat('./' . $teile[$i]) === false) {
                self::directory($teile[$i], $root);
            }

            return self::at('./' . $teile[$i], $root, static fn (): mixed => $weiter($i + 1));
        };

        return self::at($root, $root, static fn (): mixed => $weiter(0));
    }

    /**
     * Ein Ordner des Panels neben dem Dokumentenverzeichnis (errors, auth): lesbar für den Webserver, schreiben darf nur das Panel.
     *
     * @template T
     * @param callable(string): T $fn
     * @return T
     */
    public static function siteFolder(string $domain, string $folder, callable $fn): mixed
    {
        $ordner = GitManager::websiteDir($domain);
        if (!is_dir(dirname($ordner)) && !@mkdir(dirname($ordner), 0755, true)) {
            throw new RuntimeException(t('msg.verzeichnis_konnte_nicht_angelegt_werden', ['v1' => dirname($ordner)]));
        }
        $basis = self::root(dirname($ordner));

        return self::enter($basis, basename($ordner) . '/' . $folder, static function (string $hier) use ($basis, $domain, $folder, $fn): mixed {
            if ($hier !== $basis . '/' . $domain . '/' . $folder) {
                throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
            }
            if (Hosting::webGroup() !== '') {
                @chgrp('.', Hosting::webGroup());
            }
            @chmod('.', 02750);

            return $fn($hier);
        }, true);
    }

    // --- Im betretenen Ordner ------------------------------------------------

    /** Eine vorhandene, gewöhnliche Datei öffnen. Verknüpfungen werden abgewiesen. @return resource */
    public static function open(string $name, string $mode = 'rb')
    {
        self::name($name);
        clearstatcache(true);
        $stat = @lstat('./' . $name);
        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            throw new RuntimeException(t('msg.keine_datei'));
        }
        $handle = @fopen('./' . $name, $mode);
        if ($handle === false) {
            throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
        }

        return self::verified($handle, $name);
    }

    /** Dasselbe für einen vollständigen Pfad, etwa ein Protokoll. @return resource */
    public static function openPath(string $path, string $mode = 'rb')
    {
        $ordner = self::root(dirname($path));

        return self::at($ordner, $ordner, static fn () => self::open(basename($path), $mode));
    }

    /** Ist die geöffnete Datei wirklich der Eintrag in diesem Ordner? @param resource $handle @return resource */
    private static function verified($handle, string $name)
    {
        clearstatcache(true);
        $offen = fstat($handle);
        $eintrag = @lstat('./' . $name);
        if ($offen === false || $eintrag === false || ($eintrag['mode'] & 0170000) !== 0100000
            || $offen['dev'] !== $eintrag['dev'] || $offen['ino'] !== $eintrag['ino']) {
            fclose($handle);
            throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
        }

        return $handle;
    }

    /** Inhalt einer vorhandenen Datei ersetzen. Besitzer und Rechte bleiben. */
    public static function overwrite(string $name, string $content): void
    {
        $handle = self::open($name, 'r+b');
        try {
            if (!flock($handle, LOCK_EX) || !ftruncate($handle, 0) || fwrite($handle, $content) !== strlen($content) || !fflush($handle)) {
                throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
            }
        } finally {
            fclose($handle);
        }
    }

    /** Eine neue Datei anlegen, die es noch nicht gibt. */
    public static function create(string $name, string $content = ''): void
    {
        self::name($name);
        $handle = @fopen('./' . $name, 'xb');
        if ($handle === false) {
            throw new RuntimeException(t('msg.anlegen_nicht_moeglich_fehlen_die_rechte'));
        }
        $handle = self::verified($handle, $name);
        $ok = fwrite($handle, $content) === strlen($content);
        fclose($handle);
        if (!$ok) {
            @unlink('./' . $name);
            throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
        }
        Hosting::share('./' . $name);
    }

    /**
     * Eine Datei anlegen oder ersetzen: erst daneben schreiben, dann umbenennen. Eine Verknüpfung gleichen Namens wird
     * dabei ersetzt, nicht verfolgt.
     *
     * @param string|resource $content
     * @param ?int $size so groß muss der Inhalt sein; gelesen wird höchstens ein Byte mehr
     */
    public static function put(string $name, mixed $content, ?int $mode = null, ?int $size = null): void
    {
        self::name($name);
        $neben = '.sernuvio-' . bin2hex(random_bytes(8));
        $handle = @fopen('./' . $neben, 'xb');
        if ($handle === false) {
            throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
        }
        $handle = self::verified($handle, $neben);
        try {
            $kopiert = is_resource($content) ? stream_copy_to_stream($content, $handle, $size === null ? null : $size + 1) : 0;
            $ok = is_resource($content) ? $kopiert !== false && ($size === null || $kopiert === $size)
                : fwrite($handle, (string) $content) === strlen((string) $content);
            $ok = fclose($handle) && $ok;
            if (!$ok || is_link('./' . $neben)) {
                throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
            }
            if ($mode === null) {
                Hosting::share('./' . $neben);
            } else {
                if (Hosting::webGroup() !== '' && !SiteIsolation::isPath('./' . $neben)) {
                    @chgrp('./' . $neben, Hosting::webGroup());
                }
                @chmod('./' . $neben, $mode);
            }
            if (!@rename('./' . $neben, './' . $name)) {
                throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
            }
        } finally {
            @unlink('./' . $neben);
        }
    }

    public static function directory(string $name, string $root): void
    {
        self::name($name);
        if (!@mkdir('./' . $name, Hosting::dirMode())) {
            throw new RuntimeException(t('msg.anlegen_nicht_moeglich_fehlen_die_rechte'));
        }
        // Von innen: Ein Tausch gegen eine Verknüpfung änderte sonst die Rechte eines fremden Ordners
        self::at('./' . $name, $root, static function (): void {
            Hosting::share('.');
        });
    }

    /** Eintrag entfernen, Ordner samt Inhalt. Verknüpfungen werden gelöscht, nicht verfolgt. */
    public static function delete(string $name, string $root): bool
    {
        self::name($name);
        clearstatcache(true);
        $stat = @lstat('./' . $name);
        if ($stat === false) {
            return true;
        }
        if (($stat['mode'] & 0170000) !== 0040000) {
            return @unlink('./' . $name);
        }
        $ok = self::at('./' . $name, $root, static fn (): bool => self::clear($root));

        return @rmdir('./' . $name) && $ok;
    }

    /** Den betretenen Ordner leeren. */
    public static function clear(string $root): bool
    {
        $ok = true;
        foreach (@scandir('.') ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $ok = self::delete($name, $root) && $ok;
            }
        }

        return $ok;
    }

    /** Einen Baum aus einem Ordner des Panels in den betretenen Ordner legen; liefert die Zahl der Einträge. */
    public static function copyHere(string $source, string $root): int
    {
        $anzahl = 0;
        foreach (scandir($source) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $von = $source . '/' . $name;
            clearstatcache(true);
            $da = @lstat('./' . $name);
            $ordner = $da !== false && ($da['mode'] & 0170000) === 0040000;

            if (is_link($von)) {
                if ($da !== false && !$ordner) {
                    @unlink('./' . $name);
                }
                $anzahl += @symlink((string) readlink($von), './' . $name) ? 1 : 0;
            } elseif (is_dir($von)) {
                if ($da !== false && !$ordner) {
                    @unlink('./' . $name);
                }
                if (!$ordner) {
                    self::directory($name, $root);
                }
                $rechte = (int) (fileperms($von) & 0777);
                $anzahl += self::at('./' . $name, $root, static function () use ($von, $root, $rechte): int {
                    @chmod('.', $rechte);

                    return self::copyHere($von, $root);
                });
            } else {
                $quelle = @fopen($von, 'rb');
                if ($quelle === false) {
                    continue;
                }
                try {
                    self::put($name, $quelle, (int) (fileperms($von) & 0777));
                    $anzahl++;
                } catch (RuntimeException $fehler) {
                    error_log('Sernuvio: ' . $name . ' nicht eingespielt: ' . $fehler->getMessage());
                } finally {
                    fclose($quelle);
                }
            }
        }

        return $anzahl;
    }

    private static function name(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..' || str_contains($name, '/') || str_contains($name, "\0")) {
            throw new RuntimeException(t('msg.ungueltiger_name'));
        }
    }
}
