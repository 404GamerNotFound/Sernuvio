<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Protokolle einer Webseite.
 *
 * Der Webserver schreibt sie in einen eigenen Ordner je Webseite:
 *
 *     /var/log/sernuvio/<domain>/access.log
 *     /var/log/sernuvio/<domain>/error.log
 *
 * Der ganze Pfad gehört root, angelegt wird er vom Helfer sernuvio-apply; das
 * Panel darf nur lesen. Bis 0.24 lagen die Protokolle neben dem
 * Dokumentenverzeichnis. Dort konnte der Code einer Webseite den Ordner gegen
 * einen eigenen mit einer Verknüpfung tauschen, und der Webserver öffnet
 * Protokolle als root. migrate() zieht bestehende Webseiten um.
 *
 * Gelesen wird nie über einen Pfad aus der Anfrage, sondern über einen
 * Schlüssel ('access', 'error'), den die Anwendung selbst auflöst.
 */
final class LogManager
{
    /** Fest, weil auch sernuvio-apply nur diesen Ordner kennt. */
    public const ROOT = '/var/log/sernuvio';

    public static function isEnabled(): bool
    {
        return (bool) App::config('logs.enabled', false);
    }

    /** Der Protokollordner einer Webseite. */
    public static function dir(string $domain): string
    {
        return self::ROOT . '/' . $domain;
    }

    /** Wo die Protokolle bis 0.24 lagen. Gelesen wird dort nur noch, bis die Webseite umgezogen ist. */
    private static function oldPath(string $domain, string $name): string
    {
        return GitManager::websiteDir($domain) . '/' . trim((string) App::config('logs.dir', 'logs'), '/') . '/' . $name;
    }

    /**
     * Ein Protokoll öffnen. Verknüpfungen werden nicht verfolgt, und die
     * geöffnete Datei muss die sein, die im Ordner steht (SafeFiles).
     *
     * @return resource|null
     */
    public static function open(string $path, string $mode = 'rb')
    {
        try {
            return SafeFiles::openPath($path, $mode);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Einmal alle Webseiten auf den neuen Protokollordner umstellen: die Webserver-Konfiguration neu schreiben und
     * anwenden. Läuft im Planer; gelingt es nicht, nach sechs Stunden erneut.
     *
     * @return string Fehlermeldung, sonst leer
     */
    public static function migrate(int $now): string
    {
        if (!self::isEnabled() || SecuritySettings::get('logs_root') === 'done'
            || trim((string) App::config('hosting.apply_command', '')) === ''
            || $now - (int) SecuritySettings::get('logs_root_try', '0') < 21600) {
            return '';
        }
        SecuritySettings::save(['logs_root_try' => (string) $now]);
        $ergebnis = VhostManager::rewriteAll(true);
        if ($ergebnis['ok']) {
            SecuritySettings::save(['logs_root' => 'done']);

            return '';
        }

        return $ergebnis['output'];
    }

    /** Die Schlüssel, die es gibt. @return list<string> */
    public static function keys(): array
    {
        return array_keys((array) App::config('logs.files', []));
    }

    public static function isValidKey(string $key): bool
    {
        return in_array($key, self::keys(), true);
    }

    /**
     * Der volle Pfad einer Protokolldatei. null heißt: unbekannter Schlüssel
     * oder ein Dateiname, der nicht zur Konfiguration passt.
     */
    public function path(array $website, string $key): ?string
    {
        $domain = (string) ($website['domain'] ?? '');
        $managed = self::pathFor($domain, $key);
        if ($managed === null || $key !== 'access') {
            return $managed;
        }

        $overrides = (array) App::config('logs.access_paths', []);
        if (array_key_exists($domain, $overrides)) {
            $configured = $overrides[$domain];

            return is_string($configured) && Hosting::isValidPath($configured) ? $configured : null;
        }

        if ($managed !== self::dir($domain) . '/' . basename($managed) || is_file($managed)) {
            return $managed;
        }

        $legacyDirs = match (Hosting::webserver()) {
            'apache' => ['/var/log/apache2', '/var/log/httpd'],
            'nginx' => ['/var/log/nginx'],
        };
        foreach ($legacyDirs as $directory) {
            $legacy = $directory . '/' . $domain . '.access.log';
            if (is_file($legacy) && !is_link($legacy)) {
                return $legacy;
            }
        }

        return $managed;
    }

    /** @return 'disabled'|'invalid'|'missing'|'unreadable'|'ready' */
    public function accessStatus(?string $path): string
    {
        if (!self::isEnabled()) {
            return 'disabled';
        }
        if ($path === null) {
            return 'invalid';
        }

        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return 'missing';
        }
        if (!is_file($path)) {
            return 'invalid';
        }

        return is_readable($path) ? 'ready' : 'unreadable';
    }

    public function canClear(array $website, string $key): bool
    {
        $path = $this->path($website, $key);

        if ($path === null || $path !== self::pathFor((string) ($website['domain'] ?? ''), $key) || !is_file($path) || is_link($path)) {
            return false;
        }

        // Im neuen Ordner gehören die Dateien root; geleert wird über den Helfer
        return is_writable($path) || (str_starts_with($path, self::dir((string) $website['domain']) . '/')
            && trim((string) App::config('hosting.apply_command', '')) !== '');
    }

    /** Wie path(), aber nur mit der Domain. */
    public static function pathFor(string $domain, string $key): ?string
    {
        if (!self::isValidKey($key)) {
            return null;
        }

        $name = (string) ((array) App::config('logs.files', []))[$key];

        // Der Name kommt aus der Konfiguration, nicht aus der Anfrage — geprüft
        // wird er trotzdem: eine verrutschte Konfiguration soll nicht aus dem
        // Ordner der Webseite hinausführen.
        if (preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]{0,60}$#', $name) !== 1 || str_contains($name, '..')) {
            return null;
        }

        if (!Hosting::isValidHostname($domain)) {
            return null;
        }

        $path = self::dir($domain) . '/' . $name;
        $old = self::oldPath($domain, $name);

        return !is_file($path) && is_file($old) && !is_link($old) ? $old : $path;
    }

    /**
     * Was es für diese Webseite gibt, samt Größe und Lesbarkeit.
     *
     * @return list<array{key: string, label: string, path: string, exists: bool,
     *                    readable: bool, size: int, modified: ?int}>
     */
    public function available(array $website): array
    {
        $liste = [];

        foreach (self::keys() as $key) {
            $pfad = $this->path($website, $key);
            if ($pfad === null) {
                continue;
            }

            $da = is_file($pfad);

            $liste[] = [
                'key' => $key,
                'label' => $key,
                'path' => $pfad,
                'exists' => $da,
                'readable' => $da && is_readable($pfad),
                'size' => $da ? (int) filesize($pfad) : 0,
                'modified' => $da ? (int) filemtime($pfad) : null,
            ];
        }

        return $liste;
    }

    /**
     * Die gedrehten Kopien einer Protokolldatei, etwa access.log.1 und access.log.2.gz,
     * nach Nummer aufsteigend. Gezählt werden nur Dateien im selben Ordner, die genau
     * dem Muster Name.Nummer (optional .gz) folgen.
     *
     * @return list<array{name: string, size: int, modified: int}>
     */
    public static function rotated(string $aktiv): array
    {
        $ordner = dirname($aktiv);
        $name = basename($aktiv);
        if (!is_dir($ordner)) {
            return [];
        }

        $muster = '/^' . preg_quote($name, '/') . '\.(\d{1,3})(\.gz)?$/';
        $liste = [];
        foreach ((array) scandir($ordner) as $datei) {
            if (preg_match($muster, $datei, $m) !== 1 || is_link($ordner . '/' . $datei) || !is_file($ordner . '/' . $datei)) {
                continue;
            }
            $liste[] = [
                'name' => $datei,
                'nummer' => (int) $m[1],
                'size' => (int) filesize($ordner . '/' . $datei),
                'modified' => (int) filemtime($ordner . '/' . $datei),
            ];
        }

        usort($liste, static fn (array $a, array $b): int => $a['nummer'] <=> $b['nummer']);

        return array_map(
            static fn (array $f): array => ['name' => $f['name'], 'size' => $f['size'], 'modified' => $f['modified']],
            $liste
        );
    }

    /** Gibt es überhaupt eine lesbare Datei? */
    public function anyReadable(array $website): bool
    {
        foreach ($this->available($website) as $datei) {
            if ($datei['readable']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Liest fortlaufend.
     *
     * $offset < 0   die letzten tail_bytes vom Ende
     * $offset >= 0  alles ab dieser Stelle, höchstens chunk_bytes
     *
     * Wird die Datei kleiner, als der Offset angibt, wurde sie gedreht
     * (logrotate) — dann beginnt die Ansicht von vorn.
     *
     * @return array{lines: list<string>, offset: int, size: int, rotated: bool,
     *               exists: bool, readable: bool, truncated: bool}
     */
    public function read(array $website, string $key, int $offset = -1): array
    {
        $leer = [
            'lines' => [], 'offset' => 0, 'size' => 0, 'rotated' => false,
            'exists' => false, 'readable' => false, 'truncated' => false,
        ];

        $pfad = $this->path($website, $key);
        if ($pfad === null) {
            return $leer;
        }

        clearstatcache(true, $pfad);

        if (!is_file($pfad)) {
            return $leer;
        }

        if (!is_readable($pfad)) {
            return array_merge($leer, ['exists' => true]);
        }

        $groesse = (int) filesize($pfad);
        $rotiert = false;

        // Nach einer Drehung ist die Datei kleiner als der Stand, den die
        // Ansicht kennt. Dann wieder vom Ende lesen.
        if ($offset > $groesse) {
            $offset = -1;
            $rotiert = true;
        }

        $tail = max(1024, (int) App::config('logs.tail_bytes', 65536));
        $chunk = max(1024, (int) App::config('logs.chunk_bytes', 262144));
        $abgeschnitten = false;

        // Beginnt der gelesene Ausschnitt mitten in einer Zeile? Dann muss die
        // erste, angeschnittene Zeile weg. Beim Fortsetzen ab einem bekannten
        // Offset ist das NICHT der Fall — dort steht der Anfang einer Zeile,
        // und ein blindes Abschneiden würde die neue Zeile verschlucken.
        $mittendrin = false;

        if ($offset < 0) {
            $start = max(0, $groesse - $tail);
            $laenge = $groesse - $start;
            $abgeschnitten = $start > 0;
            $mittendrin = $start > 0;
        } else {
            $start = $offset;
            $laenge = $groesse - $start;

            if ($laenge > $chunk) {
                // Zu viel auf einmal: den Anfang auslassen und das sagen
                $start = $groesse - $chunk;
                $laenge = $chunk;
                $abgeschnitten = true;
                $mittendrin = true;
            }
        }

        if ($laenge <= 0) {
            return [
                'lines' => [], 'offset' => $groesse, 'size' => $groesse, 'rotated' => $rotiert,
                'exists' => true, 'readable' => true, 'truncated' => false,
            ];
        }

        $handle = self::open($pfad);
        if ($handle === null) {
            return array_merge($leer, ['exists' => true]);
        }

        try {
            fseek($handle, $start);
            $text = (string) fread($handle, $laenge);
        } finally {
            fclose($handle);
        }

        // Eine angeschnittene erste Zeile wäre irreführend
        if ($mittendrin) {
            $umbruch = strpos($text, "\n");
            if ($umbruch !== false) {
                $text = substr($text, $umbruch + 1);
            }
        }

        // Nur vollständige Zeilen zurückgeben: der Rest kommt beim nächsten Mal
        $ende = $start + $laenge;
        $letzter = strrpos($text, "\n");

        if ($letzter === false) {
            // Noch keine vollständige Zeile da
            return [
                'lines' => [], 'offset' => $start, 'size' => $groesse, 'rotated' => $rotiert,
                'exists' => true, 'readable' => true, 'truncated' => $abgeschnitten,
            ];
        }

        $rest = strlen($text) - $letzter - 1;
        $text = substr($text, 0, $letzter);
        $ende -= $rest;

        $zeilen = $text === '' ? [] : explode("\n", $text);
        $zeilen = array_values(array_filter($zeilen, static fn (string $z): bool => trim($z) !== ''));

        $max = max(10, (int) App::config('logs.max_lines', 2000));
        if (count($zeilen) > $max) {
            $zeilen = array_slice($zeilen, -$max);
            $abgeschnitten = true;
        }

        // Steuerzeichen haben in einer Protokollzeile nichts zu suchen; sie
        // kommen aus Anfragen Fremder und landen gleich in der Oberfläche.
        $zeilen = array_map(
            static fn (string $z): string => (string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', '', $z),
            $zeilen
        );

        return [
            'lines' => $zeilen,
            'offset' => $ende,
            'size' => $groesse,
            'rotated' => $rotiert,
            'exists' => true,
            'readable' => true,
            'truncated' => $abgeschnitten,
        ];
    }

    /** Leert eine Protokolldatei, ohne sie zu löschen. */
    public function clear(array $website, string $key): bool
    {
        $pfad = self::pathFor((string) ($website['domain'] ?? ''), $key);
        if ($pfad === null || !$this->canClear($website, $key)) {
            return false;
        }

        // Abschneiden statt löschen: der Webserver schreibt in dieselbe Datei
        // weiter und müsste sonst erst neu geladen werden.
        if (!is_writable($pfad)) {
            // Nur ein Wunsch: Der Helfer prüft Name und Ordner selbst
            $wunsch = Hosting::stagingDir() . '/clear.' . basename($pfad) . '.' . $website['domain'];
            if (@file_put_contents($wunsch, '') === false) {
                return false;
            }
            (new VhostManager())->apply();
            clearstatcache(true);

            return !is_file($wunsch) || !@unlink($wunsch);
        }
        $handle = self::open($pfad, 'r+b');
        if ($handle === null) {
            return false;
        }

        $ok = ftruncate($handle, 0);
        fclose($handle);

        // Ohne das liefert filesize() im selben Durchlauf noch die alte Größe
        clearstatcache(true, $pfad);

        return $ok;
    }

    /** Hinweis für den Fall, dass es noch keine Dateien gibt. */
    public static function missingHint(): string
    {
        return t('msg.der_webserver_schreibt_erst_dorthin_wenn_d');
    }
}
