<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Dateiverwaltung innerhalb des Dokumentenverzeichnisses einer Webseite.
 *
 * resolve() löst jeden Pfad auf und weist alles außerhalb des Wurzelverzeichnisses
 * ab. Gelesen und geschrieben wird danach über SafeFiles: Der Ordner wird
 * betreten und noch einmal geprüft, denn der Code der Webseite könnte ihn
 * zwischen Prüfung und Zugriff gegen eine Verknüpfung tauschen.
 *
 * Gearbeitet wird mit den Rechten des Panel-Benutzers. Gehört ihm das
 * Verzeichnis nicht, kann er nur lesen.
 */
final class FileManager
{
    private readonly string $root;

    public function __construct(string $documentRoot)
    {
        $this->root = SafeFiles::root($documentRoot);
    }

    public static function isEnabled(): bool
    {
        return (bool) App::config('files.enabled', false);
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * Zerlegt einen relativen Pfad in seine Bestandteile und weist alles ab,
     * was aus dem Verzeichnis herausführen könnte.
     *
     * @return list<string>
     */
    public function segments(string $relative): array
    {
        if (str_contains($relative, "\0")) {
            throw new RuntimeException(t('msg.ungueltiger_pfad'));
        }

        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $relative)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            // ".." wird gar nicht erst zugelassen; nach oben führt die Oberfläche
            // über den fertigen Pfad des übergeordneten Verzeichnisses.
            if ($segment === '..') {
                throw new RuntimeException(t('msg.ungueltiger_pfad'));
            }

            $segments[] = $segment;
        }

        return $segments;
    }

    /** Normalisierte Form eines relativen Pfades, wie sie in Links steht. */
    public function normalize(string $relative): string
    {
        return implode('/', $this->segments($relative));
    }

    /**
     * Absoluter Pfad zu einem vorhandenen Eintrag. Wirft, wenn er nicht
     * existiert oder außerhalb des Wurzelverzeichnisses liegt.
     */
    public function resolve(string $relative): string
    {
        $segments = $this->segments($relative);
        $candidate = $this->root . ($segments === [] ? '' : '/' . implode('/', $segments));

        $real = realpath($candidate);
        if ($real === false) {
            throw new RuntimeException('Nicht gefunden: ' . ($segments === [] ? '/' : implode('/', $segments)));
        }

        $this->assertInside($real);

        return $real;
    }

    /**
     * Absoluter Pfad für einen neuen Eintrag. Geprüft wird das übergeordnete
     * Verzeichnis, denn der Eintrag selbst existiert noch nicht.
     */
    public function resolveNew(string $parentRelative, string $name): string
    {
        $this->assertValidName($name);
        $parent = $this->resolve($parentRelative);

        if (!is_dir($parent)) {
            throw new RuntimeException(t('msg.kein_verzeichnis', ['v1' => $parentRelative]));
        }

        $ziel = $parent . '/' . $name;
        $this->assertNotManaged($ziel);

        return $ziel;
    }

    private function assertInside(string $path): void
    {
        if ($path !== $this->root && !str_starts_with($path, $this->root . '/')) {
            throw new RuntimeException(t('msg.dieser_pfad_liegt_ausserhalb_des_dokumente'));
        }
    }

    public function assertValidName(string $name): void
    {
        if ($name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException(t('msg.ungueltiger_name'));
        }

        if (strlen($name) > 255) {
            throw new RuntimeException(t('msg.der_name_ist_zu_lang'));
        }

        // Keine Pfadtrenner und keine Steuerzeichen
        if (preg_match('#[/\\\\]#', $name) === 1 || preg_match('/[\x00-\x1F\x7F]/', $name) === 1) {
            throw new RuntimeException(t('msg.ungueltiger_name'));
        }
    }

    /**
     * Dateien, die Sernuvio im Dokumentenverzeichnis selbst schreibt und der
     * Dateimanager deshalb nicht anfasst.
     *
     * Die `.user.ini` gehört den PHP-Einstellungen der Webseite. Ließe sie
     * sich hier überschreiben, wären die eingestellten Grenzen beim nächsten
     * Aufruf still weg — und beim nächsten Speichern in der Oberfläche die
     * Änderung des Benutzers. Zwei Stellen für dieselbe Datei gehen nicht gut.
     *
     * @return list<string>
     */
    public static function managedNames(): array
    {
        return PhpSettings::isEnabled() ? [PhpSettings::FILE] : [];
    }

    /**
     * Gilt nur unmittelbar im Dokumentenverzeichnis: tiefer liegende Dateien
     * gleichen Namens schreibt Sernuvio nicht und nimmt sie dem Benutzer
     * deshalb auch nicht weg.
     */
    private function assertNotManaged(string $absolute): void
    {
        if (rtrim(dirname($absolute), '/') !== $this->root) {
            return;
        }

        if (in_array(basename($absolute), self::managedNames(), true)) {
            throw new RuntimeException(
                t('msg.diese_datei_verwaltet_sernuvio_ueber_die_p', ['v1' => basename($absolute)])
            );
        }
    }

    /**
     * Inhalt eines Verzeichnisses, Ordner zuerst.
     * @return list<array<string, mixed>>
     */
    public function listDirectory(string $relative): array
    {
        $path = $this->resolve($relative);
        if (!is_dir($path)) {
            throw new RuntimeException(t('msg.kein_verzeichnis_2'));
        }

        $prefix = $this->normalize($relative);
        $limit = (int) App::config('files.max_entries', 2000);
        $entries = [];

        foreach (SafeFiles::at($path, $this->root, static fn (): array => scandir('.') ?: []) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            if (count($entries) >= $limit) {
                break;
            }

            $full = $path . '/' . $name;
            $isLink = is_link($full);
            $target = $isLink ? realpath($full) : $full;
            $outside = $isLink && ($target === false
                || ($target !== $this->root && !str_starts_with($target, $this->root . '/')));

            $entries[] = [
                'name' => $name,
                'path' => $prefix === '' ? $name : $prefix . '/' . $name,
                'is_dir' => is_dir($full),
                'is_link' => $isLink,
                'outside' => $outside,
                // Von Sernuvio verwaltet: die Oberflaeche bietet dafuer kein
                // Bearbeiten, Umbenennen oder Loeschen an.
                'managed' => $path === $this->root
                    && in_array($name, self::managedNames(), true),
                'size' => is_file($full) ? (int) filesize($full) : null,
                'modified' => (int) filemtime($full),
                'writable' => is_writable($full),
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            if ($a['is_dir'] !== $b['is_dir']) {
                return $a['is_dir'] ? -1 : 1;
            }

            return strnatcasecmp((string) $a['name'], (string) $b['name']);
        });

        return $entries;
    }

    /** @return list<array{label: string, path: string}> */
    public function breadcrumb(string $relative): array
    {
        $crumbs = [];
        $built = [];

        foreach ($this->segments($relative) as $segment) {
            $built[] = $segment;
            $crumbs[] = ['label' => $segment, 'path' => implode('/', $built)];
        }

        return $crumbs;
    }

    public function parentOf(string $relative): string
    {
        $segments = $this->segments($relative);
        array_pop($segments);

        return implode('/', $segments);
    }

    /**
     * Eine Datei zum Lesen öffnen, etwa zum Herunterladen.
     *
     * @return array{handle: resource, name: string, size: int}
     */
    public function open(string $relative): array
    {
        $path = $this->resolve($relative);
        $handle = SafeFiles::at(dirname($path), $this->root, static fn () => SafeFiles::open(basename($path)));

        return ['handle' => $handle, 'name' => basename($path), 'size' => (int) (fstat($handle)['size'] ?? 0)];
    }

    public function read(string $relative): string
    {
        $this->assertNotManaged($this->resolve($relative));
        $file = $this->open($relative);
        $limit = (int) App::config('files.max_edit_bytes', 1048576);
        $content = $file['size'] > $limit ? '' : (string) stream_get_contents($file['handle'], $limit + 1);
        fclose($file['handle']);

        // Nullbytes am Anfang deuten auf eine Binärdatei hin
        if ($file['size'] > $limit || strlen($content) > $limit || str_contains(substr($content, 0, 8192), "\0")) {
            throw new RuntimeException(t('msg.diese_datei_laesst_sich_hier_nicht_bearbei'));
        }

        return $content;
    }

    public function write(string $relative, string $content): void
    {
        $path = $this->resolve($relative);
        $this->assertNotManaged($path);
        SafeFiles::at(dirname($path), $this->root, static function () use ($path, $content): void {
            $name = basename($path);
            if (is_writable('./' . $name)) {
                SafeFiles::overwrite($name, $content);

                return;
            }
            // Hochgeladen über SFTP oder als root angelegt: Die Datei gehört jemand anderem, der Ordner ist aber beschreibbar.
            // Dann daneben schreiben und umbenennen. Die Rechte bleiben, dazu darf die Gruppe schreiben.
            $rechte = @fileperms('./' . $name);
            if ($rechte === false || !self::replaceable('.')) {
                throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
            }
            SafeFiles::put($name, $content, ($rechte & 0777) | 0660);
        });
    }

    /** Lässt sich der Inhalt ändern, direkt oder durch Ersetzen? */
    public function canWrite(string $relative): bool
    {
        $path = $this->resolve($relative);

        return !(dirname($path) === $this->root && in_array(basename($path), self::managedNames(), true))
            && is_file($path) && (is_writable($path) || self::replaceable(dirname($path)));
    }

    /** In Ordnern mit Sticky-Bit darf nur der Besitzer einer Datei sie ersetzen. */
    private static function replaceable(string $directory): bool
    {
        return is_writable($directory) && ((int) @fileperms($directory) & 01000) === 0;
    }

    public function createDirectory(string $parentRelative, string $name): void
    {
        $this->inParentOf($this->resolveNew($parentRelative, $name), fn () => SafeFiles::directory($name, $this->root));
    }

    public function createFile(string $parentRelative, string $name, string $content = ''): void
    {
        $this->inParentOf($this->resolveNew($parentRelative, $name), static fn () => SafeFiles::create($name, $content));
    }

    /** Im Ordner eines neuen Eintrags arbeiten, sofern es den Eintrag noch nicht gibt, auch nicht als Verknüpfung ins Leere. */
    private function inParentOf(string $path, callable $fn): void
    {
        SafeFiles::at(dirname($path), $this->root, static function () use ($path, $fn): void {
            if (@lstat('./' . basename($path)) !== false) {
                throw new RuntimeException('Gibt es schon: ' . basename($path));
            }
            $fn();
        });
    }

    public function archive(): SiteArchive
    {
        return new SiteArchive($this, $this->root);
    }

    /** @param array<string, mixed> $upload Ein Eintrag aus $_FILES */
    public function storeUpload(string $parentRelative, array $upload): string
    {
        $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException(t('msg.das_hochladen_ist_fehlgeschlagen_code', ['v1' => $error]));
        }

        $size = (int) ($upload['size'] ?? 0);
        $limit = (int) App::config('files.max_upload_bytes', 33554432);
        if ($size > $limit) {
            throw new RuntimeException(t('msg.die_datei_ist_zu_gross'));
        }

        $temporary = (string) ($upload['tmp_name'] ?? '');
        if ($temporary === '' || !is_uploaded_file($temporary)) {
            throw new RuntimeException(t('msg.keine_hochgeladene_datei'));
        }

        // Nur den Dateinamen übernehmen, nie einen mitgeschickten Pfad
        $name = basename(str_replace('\\', '/', (string) ($upload['name'] ?? '')));
        $this->assertValidName($name);

        $target = $this->resolveNew($parentRelative, $name);
        $quelle = fopen($temporary, 'rb');
        if ($quelle === false) {
            throw new RuntimeException(t('msg.speichern_nicht_moeglich_fehlen_die_rechte'));
        }
        try {
            // Legt die Datei daneben ab und benennt sie um; Gruppe und Rechte setzt es für den Webserver
            SafeFiles::at(dirname($target), $this->root, static fn () => SafeFiles::put($name, $quelle));
        } finally {
            fclose($quelle);
        }

        return $name;
    }

    public function rename(string $relative, string $newName): void
    {
        $this->assertValidName($newName);
        [$parent, $name] = $this->entry($relative, 'msg.das_dokumentenverzeichnis_selbst_laesst_si');
        $this->assertNotManaged($parent . '/' . $newName);

        SafeFiles::at($parent, $this->root, static function () use ($name, $newName): void {
            if (@lstat('./' . $newName) !== false) {
                throw new RuntimeException('Gibt es schon: ' . $newName);
            }
            if (!@rename('./' . $name, './' . $newName)) {
                throw new RuntimeException(t('msg.umbenennen_nicht_moeglich_fehlen_die_recht'));
            }
        });
    }

    public function delete(string $relative): void
    {
        [$parent, $name] = $this->entry($relative, 'msg.das_dokumentenverzeichnis_selbst_laesst_si_2');
        $ok = SafeFiles::at($parent, $this->root, fn (): bool => SafeFiles::delete($name, $this->root));
        if (!$ok) {
            throw new RuntimeException(t('msg.loeschen_nicht_moeglich_ist_das_verzeichni'));
        }
    }

    /**
     * Ordner und Name eines vorhandenen Eintrags. Aufgelöst wird nur der Ordner: Beim Umbenennen und Löschen ist eine
     * Verknüpfung selbst gemeint, nicht die Datei dahinter.
     *
     * @return array{0: string, 1: string}
     */
    private function entry(string $relative, string $rootMessage): array
    {
        $segments = $this->segments($relative);
        $name = array_pop($segments);
        if ($name === null) {
            throw new RuntimeException(t($rootMessage));
        }
        $parent = $this->resolve(implode('/', $segments));
        if (@lstat($parent . '/' . $name) === false) {
            throw new RuntimeException('Nicht gefunden: ' . $relative);
        }
        $this->assertNotManaged($parent . '/' . $name);

        return [$parent, $name];
    }
}
