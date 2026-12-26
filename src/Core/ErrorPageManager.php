<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Eigene Fehlerseiten: Dateien im Ordner der Webseite, neben dem
 * Dokumentenverzeichnis und nicht darin. Dort kann der Webserver sie lesen,
 * über den Dateimanager der Webseite sind sie aber nicht erreichbar.
 */
final class ErrorPageManager
{
    /** Die Codes, für die eine eigene Seite erlaubt ist. */
    public const CODES = [404, 503];

    /** Größte erlaubte Seite in Bytes. */
    public const MAX_BYTES = 20000;

    /** Unterordner im Ordner der Webseite. */
    public const DIR = 'errors';

    public static function isValidCode(int $code): bool
    {
        return in_array($code, self::CODES, true);
    }

    public static function dir(string $domain): string
    {
        return GitManager::websiteDir($domain) . '/' . self::DIR;
    }

    public static function fileFor(string $domain, int $code): string
    {
        return self::dir($domain) . '/' . $code . '.html';
    }

    public static function exists(string $domain, int $code): bool
    {
        return is_file(self::fileFor($domain, $code));
    }

    public static function write(string $domain, int $code, string $html): void
    {
        self::put($domain, $code . '.html', $html);
    }

    /** Eine Datei in den Ordner legen; der Webserver liest sie über die gemeinsame Gruppe. */
    public static function put(string $domain, string $name, string $content): void
    {
        SafeFiles::siteFolder($domain, self::DIR, static fn () => SafeFiles::put($name, $content, 0640));
    }

    public static function remove(string $domain, int $code): void
    {
        self::drop($domain, $code . '.html');
    }

    public static function drop(string $domain, string $name): void
    {
        if (is_file(self::dir($domain) . '/' . $name)) {
            SafeFiles::siteFolder($domain, self::DIR, static fn (string $hier): bool => SafeFiles::delete($name, $hier));
        }
    }
}
