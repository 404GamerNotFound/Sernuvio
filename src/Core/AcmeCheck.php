<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

final class AcmeCheck
{
    public const PATH = '/.well-known/acme-challenge';

    public static function names(array $website): array
    {
        $domain = (string) $website['domain'];

        return array_merge([$domain], Hosting::parseAliases((string) $website['aliases'], $domain));
    }

    public static function webroot(array $website): string
    {
        return SiteIsolation::enabled($website) ? SiteIsolation::acmeRoot($website) : (string) $website['document_root'];
    }

    /**
     * Die Verzeichnisse, unterhalb derer certbot arbeiten darf.
     *
     * Mehrere, durch Komma getrennt: ein Server muss seine Webseiten nicht
     * alle unter einem Dach haben. Der Eintrag in cert.conf hat Vorrang, weil
     * der privilegierte Helfer ihn liest — stünde hier etwas anderes, würde
     * die Prüfung durchgehen und das Ausstellen später scheitern.
     *
     * @return list<string>
     */
    public static function bases(): array
    {
        $config = @parse_ini_file('/etc/sernuvio/cert.conf', false, INI_SCANNER_RAW);
        $roh = (string) ($config['webroot_base'] ?? App::config('hosting.vhost_root', '/var/www/vhosts'));

        $pfade = [];
        foreach (explode(',', $roh) as $eintrag) {
            $eintrag = rtrim(trim($eintrag), '/');

            if ($eintrag !== '') {
                $pfade[] = $eintrag;
            }
        }

        return $pfade;
    }

    public static function rootAllowed(string $path): bool
    {
        $root = realpath($path);

        if (!Hosting::isValidPath($path) || $root === false || !is_dir($root)) {
            return false;
        }

        // Das aufgelöste Verzeichnis wird geprüft, nicht das angegebene: bei
        // einer Release-Struktur ist das Dokumentenverzeichnis ein Symlink,
        // und certbot schreibt am Ende in das Ziel.
        foreach (self::bases() as $basis) {
            $aufgeloest = realpath($basis);

            if ($aufgeloest !== false && str_starts_with($root, rtrim($aufgeloest, '/') . '/')) {
                return true;
            }
        }

        return $root === $path
            && preg_match('#^/var/lib/sernuvio/site-acme/svs_[a-f0-9]{20}$#D', $path) === 1;
    }

    /** @return list<array{host: string, address: string, status: string, code: int}> */
    public function run(array $website): array
    {
        $path = self::webroot($website);
        if (!self::rootAllowed($path)) {
            // Mit den beteiligten Pfaden: ohne sie ist die Meldung eine
            // Sackgasse, mit ihnen eine Aufgabe von einer Minute.
            throw new RuntimeException(t('cert.check_root') . ' ' . t('cert.check_root_detail', [
                'path' => (string) (realpath($path) ?: $path),
                'bases' => implode(', ', self::bases()),
            ]));
        }
        if (!extension_loaded('curl')) {
            throw new RuntimeException(t('cert.check_curl'));
        }

        $root = (string) realpath($path);
        $token = 'sernuvio-' . bin2hex(random_bytes(18));
        $value = bin2hex(random_bytes(24));
        $aufraeumen = $this->place($website, $path, $root, $token, $value);
        try {

            $checks = [];
            $deadline = microtime(true) + 16;
            foreach (self::names($website) as $host) {
                if (!Hosting::isValidHostname($host)) {
                    $checks[] = self::result($host, '', 'dns');
                    continue;
                }
                $records = microtime(true) < $deadline ? @dns_get_record($host, DNS_A | DNS_AAAA) : false;
                $addresses = [];
                foreach ($records ?: [] as $record) {
                    $address = $record['ip'] ?? $record['ipv6'] ?? null;
                    if (is_string($address)) {
                        $addresses[$address] = true;
                    }
                }
                if ($addresses === []) {
                    $checks[] = self::result($host, '', microtime(true) < $deadline ? 'dns' : 'timeout');
                }
                foreach (array_keys($addresses) as $address) {
                    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                        $checks[] = self::result($host, $address, 'private');
                    } elseif (microtime(true) >= $deadline) {
                        $checks[] = self::result($host, $address, 'timeout');
                    } else {
                        $checks[] = $this->probe($host, $address, $token, $value);
                    }
                }
            }

            return $checks;
        } finally {
            $aufraeumen();
        }
    }

    /**
     * Legt die Prüfdatei an und liefert, was sie wieder entfernt.
     *
     * Zuerst als Benutzer der Oberfläche. Darf der dort nicht schreiben — eine Bestandswebseite
     * gehört etwa ihrem eigenen Systembenutzer —, legt der Zertifikatshelfer sie als root an,
     * genau wie certbot später. Vorher scheiterte die Prüfung in diesem Fall, obwohl die
     * Ausstellung geklappt hätte, und die Ausstellung setzt eine bestandene Prüfung voraus.
     */
    private function place(array $website, string $path, string $root, string $token, string $value): \Closure
    {
        $directory = $root;
        $grund = null;
        foreach (['.well-known', 'acme-challenge'] as $part) {
            $directory .= '/' . $part;
            if (is_link($directory)) {
                // Auch certbot schreibt dort nicht hinein; daran ändert der Helfer nichts
                throw new RuntimeException(t('cert.check_permissions') . ' ' . t('cert.check_symlink', [
                    'path' => $directory, 'target' => (string) (realpath($directory) ?: readlink($directory)),
                ]));
            }
            if (!is_dir($directory) && !@mkdir($directory, 0755)) {
                $grund ??= dirname($directory);
                break;
            }
        }

        if ($grund === null) {
            $datei = $directory . '/' . $token;
            $griff = @fopen($datei, 'xb');
            if ($griff !== false) {
                $ok = fwrite($griff, $value) === strlen($value);
                fclose($griff);
                if ($ok && @chmod($datei, 0644)) {
                    return static function () use ($datei): void {
                        @unlink($datei);
                    };
                }
                @unlink($datei);
            }
            $grund = $directory;
        }

        // Als root über den Helfer
        $domain = (string) $website['domain'];
        $helfer = new CertManager();
        try {
            $helfer->probeFile('probe', $domain, $path, $token, $value);
        } catch (RuntimeException $fehler) {
            throw new RuntimeException(t('cert.check_permissions') . ' ' . self::describe($grund)
                . ' ' . t('cert.check_helper_failed', ['message' => $fehler->getMessage()]));
        }

        return static function () use ($helfer, $domain, $path, $token): void {
            try {
                $helfer->probeFile('unprobe', $domain, $path, $token);
            } catch (RuntimeException) {
                // Eine liegengebliebene Prüfdatei schadet nicht: zufälliger Name, nur eine Zufallszahl darin
            }
        };
    }

    /** Wem der Ordner gehört und wer gerade schreiben wollte, für die Fehlermeldung. */
    private static function describe(string $pfad): string
    {
        $benutzer = static function (int|false $id): string {
            if ($id === false) {
                return '?';
            }
            $eintrag = function_exists('posix_getpwuid') ? posix_getpwuid($id) : false;

            return is_array($eintrag) ? (string) $eintrag['name'] : (string) $id;
        };
        $gruppe = static function (int|false $id): string {
            if ($id === false) {
                return '?';
            }
            $eintrag = function_exists('posix_getgrgid') ? posix_getgrgid($id) : false;

            return is_array($eintrag) ? (string) $eintrag['name'] : (string) $id;
        };
        $ich = function_exists('posix_geteuid') ? $benutzer(posix_geteuid()) : '?';
        $rechte = @fileperms($pfad);

        return t('cert.check_owner', [
            'path' => $pfad,
            'owner' => $benutzer(@fileowner($pfad)) . ':' . $gruppe(@filegroup($pfad)),
            'mode' => $rechte === false ? '?' : sprintf('%04o', $rechte & 07777),
            'user' => $ich,
        ]);
    }

    /** Bestanden, wenn jeder Name die Prüfdatei liefert, direkt oder über Umleitungen wie bei Let's Encrypt. */
    public static function passed(array $checks): bool
    {
        if ($checks === []) {
            return false;
        }
        foreach ($checks as $check) {
            if (!in_array($check['status'] ?? '', ['ok', 'ok_redirect'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function result(string $host, string $address, string $status, int $code = 0, string $location = '', string $reason = ''): array
    {
        return compact('host', 'address', 'status', 'code', 'location', 'reason');
    }

    /** Höchstens so viele Umleitungen folgt auch Let's Encrypt. */
    public const MAX_REDIRECTS = 10;

    /**
     * Ruft die Prüfdatei ab und folgt Umleitungen so, wie Let's Encrypt es tut: höchstens zehn,
     * nur http und https, nur die Ports 80 und 443, nur zu Hostnamen mit öffentlicher Adresse,
     * bei https ohne Prüfung des Zertifikats. Vorher galt jede Umleitung als Fehler, obwohl die
     * übliche Umleitung von http auf https die Ausstellung gar nicht verhindert.
     */
    private function probe(string $host, string $address, string $token, string $value): array
    {
        $url = 'http://' . $host . self::PATH . '/' . $token;
        $ziel = $address;
        $umgeleitet = false;

        for ($schritt = 0; $schritt <= self::MAX_REDIRECTS; $schritt++) {
            $antwort = $this->fetch($url, $ziel);
            $code = $antwort['code'];

            if ($code >= 300 && $code < 400) {
                $naechste = self::redirectTarget($url, $antwort['location']);
                if ($naechste === null) {
                    return self::result($host, $address, 'redirect', $code, $antwort['location'], 'target');
                }
                $neuerHost = (string) parse_url($naechste, PHP_URL_HOST);
                $ziel = self::publicAddress($neuerHost);
                if ($ziel === null) {
                    return self::result($host, $address, 'redirect', $code, $naechste, 'dns');
                }
                $url = $naechste;
                $umgeleitet = true;
                continue;
            }

            $fehler = match (true) {
                $code === 0 => 'connection',
                $code !== 200 => 'http',
                !$antwort['ok'] || !hash_equals($value, $antwort['body']) => 'content',
                default => null,
            };
            if ($fehler === null) {
                return self::result($host, $address, $umgeleitet ? 'ok_redirect' : 'ok', $code, $umgeleitet ? $url : '');
            }
            // Am Ende einer Umleitung: sagen, wohin sie ging und was dort schiefging
            return $umgeleitet
                ? self::result($host, $address, 'redirect', $code, $url, $fehler)
                : self::result($host, $address, $fehler, $code);
        }

        return self::result($host, $address, 'redirect', 0, $url, 'loop');
    }

    /**
     * Wohin eine Umleitung führt, als vollständige Adresse. Null, wenn Let's Encrypt ihr nicht folgen würde.
     */
    public static function redirectTarget(string $aktuell, string $location): ?string
    {
        $location = trim($location);
        if ($location === '' || preg_match('/[\x00-\x20\x7f]/', $location) === 1) {
            return null;
        }
        $basis = parse_url($aktuell);
        if (str_starts_with($location, '//')) {
            $location = ($basis['scheme'] ?? 'http') . ':' . $location;
        } elseif (str_starts_with($location, '/')) {
            $location = ($basis['scheme'] ?? 'http') . '://' . ($basis['host'] ?? '') . (isset($basis['port']) ? ':' . $basis['port'] : '') . $location;
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location) !== 1) {
            return null;
        }

        $teile = parse_url($location);
        $schema = strtolower((string) ($teile['scheme'] ?? ''));
        $host = strtolower((string) ($teile['host'] ?? ''));
        $port = $teile['port'] ?? null;
        // Zu IP-Adressen folgt Let's Encrypt nicht, nur zu Namen
        if (!in_array($schema, ['http', 'https'], true) || !Hosting::isValidHostname($host)
            || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || isset($teile['user']) || isset($teile['pass'])
            || ($port !== null && !in_array((int) $port, [80, 443], true))) {
            return null;
        }

        return $schema . '://' . $host . ($port !== null ? ':' . (int) $port : '') . ($teile['path'] ?? '/')
            . (isset($teile['query']) ? '?' . $teile['query'] : '');
    }

    /** Erste öffentliche Adresse eines Hostnamens, oder null. Nie eine interne: sonst fragte der Server sich selbst ab. */
    private static function publicAddress(string $host): ?string
    {
        foreach ((@dns_get_record($host, DNS_A | DNS_AAAA) ?: []) as $eintrag) {
            $adresse = $eintrag['ip'] ?? $eintrag['ipv6'] ?? null;
            if (is_string($adresse) && filter_var($adresse, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false) {
                return $adresse;
            }
        }

        return null;
    }

    /** @return array{code: int, body: string, location: string, ok: bool} */
    private function fetch(string $url, string $address): array
    {
        $teile = parse_url($url);
        $host = (string) ($teile['host'] ?? '');
        $https = ($teile['scheme'] ?? '') === 'https';
        $port = (int) ($teile['port'] ?? ($https ? 443 : 80));
        $ziel = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $body = '';
        $location = '';

        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ziel],
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            // Wie Let's Encrypt beim Folgen auf https: das Zertifikat zählt hier nicht
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS => 2500,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $zeile) use (&$location): int {
                if (stripos($zeile, 'location:') === 0) {
                    $location = trim(substr($zeile, 9));
                }

                return strlen($zeile);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
                if (strlen($body) + strlen($bytes) > 512) {
                    return 0;
                }
                $body .= $bytes;

                return strlen($bytes);
            },
        ]);
        $ok = curl_exec($curl);

        return ['code' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'body' => $body,
            'location' => $location, 'ok' => $ok === true];
    }
}
