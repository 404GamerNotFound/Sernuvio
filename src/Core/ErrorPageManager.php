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
        $ordner = self::dir($domain);

        if (!is_dir($ordner) && !@mkdir($ordner, 02750, true) && !is_dir($ordner)) {
            throw new RuntimeException(t('msg.ordner_liess_sich_nicht_anlegen', ['v1' => $ordner]));
        }

        // Wie bei den Passwortdateien: der Webserver liest über die gemeinsame
        // Gruppe, schreiben darf nur die Anwendung.
        if (Hosting::webGroup() !== '') {
            @chgrp($ordner, Hosting::webGroup());
        }

        @chmod($ordner, 02750);

        $pfad = self::fileFor($domain, $code);

        if (file_put_contents($pfad, $html, LOCK_EX) === false) {
            throw new RuntimeException(t('msg.fehlerseite_liess_sich_nicht_schreiben', ['v1' => $pfad]));
        }

        if (Hosting::webGroup() !== '') {
            @chgrp($pfad, Hosting::webGroup());
        }

        @chmod($pfad, 0640);
    }

    public static function remove(string $domain, int $code): void
    {
        $pfad = self::fileFor($domain, $code);

        if (is_file($pfad)) {
            @unlink($pfad);
        }
    }
}
