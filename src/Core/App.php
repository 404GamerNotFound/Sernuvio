<?php
declare(strict_types=1);

namespace Sernuvio\Core;

final class App
{
    private static string $root = '';

    /** @var array<string, mixed> */
    private static array $config = [];

    /** @var array<string, mixed> Nur config/app.php, ohne die Einstellungen aus der Oberfläche */
    private static array $file = [];

    /**
     * Nur Dateikonfiguration und Vorlagen, ohne Datenbank. Für die Web-Einrichtung:
     * Sie läuft als root, und eine von root geöffnete SQLite-Datei ließe
     * Begleitdateien zurück, die die Oberfläche nicht mehr beschreiben kann.
     */
    public static function boot(string $root): void
    {
        self::$root = rtrim($root, '/');
        self::$file = require self::$root . '/config/app.php';
        self::$file['version'] = Version::NUMBER;
        self::$config = self::$file;
        View::configure(self::$root);
    }

    /** Lädt Konfiguration, Zeitzone, Datenbank und Views. Wird von Web und CLI genutzt. */
    public static function init(string $root): void
    {
        self::boot($root);

        // Vor allem, was Dateien anlegt: Sernuvio und der Webserver laufen
        // unter verschiedenen Benutzern und teilen sich dieselben Dateien.
        // Ohne Schreibrecht für die gemeinsame Gruppe käme der Webserver an
        // nichts heran, was die Anwendung geschrieben hat, und umgekehrt.
        umask((int) self::config('hosting.umask', 0002));

        Database::configure((array) self::config('database', []));
        self::reloadOptions();
        Plugins::load();
    }

    /** Legt die in der Oberfläche geänderten Werte über die Datei (siehe PanelOptions). */
    public static function reloadOptions(): void
    {
        // Fehlt die Datei noch oder ist das Volume des Verbunds hier nicht
        // eingehängt, wird nicht verbunden: das legte eine leere Datenbank an.
        self::$config = Database::exists()
            ? PanelOptions::overlay(self::$file, SecuritySettings::all())
            : self::$file;
        date_default_timezone_set((string) self::config('timezone', 'UTC'));
    }

    /** Startet die HTTP-Anwendung und liefert den Router mit allen Routen. */
    public static function http(string $root): Router
    {
        self::init($root);
        self::startSession();

        // Für jede Antwort, nicht erst in den Vorlagen: so tragen auch
        // Downloads, Fehlerseiten und JSON-Antworten die Kopfzeilen.
        Security::sendHeaders();

        return self::router();
    }

    public static function router(): Router
    {
        $router = new Router();
        require self::$root . '/config/routes.php';
        // Zuletzt: Die eigenen Routen gewinnen immer
        Plugins::routes($router);

        return $router;
    }

    public static function startSession(): void
    {
        ini_set('session.use_strict_mode', '1');
        session_name('sernuvio_session');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => Security::cookieSecure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    public static function root(): string
    {
        return self::$root;
    }

    /** Liest einen Konfigurationswert per Punkt-Notation, z. B. "database.dsn". */
    public static function config(string $key, mixed $default = null): mixed
    {
        return self::lookup(self::$config, $key, $default);
    }

    /** Wie config(), aber nur aus der Datei: die Vorgabe hinter einer geänderten Einstellung. */
    public static function fileConfig(string $key, mixed $default = null): mixed
    {
        return self::lookup(self::$file, $key, $default);
    }

    private static function lookup(mixed $value, string $key, mixed $default): mixed
    {
        foreach (explode('.', $key) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Die eigene Adresse, von außen gesehen.
     *
     * Gebraucht wird sie dort, wo ein fremder Rechner zurückrufen soll:
     * Webhooks der Zahlungsanbieter und die Seiten, auf die ein Kunde nach
     * dem Bezahlen zurückkommt. Ein relativer Pfad hilft dort nicht — Stripe
     * und PayPal lehnen ihn ab.
     *
     * Zuerst `app.url` aus der Konfiguration. Ist dort nichts hinterlegt,
     * wird die Adresse der laufenden Anfrage genommen, aber **nur bei
     * HTTPS**: `HTTP_HOST` kommt vom Aufrufer und lässt sich fälschen, und
     * über HTTP ist ohnehin kein Bezahlvorgang vertretbar. Bleibt beides
     * aus, gibt es eine leere Zeichenkette — und der Aufrufer muss das als
     * Fehler behandeln, statt eine halb funktionierende Adresse zu bauen.
     *
     * Für den Betrieb gehört `app.url` gesetzt. Die Herleitung aus der
     * Anfrage ist die Bequemlichkeit für den ersten Lauf, nicht das
     * Verfahren.
     */
    public static function baseUrl(): string
    {
        $hinterlegt = trim((string) self::config('url', ''));
        if ($hinterlegt !== '') {
            return rtrim($hinterlegt, '/');
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $sicher = ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off';

        if ($host === '' || !$sicher || preg_match('/^[A-Za-z0-9._:\[\]-]+$/', $host) !== 1) {
            return '';
        }

        return 'https://' . $host;
    }

    /**
     * Das PHP für die Kommandozeile.
     *
     * Unter PHP-FPM zeigt PHP_BINARY auf den FPM-Prozess, nicht auf das CLI-PHP.
     * Eine daraus gebaute Crontab-Zeile oder ein Hintergrundaufruf wäre damit
     * unbrauchbar. Gesucht wird deshalb zuerst die passende Version.
     */
    public static function phpCli(): string
    {
        static $pfad = null;

        if ($pfad !== null) {
            return $pfad;
        }

        if (PHP_SAPI === 'cli' && is_executable(PHP_BINARY)) {
            return $pfad = PHP_BINARY;
        }

        $kandidaten = [
            PHP_BINDIR . '/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            '/usr/bin/php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            PHP_BINDIR . '/php',
            '/usr/local/bin/php',
            '/usr/bin/php',
        ];

        foreach ($kandidaten as $kandidat) {
            if (is_executable($kandidat)) {
                return $pfad = $kandidat;
            }
        }

        return $pfad = 'php';
    }
}
