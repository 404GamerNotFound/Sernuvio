<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/**
 * Entfernte Kopie der Sicherungen.
 *
 *   ftps://Host[:Port]/Ordner                      FTP mit TLS, Benutzer = FTP-Benutzer
 *   sftp://Host[:Port]/Ordner?hostkey=TYP:SCHLUESSEL
 *                                                  SFTP, der Host-Schlüssel ist Pflicht
 *   s3://Endpunkt[:Port]/Bucket[/Ordner]?region=R  S3-kompatibler Speicher, Benutzer = Access-Key-ID
 *
 * Klartext-FTP wird nicht angeboten, weil es das Passwort offen überträgt. Das Geheimnis
 * (FTP-Passwort bzw. Secret-Key) liegt verschlüsselt in der Datenbank und geht an curl über
 * CURLOPT_USERPWD bzw. in die Signatur, nie über die Befehlszeile.
 */
final class BackupRemote
{
    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const UNSIGNED = 'UNSIGNED-PAYLOAD';

    /** null, wenn die Angaben passen; sonst ein Übersetzungsschlüssel. Leere Adresse heißt: aus. */
    public static function problem(string $url, string $user): ?string
    {
        if ($url === '') {
            return null;
        }

        if (strlen($url) > 255 || strpbrk($url, "\0\n\r\t ") !== false) {
            return 'backup.remote_invalid';
        }

        $teile = parse_url($url);
        if (!is_array($teile) || !isset($teile['host']) || isset($teile['user']) || isset($teile['pass'])
            || isset($teile['fragment']) || !Hosting::isValidHostname(strtolower((string) $teile['host']))
            || (isset($teile['port']) && ($teile['port'] < 1 || $teile['port'] > 65535))) {
            return 'backup.remote_invalid';
        }

        $pfad = (string) ($teile['path'] ?? '/');
        if ($pfad[0] !== '/' || str_contains($pfad, '..')) {
            return 'backup.remote_invalid';
        }

        $schema = strtolower((string) ($teile['scheme'] ?? ''));

        if ($schema === 'sftp') {
            $abfrage = self::abfrage((string) ($teile['query'] ?? ''));
            if ($abfrage === null || array_keys($abfrage) !== ['hostkey'] || self::hostkey($abfrage['hostkey']) === null
                || preg_match('#^/[A-Za-z0-9._/-]*$#', $pfad) !== 1) {
                return 'backup.remote_invalid';
            }

            return self::benutzerProblem($user, false);
        }

        if ($schema === 'ftps') {
            return isset($teile['query']) ? 'backup.remote_invalid' : self::benutzerProblem($user, false);
        }

        if ($schema === 's3') {
            parse_str((string) ($teile['query'] ?? ''), $abfrage);
            $region = (string) ($abfrage['region'] ?? '');
            if (array_keys($abfrage) !== ['region'] || preg_match('/^[a-z0-9-]{2,32}$/', $region) !== 1) {
                return 'backup.remote_invalid';
            }

            // Der Bucket steht fest am Anfang des Pfads: /bucket oder /bucket/ordner
            if (preg_match('#^/[a-z0-9][a-z0-9.-]{1,61}[a-z0-9](/|$)#', $pfad) !== 1) {
                return 'backup.remote_invalid';
            }

            return self::benutzerProblem($user, true);
        }

        return 'backup.remote_invalid';
    }

    /** Die Adresse des Ordners oder der Datei auf dem Server, ohne Zugangsdaten. */
    public static function target(string $url, string $name): string
    {
        $teile = parse_url($url) ?: [];
        $port = isset($teile['port']) ? ':' . (int) $teile['port'] : '';
        $host = strtolower((string) ($teile['host'] ?? ''));
        $pfad = rtrim((string) ($teile['path'] ?? ''), '/');

        if (self::schema($url) === 's3') {
            return 'https://' . $host . $port . SigV4::encodePath($pfad) . '/' . SigV4::encodePath($name);
        }

        if (self::schema($url) === 'sftp') {
            return 'sftp://' . $host . $port . $pfad . '/' . rawurlencode($name);
        }

        return 'ftps://' . $host . $port . $pfad . '/' . rawurlencode($name);
    }

    /** Lädt eine Sicherung hoch. Fehler kommen als Ausnahme. */
    public static function upload(string $datei, string $url, string $user, string $verschluesselt, string $name): void
    {
        if (!is_file($datei) || !BackupManager::isValidFilename($name)) {
            throw new RuntimeException(t('msg.die_sicherung_fehlt'));
        }

        if (self::schema($url) === 's3') {
            self::s3Senden('PUT', $url, $user, $verschluesselt, $name, $datei);

            return;
        }

        if (self::schema($url) === 'sftp') {
            self::sftpHochladen($datei, $url, $user, $verschluesselt, $name);

            return;
        }

        self::ftpsHochladen($datei, $url, $user, $verschluesselt, $name);
    }

    /** Entfernt die Kopie einer Sicherung. Scheitert das, bleibt die lokale Löschung gültig. */
    public static function delete(string $url, string $user, string $verschluesselt, string $name): void
    {
        if ($url === '' || !BackupManager::isValidFilename($name)) {
            return;
        }

        try {
            if (self::schema($url) === 's3') {
                self::s3Senden('DELETE', $url, $user, $verschluesselt, $name, null);
            } elseif (self::schema($url) === 'sftp') {
                self::sftpLoeschen($url, $user, $verschluesselt, $name);
            } else {
                self::ftpsLoeschen($url, $user, $verschluesselt, $name);
            }
        } catch (RuntimeException) {
            // Best effort: die Datei bleibt dann eben liegen.
        }
    }

    // --- FTPS ----------------------------------------------------------------

    private static function ftpsHochladen(string $datei, string $url, string $user, string $verschluesselt, string $name): void
    {
        $curl = self::curl(self::target($url, $name));
        $handle = self::oeffnen($datei);
        try {
            curl_setopt_array($curl, self::ftpsOptionen($user, $verschluesselt) + [
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $handle,
                CURLOPT_INFILESIZE => (int) filesize($datei),
                CURLOPT_FTP_CREATE_MISSING_DIRS => CURLFTP_CREATE_DIR,
                CURLOPT_TIMEOUT => 1800,
            ]);

            $ok = curl_exec($curl);
            $fehler = curl_error($curl);
        } finally {
            curl_close($curl);
            fclose($handle);
        }

        if ($ok === false) {
            throw new RuntimeException('Hochladen fehlgeschlagen: ' . ($fehler !== '' ? $fehler : 'unbekannter Fehler'));
        }
    }

    private static function ftpsLoeschen(string $url, string $user, string $verschluesselt, string $name): void
    {
        // Ordner als Ziel, dann DELE relativ dazu. Ohne Übertragung.
        $curl = self::curl(self::target($url, ''));
        try {
            curl_setopt_array($curl, self::ftpsOptionen($user, $verschluesselt) + [
                CURLOPT_NOBODY => true,
                CURLOPT_QUOTE => ['DELE ' . $name],
            ]);
            curl_exec($curl);
        } finally {
            curl_close($curl);
        }
    }

    /** @return array<int, mixed> */
    private static function ftpsOptionen(string $user, string $verschluesselt): array
    {
        return [
            CURLOPT_USERPWD => $user . ':' . Crypto::decrypt($verschluesselt),
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_RETURNTRANSFER => true,
        ];
    }

    // --- SFTP ----------------------------------------------------------------

    /**
     * Der Host-Schlüssel steht in der Adresse. curl prüft den Server dann gegen genau diesen
     * Schlüssel und baut keine Verbindung zu einem anderen Rechner auf, auch nicht bei einem
     * Umzug der Adresse. Ohne Schlüssel gibt es keine Verbindung.
     */
    public static function knownHostsLine(string $url): ?string
    {
        $teile = parse_url($url) ?: [];
        $schluessel = self::hostkey((self::abfrage((string) ($teile['query'] ?? '')) ?? [])['hostkey'] ?? '');
        if ($schluessel === null || !isset($teile['host'])) {
            return null;
        }

        $host = strtolower((string) $teile['host']);
        $port = (int) ($teile['port'] ?? 22);
        $feld = $port === 22 ? $host : '[' . $host . ']:' . $port;

        return $feld . ' ' . $schluessel[0] . ' ' . $schluessel[1] . "\n";
    }

    private static function sftpHochladen(string $datei, string $url, string $user, string $verschluesselt, string $name): void
    {
        self::sftpBereit();
        $kh = self::knownHostsDatei($url);
        try {
            $curl = self::curl(self::target($url, $name));
            $handle = self::oeffnen($datei);
            try {
                curl_setopt_array($curl, self::sftpOptionen($user, $verschluesselt, $kh) + [
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $handle,
                    CURLOPT_INFILESIZE => (int) filesize($datei),
                    CURLOPT_TIMEOUT => 1800,
                ]);

                $ok = curl_exec($curl);
                $fehler = curl_error($curl);
            } finally {
                curl_close($curl);
                fclose($handle);
            }
        } finally {
            @unlink($kh);
        }

        if ($ok === false) {
            throw new RuntimeException('Hochladen fehlgeschlagen: ' . ($fehler !== '' ? $fehler : 'unbekannter Fehler'));
        }
    }

    private static function sftpLoeschen(string $url, string $user, string $verschluesselt, string $name): void
    {
        self::sftpBereit();
        $kh = self::knownHostsDatei($url);
        try {
            $curl = self::curl(self::target($url, ''));
            $pfad = rtrim((string) (((parse_url($url) ?: [])['path'] ?? '')), '/');
            try {
                // Nur ein Befehl ohne Übertragung. Der Name kommt aus BackupManager::isValidFilename().
                curl_setopt_array($curl, self::sftpOptionen($user, $verschluesselt, $kh) + [
                    CURLOPT_NOBODY => true,
                    CURLOPT_QUOTE => ['rm ' . $pfad . '/' . $name],
                ]);
                curl_exec($curl);
            } finally {
                curl_close($curl);
            }
        } finally {
            @unlink($kh);
        }
    }

    /** @return array<int, mixed> */
    private static function sftpOptionen(string $user, string $verschluesselt, string $kh): array
    {
        return [
            CURLOPT_USERPWD => $user . ':' . Crypto::decrypt($verschluesselt),
            CURLOPT_SSH_KNOWNHOSTS => $kh,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_RETURNTRANSFER => true,
        ];
    }

    private static function sftpBereit(): void
    {
        if (!function_exists('curl_init') || !in_array('sftp', (array) (curl_version()['protocols'] ?? []), true)) {
            throw new RuntimeException(t('msg.die_php_erweiterung_curl_ist_ohne_sftp_unt'));
        }
    }

    /** Schreibt den Host-Schlüssel in eine Datei, die nur der Besitzer lesen darf. Der Aufrufer löscht sie. */
    private static function knownHostsDatei(string $url): string
    {
        $zeile = self::knownHostsLine($url);
        if ($zeile === null) {
            throw new RuntimeException(t('msg.der_host_schluessel_fehlt_oder_ist_unguelt'));
        }

        $datei = tempnam(sys_get_temp_dir(), 'svkh');
        if ($datei === false) {
            throw new RuntimeException(t('msg.die_host_schluessel_datei_liess_sich_nicht'));
        }
        chmod($datei, 0600);
        file_put_contents($datei, $zeile, LOCK_EX);

        return $datei;
    }

    /** @return array{0: string, 1: string}|null Typ und Schlüssel, sonst null. */
    private static function hostkey(string $wert): ?array
    {
        if (preg_match('/^(ssh-ed25519|ecdsa-sha2-nistp(?:256|384|521)):([A-Za-z0-9+\/]{40,400}={0,2})$/', $wert, $treffer) !== 1) {
            return null;
        }

        return [$treffer[1], $treffer[2]];
    }

    /**
     * Abfrageteile ohne URL-Dekodierung, damit Base64-Zeichen wie + unverändert bleiben.
     * Null bei doppelten oder unvollständigen Teilen.
     *
     * @return array<string, string>|null
     */
    private static function abfrage(string $query): ?array
    {
        if ($query === '') {
            return [];
        }

        $ergebnis = [];
        foreach (explode('&', $query) as $paar) {
            $teile = explode('=', $paar, 2);
            if (count($teile) !== 2 || $teile[0] === '' || array_key_exists($teile[0], $ergebnis)) {
                return null;
            }
            $ergebnis[$teile[0]] = $teile[1];
        }

        return $ergebnis;
    }

    // --- S3 ------------------------------------------------------------------

    /**
     * Eine signierte Anfrage an den S3-Endpunkt. Ein Upload trägt die Datei, ein Löschen keinen Inhalt.
     * Fehler kommen als Ausnahme, mit dem Statuscode des Speichers.
     */
    private static function s3Senden(string $methode, string $url, string $keyId, string $verschluesselt, string $name, ?string $datei): void
    {
        parse_str((string) ((parse_url($url) ?: [])['query'] ?? ''), $abfrage);

        $ziel = self::target($url, $name);
        $zielTeile = parse_url($ziel) ?: [];
        $host = (string) ($zielTeile['host'] ?? '');
        $port = isset($zielTeile['port']) ? ':' . (int) $zielTeile['port'] : '';
        // Der Pfad aus der Zieladresse ist schon kodiert; so stimmt er mit der Signatur überein.
        $pfad = (string) ($zielTeile['path'] ?? '/');

        $kopf = SigV4::sign(
            $methode,
            $host . $port,
            $pfad,
            '',
            (string) ($abfrage['region'] ?? ''),
            $keyId,
            Crypto::decrypt($verschluesselt),
            $datei !== null ? self::UNSIGNED : self::EMPTY_SHA256,
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        );

        $zeilen = [];
        foreach ($kopf as $feld => $wert) {
            if ($feld !== 'host') {
                $zeilen[] = $feld . ': ' . $wert;
            }
        }

        $curl = self::curl($ziel);
        $handle = $datei !== null ? self::oeffnen($datei) : null;
        try {
            $optionen = [
                CURLOPT_CUSTOMREQUEST => $methode,
                CURLOPT_HTTPHEADER => $zeilen,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 20,
                CURLOPT_TIMEOUT => 1800,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
            ];
            if ($handle !== null) {
                $optionen += [
                    CURLOPT_UPLOAD => true,
                    CURLOPT_INFILE => $handle,
                    CURLOPT_INFILESIZE => (int) filesize((string) $datei),
                ];
            }

            curl_setopt_array($curl, $optionen);
            $antwort = curl_exec($curl);
            $fehler = curl_error($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        } finally {
            curl_close($curl);
            if ($handle !== null) {
                fclose($handle);
            }
        }

        if ($antwort === false) {
            throw new RuntimeException(t('msg.verbindung_fehlgeschlagen', ['v1' => ($fehler !== '' ? $fehler : 'unbekannter Fehler')]));
        }

        if ($status < 200 || $status > 299) {
            $text = trim(mb_substr(preg_replace('/\s+/', ' ', (string) $antwort) ?? '', 0, 200));
            throw new RuntimeException(t('msg.der_speicher_antwortet_mit', ['v1' => $status, 'v2' => ($text !== '' ? ': ' . $text : '')]));
        }
    }

    // --- Hilfen --------------------------------------------------------------

    private static function schema(string $url): string
    {
        return strtolower((string) ((parse_url($url) ?: [])['scheme'] ?? ''));
    }

    /** Benutzer: bei FTP ein Name, bei S3 eine Access-Key-ID aus Buchstaben und Ziffern. */
    private static function benutzerProblem(string $user, bool $schluessel): ?string
    {
        if ($schluessel) {
            return preg_match('/^[A-Za-z0-9]{8,128}$/', $user) === 1 ? null : 'backup.remote_invalid';
        }

        return ($user !== '' && strlen($user) <= 100 && strpbrk($user, "\0\n\r\t:") === false)
            ? null
            : 'backup.remote_invalid';
    }

    private static function curl(string $url)
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException(t('msg.die_php_erweiterung_curl_fehlt'));
        }

        return curl_init($url);
    }

    /** @return resource */
    private static function oeffnen(string $datei)
    {
        $handle = @fopen($datei, 'rb');
        if ($handle === false) {
            throw new RuntimeException(t('msg.die_sicherung_liess_sich_nicht_oeffnen'));
        }

        return $handle;
    }
}
