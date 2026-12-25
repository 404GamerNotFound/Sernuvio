<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Dateiverwaltung innerhalb des Dokumentenverzeichnisses einer Webseite.
 *
 * Die gesamte Sicherheit hängt an resolve(): jeder Pfad wird über realpath()
 * aufgelöst und muss danach innerhalb des Wurzelverzeichnisses liegen. Damit
 * sind sowohl "../" als auch Symlinks, die nach außen zeigen, abgedeckt.
 *
 * Gearbeitet wird mit den Rechten des Webserver-Benutzers. Gehört ihm das
 * Verzeichnis nicht, kann er nur lesen.
 */
final class FileManager
{
    private readonly string $root;

    public function __construct(string $documentRoot)
    {
        $real = realpath($documentRoot);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_gibt_es_nicht', ['v1' => $documentRoot]));
        }

        $this->root = rtrim($real, '/');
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

        foreach (scandir($path) ?: [] as $name) {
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

    public function isEditable(string $absolute): bool
    {
        if (!is_file($absolute)) {
            return false;
        }

        if (filesize($absolute) > (int) App::config('files.max_edit_bytes', 1048576)) {
            return false;
        }

        $sample = (string) file_get_contents($absolute, false, null, 0, 8192);

        // Nullbytes deuten auf eine Binärdatei hin
        return !str_contains($sample, "\0");
    }

    public function read(string $relative): string
    {
        $path = $this->resolve($relative);
        $this->assertNotManaged($path);

        if (!$this->isEditable($path)) {
            throw new RuntimeException(t('msg.diese_datei_laesst_sich_hier_nicht_bearbei'));
        }

        return (string) file_get_contents($path);
    }

    public function write(string $relative, string $content): void
    {
        $path = $this->resolve($relative);
        $this->assertNotManaged($path);

        if (!is_file($path)) {
            throw new RuntimeException(t('msg.keine_datei'));
        }

        if (file_put_contents($path, $content, LOCK_EX) === false) {
            throw new RuntimeException(t('msg.schreiben_nicht_moeglich_fehlen_die_rechte'));
        }
    }

    public function createDirectory(string $parentRelative, string $name): void
    {
        $path = $this->resolveNew($parentRelative, $name);
        if (file_exists($path)) {
            throw new RuntimeException('Gibt es schon: ' . $name);
        }

        if (!mkdir($path, Hosting::dirMode())) {
            throw new RuntimeException(t('msg.anlegen_nicht_moeglich_fehlen_die_rechte'));
        }

        Hosting::share($path);
    }

    public function createFile(string $parentRelative, string $name): void
    {
        $path = $this->resolveNew($parentRelative, $name);
        if (file_exists($path)) {
            throw new RuntimeException('Gibt es schon: ' . $name);
        }

        if (file_put_contents($path, '') === false) {
            throw new RuntimeException(t('msg.anlegen_nicht_moeglich_fehlen_die_rechte'));
        }

        Hosting::share($path);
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
        if (!move_uploaded_file($temporary, $target)) {
            throw new RuntimeException(t('msg.speichern_nicht_moeglich_fehlen_die_rechte'));
        }

        // Eine hochgeladene Datei trägt die Rechte der Zwischenablage, oft nur
        // für den eigenen Benutzer. Ohne diesen Griff könnte der Webserver sie
        // nicht ausliefern, sobald Anwendung und Webserver verschiedene
        // Benutzer sind.
        Hosting::share($target);

        return $name;
    }

    public function rename(string $relative, string $newName): void
    {
        $this->assertValidName($newName);
        $path = $this->resolve($relative);

        if ($path === $this->root) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_selbst_laesst_si'));
        }

        $this->assertNotManaged($path);

        $target = dirname($path) . '/' . $newName;
        $this->assertInside($target);
        $this->assertNotManaged($target);

        if (file_exists($target)) {
            throw new RuntimeException('Gibt es schon: ' . $newName);
        }

        if (!rename($path, $target)) {
            throw new RuntimeException(t('msg.umbenennen_nicht_moeglich_fehlen_die_recht'));
        }
    }

    public function delete(string $relative): void
    {
        $path = $this->resolve($relative);

        if ($path === $this->root) {
            throw new RuntimeException(t('msg.das_dokumentenverzeichnis_selbst_laesst_si_2'));
        }

        $this->assertNotManaged($path);

        // Symlinks werden entfernt, nicht verfolgt
        if (is_link($path)) {
            if (!unlink($path)) {
                throw new RuntimeException(t('msg.loeschen_nicht_moeglich'));
            }

            return;
        }

        if (is_dir($path)) {
            if (!$this->deleteDirectory($path)) {
                throw new RuntimeException(t('msg.loeschen_nicht_moeglich_ist_das_verzeichni'));
            }

            return;
        }

        if (!unlink($path)) {
            throw new RuntimeException(t('msg.loeschen_nicht_moeglich_fehlen_die_rechte'));
        }
    }

    /** Rekursives Löschen, ohne Symlinks zu verfolgen. */
    private function deleteDirectory(string $path): bool
    {
        foreach (scandir($path) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $child = $path . '/' . $name;
            if (is_link($child) || is_file($child)) {
                if (!unlink($child)) {
                    return false;
                }
                continue;
            }

            if (is_dir($child) && !$this->deleteDirectory($child)) {
                return false;
            }
        }

        return rmdir($path);
    }
}
