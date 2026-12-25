<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Geschützte Verzeichnisse.
 *
 * Den Schutz setzt der Webserver durch, nicht PHP: `auth_basic` bei nginx,
 * `AuthType Basic` bei Apache. Dadurch ist auch geschützt, was gar kein PHP
 * ist — ein Ordner mit Bildern, eine statische Vorschau, das Verzeichnis
 * einer Beta-Version. Eine Lösung in PHP würde genau daran vorbeilaufen.
 *
 * Die .htpasswd-Dateien liegen in `<vhost_root>/<domain>/auth/`, also neben
 * dem Dokumentenverzeichnis und nicht darin: sonst wären sie über den
 * Webserver abrufbar und über den Dateimanager änderbar. Ihr Name kommt aus
 * der ID des Eintrags, nie aus einer Eingabe.
 *
 * Gespeichert wird als APR1 (`$apr1$…`). Das ist das Format, das Apache und
 * nginx beide ohne Zusatzmodul lesen; bcrypt kann nginx nur, wenn die
 * crypt()-Bibliothek des Systems es kann, und das ist nicht überall so.
 */
final class ProtectionManager
{
    /** Unterordner im Ordner der Webseite, in dem die Passwortdateien liegen. */
    public const DIR = 'auth';

    public static function isEnabled(): bool
    {
        return (bool) App::config('protection.enabled', false);
    }

    // --- Prüfungen ---------------------------------------------------------

    /**
     * Ein Pfad unterhalb des Dokumentenverzeichnisses. Geprüft wird die
     * Zeichenkette, nicht ob es den Ordner gibt — er darf später entstehen.
     */
    public static function isValidPath(string $path): bool
    {
        $path = self::normalize($path);

        if ($path === '/') {
            return true;
        }

        if (strlen($path) > 200) {
            return false;
        }

        // Nur harmlose Zeichen, keine Punkt-Punkt-Sprünge, keine versteckten Ordner
        foreach (explode('/', ltrim($path, '/')) as $teil) {
            if ($teil === '' || $teil === '.' || $teil === '..') {
                return false;
            }

            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $teil) !== 1) {
                return false;
            }
        }

        return true;
    }

    /** Immer mit führendem, nie mit abschließendem Schrägstrich. '/' bleibt '/'. */
    public static function normalize(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        $path = '/' . trim($path, '/');

        return preg_replace('#/+#', '/', $path) ?? '/';
    }

    /**
     * Der Text im Anmeldefenster. Anführungszeichen und Steuerzeichen raus:
     * beides landet unverändert in der Webserver-Konfiguration.
     */
    public static function isValidRealm(string $realm): bool
    {
        $realm = trim($realm);

        return $realm !== ''
            && mb_strlen($realm) <= 60
            && preg_match('/["\\\\\x00-\x1f\x7f]/', $realm) !== 1;
    }

    public static function isValidUsername(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{0,62}$/', $name) === 1;
    }

    public static function isValidPassword(string $password): bool
    {
        // Oben begrenzt, weil der Hash sonst unnötig teuer wird; unten so,
        // dass ein Schutz auch einer hält.
        return strlen($password) >= 6 && strlen($password) <= 200;
    }

    // --- Dateien -----------------------------------------------------------

    /** Ordner der Passwortdateien einer Webseite. */
    public static function authDir(string $domain): string
    {
        return GitManager::websiteDir($domain) . '/' . self::DIR;
    }

    /** Pfad der Passwortdatei eines Eintrags. Der Name kommt aus der ID. */
    public function fileFor(string $domain, int $dirId): string
    {
        return self::authDir($domain) . '/' . $dirId . '.htpasswd';
    }

    /**
     * Die Passwortdatei neu schreiben.
     *
     * @param list<array{username: string, password_hash: string}> $users
     */
    public function writeFile(string $domain, int $dirId, array $users): string
    {
        $ordner = self::authDir($domain);

        if (!is_dir($ordner) && !@mkdir($ordner, 02750, true) && !is_dir($ordner)) {
            throw new RuntimeException(t('msg.ordner_liess_sich_nicht_anlegen', ['v1' => $ordner]));
        }

        // Lesen muss der Webserver, schreiben die Anwendung. Beides trägt die
        // gemeinsame Gruppe; betreten genügt dem Webserver.
        if (Hosting::webGroup() !== '') {
            @chgrp($ordner, Hosting::webGroup());
        }

        @chmod($ordner, 02750);

        $zeilen = '';

        foreach ($users as $user) {
            $name = (string) $user['username'];
            $hash = (string) $user['password_hash'];

            if (!self::isValidUsername($name) || str_contains($hash, "\n") || $hash === '') {
                continue;
            }

            $zeilen .= $name . ':' . $hash . "\n";
        }

        $pfad = $this->fileFor($domain, $dirId);

        if (file_put_contents($pfad, $zeilen, LOCK_EX) === false) {
            throw new RuntimeException(t('msg.passwortdatei_liess_sich_nicht_schreiben', ['v1' => $pfad]));
        }

        // Der Webserver liest als sein eigener Benutzer; mehr als lesen muss
        // niemand, und außerhalb dieser beiden geht niemanden etwas an.
        if (Hosting::webGroup() !== '') {
            @chgrp($pfad, Hosting::webGroup());
        }

        @chmod($pfad, 0640);

        return $pfad;
    }

    public function removeFile(string $domain, int $dirId): void
    {
        $pfad = $this->fileFor($domain, $dirId);

        if (is_file($pfad)) {
            @unlink($pfad);
        }
    }

    /** Alle Passwortdateien einer Webseite wegräumen. */
    public function removeAll(string $domain): void
    {
        foreach (glob(self::authDir($domain) . '/*.htpasswd') ?: [] as $datei) {
            @unlink($datei);
        }

        @rmdir(self::authDir($domain));
    }

    // --- Für die Vorlagen ---------------------------------------------------

    /**
     * Was in die Webserver-Konfiguration muss, fertig geprüft.
     *
     * @param array<string, mixed> $website
     * @param list<array<string, mixed>> $dirs
     * @return list<array{path: string, realm: string, file: string, root: bool}>
     */
    public function locations(array $website, array $dirs): array
    {
        $domain = (string) $website['domain'];
        $aus = [];

        foreach ($dirs as $eintrag) {
            $pfad = self::normalize((string) $eintrag['path']);
            $realm = (string) $eintrag['realm'];

            // Was hier nicht sauber ist, kommt nicht in die Konfiguration.
            // Lieber ein Verzeichnis ungeschützt als ein kaputter Webserver.
            if (!self::isValidPath($pfad) || !self::isValidRealm($realm)) {
                continue;
            }

            $datei = $this->fileFor($domain, (int) $eintrag['id']);

            if (!Hosting::isValidPath($datei)) {
                continue;
            }

            $aus[] = [
                'path' => $pfad,
                'realm' => $realm,
                'file' => $datei,
                'root' => $pfad === '/',
            ];
        }

        return $aus;
    }

    // --- Passwörter ---------------------------------------------------------

    /** Hash im Format der Passwortdatei. */
    public static function hash(string $password): string
    {
        return (string) App::config('protection.hash', 'apr1') === 'bcrypt'
            ? (string) password_hash($password, PASSWORD_BCRYPT)
            : self::apr1($password);
    }

    /**
     * Apache-MD5 („APR1"). Kein moderner Passworthash — aber das Format, das
     * nginx und Apache beide von Haus aus lesen. Der Aufwand steckt in den
     * tausend Runden, nicht im Verfahren.
     */
    public static function apr1(string $password, ?string $salt = null): string
    {
        $alphabet = './0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

        if ($salt === null) {
            $salt = '';
            for ($i = 0; $i < 8; $i++) {
                $salt .= $alphabet[random_int(0, 63)];
            }
        }

        $salt = substr((string) preg_replace('#[^A-Za-z0-9./]#', '.', $salt), 0, 8);
        $laenge = strlen($password);

        $text = $password . '$apr1$' . $salt;
        $bin = pack('H32', md5($password . $salt . $password));

        for ($i = $laenge; $i > 0; $i -= 16) {
            $text .= substr($bin, 0, min(16, $i));
        }

        for ($i = $laenge; $i > 0; $i >>= 1) {
            $text .= ($i & 1) !== 0 ? chr(0) : $password[0];
        }

        $bin = pack('H32', md5($text));

        for ($i = 0; $i < 1000; $i++) {
            $neu = ($i & 1) !== 0 ? $password : $bin;

            if ($i % 3 !== 0) {
                $neu .= $salt;
            }

            if ($i % 7 !== 0) {
                $neu .= $password;
            }

            $neu .= ($i & 1) !== 0 ? $bin : $password;
            $bin = pack('H32', md5($neu));
        }

        $tmp = '';

        for ($i = 0; $i < 5; $i++) {
            $k = $i + 6;
            $j = $i + 12;

            if ($j === 16) {
                $j = 5;
            }

            $tmp = $bin[$i] . $bin[$k] . $bin[$j] . $tmp;
        }

        $tmp = chr(0) . chr(0) . $bin[11] . $tmp;

        $tmp = strtr(
            strrev(substr(base64_encode($tmp), 2)),
            'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/',
            $alphabet
        );

        return '$apr1$' . $salt . '$' . $tmp;
    }

    /** Zum Prüfen in Tests und beim Ändern eines Passworts. */
    public static function verify(string $password, string $hash): bool
    {
        if (str_starts_with($hash, '$apr1$')) {
            $teile = explode('$', $hash);

            return isset($teile[2]) && hash_equals($hash, self::apr1($password, $teile[2]));
        }

        return password_verify($password, $hash);
    }
}
