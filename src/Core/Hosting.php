<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Leitet Pfade aus der Domain ab und prüft alles, was später in einer
 * Webserver-Konfiguration landet. Die Prüfungen sind bewusst streng: ein
 * Hostname oder Pfad, der hier durchkommt, wird unverändert in eine Datei
 * geschrieben, die der Webserver als root liest.
 */
final class Hosting
{
    public const WEBSERVERS = ['nginx', 'apache'];

    /** Uses the server's own endpoint, never the client-supplied Host header. */
    public static function accessHost(): ?string
    {
        $configured = strtolower(trim((string) App::config('hosting.access_host', '')));
        if ($configured !== '') {
            return self::isValidHostname($configured) || filter_var($configured, FILTER_VALIDATE_IP) !== false
                ? $configured : null;
        }

        $address = (string) ($_SERVER['SERVER_ADDR'] ?? '');
        $packed = @inet_pton($address);
        if ($packed !== false && !in_array($packed, [inet_pton('::'), inet_pton('::1'), inet_pton('0.0.0.0')], true)
            && !str_starts_with($address, '127.') && !str_starts_with(strtolower($address), '::ffff:127.')) {
            return $address;
        }

        $hostname = strtolower((string) gethostname());

        return self::isValidHostname($hostname) ? $hostname : null;
    }

    /**
     * Ein Hostname nach den üblichen Regeln: Label aus Buchstaben, Ziffern und
     * Bindestrichen, nicht am Rand, mindestens ein Punkt. Umlautdomains müssen
     * vorher in Punycode umgewandelt werden.
     */
    public static function isValidHostname(string $hostname): bool
    {
        if ($hostname === '' || strlen($hostname) > 253) {
            return false;
        }

        return preg_match(
            '/^(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/',
            $hostname
        ) === 1;
    }

    /**
     * Ein absoluter Pfad ohne Zeilenumbrüche, ohne ".." und ohne Zeichen, die
     * in einer Konfigurationsdatei etwas anderes bedeuten könnten.
     */
    public static function isValidPath(string $path): bool
    {
        if ($path === '' || strlen($path) > 4096 || !str_starts_with($path, '/')) {
            return false;
        }

        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
            return false;
        }

        return preg_match('#^[A-Za-z0-9/._-]+$#', $path) === 1;
    }

    // --- Gemeinsame Dateien von Webserver und Anwendung -------------------
    //
    // Seit die Anwendung unter einem eigenen Benutzer läuft, teilen sich zwei
    // Benutzer dieselben Dateien: der Webserver liefert aus, Sernuvio
    // verwaltet. Getragen wird das über die Gruppe des Webservers, in der
    // Sernuvio Mitglied ist. Alles, was Sernuvio in einer Webseite anlegt,
    // bekommt deshalb diese Gruppe und Schreibrecht für sie — sonst könnte
    // der Webserver eine hochgeladene Datei nicht mehr ändern, und der
    // Dateimanager keine, die der Webserver geschrieben hat.
    //
    // Läuft die Anwendung noch unter dem Benutzer des Webservers (eine
    // Installation vor dieser Trennung), sind die Aufrufe wirkungslos.

    public static function webGroup(): string
    {
        return (string) App::config('hosting.web_group', 'www-data');
    }

    public static function dirMode(): int
    {
        return (int) App::config('hosting.dir_mode', 02775);
    }

    public static function fileMode(): int
    {
        return (int) App::config('hosting.file_mode', 0664);
    }

    /**
     * Eine einzelne Datei oder ein Verzeichnis für Webserver und Anwendung
     * zugänglich machen. Fehler sind kein Grund abzubrechen: gehört die Datei
     * einem anderen Benutzer, bleibt sie, wie sie ist — das war vorher auch so.
     */
    public static function share(string $path): void
    {
        if ($path === '' || !file_exists($path) || is_link($path)) {
            return;
        }

        if (SiteIsolation::isPath($path)) {
            if (!preg_match('#^/var/lib/sernuvio/site-jails/svs_[a-f0-9]{20}/site/?$#D', $path)) {
                @chmod($path, is_dir($path) ? 02770 : (0660 | (fileperms($path) & 0100)));
            }

            return;
        }

        $gruppe = self::webGroup();

        if ($gruppe !== '') {
            @chgrp($path, $gruppe);
        }

        @chmod($path, is_dir($path) ? self::dirMode() : self::fileMode());
    }

    /**
     * Dasselbe für einen ganzen Baum, nach einem Wiederherstellen aus einer
     * Sicherung oder einer Veröffentlichung aus Git. Die Dateien kommen dort
     * aus einem Archiv beziehungsweise aus dem Repository und tragen die
     * Rechte, die dort standen — ohne diesen Durchgang könnte der Webserver
     * sie danach nicht mehr ändern.
     *
     * @return bool Ob der Durchgang vollständig war
     */
    public static function shareTree(string $path): bool
    {
        if ($path === '' || !is_dir($path)) {
            return false;
        }

        $isolated = SiteIsolation::isPath($path);
        $gruppe = $isolated ? '' : self::webGroup();
        $ok = true;

        // Die eigene Wurzel mit, Verknüpfungen werden nicht verfolgt
        $eintraege = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        // Die Wurzel selbst zuerst
        if ($gruppe !== '' && !@chgrp($path, $gruppe)) {
            $ok = false;
        }

        if (!$isolated) {
            @chmod($path, self::dirMode());
        }

        $anzahl = 0;

        foreach ($eintraege as $eintrag) {
            /** @var \SplFileInfo $eintrag */
            if ($eintrag->isLink()) {
                continue;
            }

            if (++$anzahl > 200000) {
                return false;
            }

            if ($isolated) {
                self::share($eintrag->getPathname());
                continue;
            }

            if ($gruppe !== '' && !@chgrp($eintrag->getPathname(), $gruppe)) {
                $ok = false;
            }

            // Schreibrecht für die Gruppe, ohne sonst etwas zu verschieben:
            // ausführbar bleibt ausführbar, nicht ausführbar bleibt es auch.
            $rechte = @fileperms($eintrag->getPathname());

            if ($rechte !== false) {
                @chmod($eintrag->getPathname(), ($rechte & 07777) | ($eintrag->isDir() ? 02770 : 0060));
            }
        }

        return $ok;
    }

    /** Das abgeleitete Dokumentenverzeichnis einer Domain. */
    public static function documentRoot(string $domain): string
    {
        $base = rtrim((string) App::config('hosting.vhost_root', '/var/www/vhosts'), '/');
        $suffix = trim((string) App::config('hosting.docroot_suffix', 'httpdocs'), '/');

        return $suffix === '' ? $base . '/' . $domain : $base . '/' . $domain . '/' . $suffix;
    }

    /**
     * Legt das Dokumentenverzeichnis an, soweit die Rechte des Webserver-Benutzers
     * reichen. Gelingt das nicht, ist das kein Fehler: der privilegierte Helfer
     * holt es beim Anwenden der Webserver-Konfiguration nach.
     */
    public static function ensureDocumentRoot(string $path, string $domain): bool
    {
        if (!self::isValidPath($path)) {
            return false;
        }

        // Fehler unterdrücken: ein fehlendes Schreibrecht ist der Normalfall
        if (!is_dir($path)) {
            if (!@mkdir($path, self::dirMode(), true) && !is_dir($path)) {
                return false;
            }
            self::share(dirname($path));
            self::share($path);
        }

        if (!is_link($path) && @scandir($path) === ['.', '..']) {
            $index = $path . '/index.html';
            $file = @fopen($index, 'xb');
            if ($file !== false) {
                fwrite($file, self::placeholder($domain));
                fclose($file);
                self::share($index);
            }
        }

        return true;
    }

    /** Standalone landing page for a new, empty document root. */
    public static function placeholder(string $domain): string
    {
        return View::partial('websites/placeholder', ['domain' => $domain]);
    }

    public static function allowsCustomDocumentRoot(): bool
    {
        return (bool) App::config('hosting.allow_custom_docroot', false);
    }

    public static function webserver(): string
    {
        $value = (string) App::config('hosting.webserver', 'nginx');

        return in_array($value, self::WEBSERVERS, true) ? $value : 'nginx';
    }

    /**
     * Die PHP-Version, mit der eine Webseite wirklich ausgeliefert wird.
     *
     * Ist für die Webseite eine Version gesetzt, gilt die — auch wenn sie
     * fehlt; dann sagt das die Oberfläche deutlich, statt heimlich etwas
     * anderes zu nehmen.
     *
     * Ist keine gesetzt, wäre die Vorgabe aus der Konfiguration die nächste
     * Wahl. Die stimmt aber nur, solange der Server genau diese Version hat:
     * auf einem Server mit ausschließlich PHP 8.4 zeigte eine Vorgabe von 8.3
     * auf einen Socket, den es nicht gibt — der Webserver nimmt die Seite an
     * und beantwortet jede PHP-Datei mit 502. Deshalb wird in diesem Fall
     * genommen, was tatsächlich da ist.
     */
    public static function phpVersion(string $phpVersion): string
    {
        $gesetzt = self::shortVersion($phpVersion);

        if ($gesetzt !== '') {
            return $gesetzt;
        }

        $vorgabe = self::shortVersion((string) App::config('hosting.default_php_version', ''));

        if ($vorgabe !== '' && self::isFpmSocket(self::socketFor($vorgabe))) {
            return $vorgabe;
        }

        $vorhanden = self::installedFpmVersions();

        if ($vorhanden !== []) {
            return (string) end($vorhanden);
        }

        return $vorgabe !== '' ? $vorgabe : PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }

    /** Aus "8.3.14" wird "8.3"; aus allem anderen eine leere Zeichenkette. */
    public static function shortVersion(string $version): string
    {
        return preg_match('/^(\d+\.\d+)/', trim($version), $treffer) === 1 ? $treffer[1] : '';
    }

    /**
     * Welche FPM-Sockets liegen wirklich auf diesem Server? Gefragt wird das
     * Dateisystem, nicht die Paketverwaltung: der Socket ist das, worauf der
     * Webserver zeigt, und das Muster dafür steht ohnehin in der Konfiguration.
     *
     * @return list<string> aufsteigend sortiert, z. B. ['8.1', '8.4']
     */
    public static function installedFpmVersions(): array
    {
        $muster = (string) App::config('hosting.fpm_socket', '/run/php/php{php_version}-fpm.sock');

        if (!str_contains($muster, '{php_version}')) {
            return [];
        }

        $suche = str_replace('{php_version}', '*', $muster);

        // Dasselbe Muster als regulärer Ausdruck: alles maskieren, nur die
        // Stelle der Version wieder öffnen.
        $regex = '#^' . str_replace(
            preg_quote('{php_version}', '#'),
            '(\d+\.\d+)',
            preg_quote($muster, '#')
        ) . '$#';

        $versionen = [];

        foreach (glob($suche) ?: [] as $datei) {
            if (preg_match($regex, $datei, $treffer) === 1 && self::isFpmSocket($datei)) {
                $versionen[] = $treffer[1];
            }
        }

        usort($versionen, 'version_compare');

        return array_values(array_unique($versionen));
    }

    private static function isFpmSocket(string $path): bool
    {
        $target = realpath($path);

        return $target !== false && @filetype($target) === 'socket';
    }

    /** Socket einer bestimmten Version, ohne weitere Auflösung. */
    private static function socketFor(string $kurzVersion): string
    {
        $muster = (string) App::config('hosting.fpm_socket', '/run/php/php{php_version}-fpm.sock');

        return str_replace('{php_version}', $kurzVersion, $muster);
    }

    public static function fpmSocket(string $phpVersion): string
    {
        $pattern = (string) App::config('hosting.fpm_socket', '/run/php/php{php_version}-fpm.sock');

        return str_replace('{php_version}', self::phpVersion($phpVersion), $pattern);
    }

    public static function sslCertificate(string $domain): string
    {
        return str_replace('{domain}', $domain, (string) App::config(
            'hosting.ssl_certificate',
            '/etc/letsencrypt/live/{domain}/fullchain.pem'
        ));
    }

    public static function sslCertificateKey(string $domain): string
    {
        return str_replace('{domain}', $domain, (string) App::config(
            'hosting.ssl_certificate_key',
            '/etc/letsencrypt/live/{domain}/privkey.pem'
        ));
    }

    public static function stagingDir(): string
    {
        return rtrim((string) App::config('hosting.staging_dir', ''), '/');
    }

    /**
     * Zerlegt die Eingabe für Aliasnamen (Leerzeichen, Komma oder Zeilenumbruch
     * getrennt) und liefert nur die gültigen, ohne Dubletten und ohne die Domain selbst.
     * @return list<string>
     */
    public static function parseAliases(string $input, string $domain): array
    {
        $parts = preg_split('/[\s,]+/', strtolower(trim($input))) ?: [];
        $aliases = [];

        foreach ($parts as $part) {
            if ($part !== '' && $part !== $domain && self::isValidHostname($part)) {
                $aliases[$part] = true;
            }
        }

        return array_keys($aliases);
    }
}
