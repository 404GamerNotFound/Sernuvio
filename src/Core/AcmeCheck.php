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
        $directory = $root;
        foreach (['.well-known', 'acme-challenge'] as $part) {
            $directory .= '/' . $part;
            if ((!is_dir($directory) && !@mkdir($directory, 0755)) || realpath($directory) !== $directory) {
                throw new RuntimeException(t('cert.check_permissions'));
            }
        }

        $token = 'sernuvio-' . bin2hex(random_bytes(18));
        $value = bin2hex(random_bytes(24));
        $file = @fopen($directory . '/' . $token, 'xb');
        if ($file === false) {
            throw new RuntimeException(t('cert.check_permissions'));
        }
        try {
            try {
                if (fwrite($file, $value) !== strlen($value) || !@chmod($directory . '/' . $token, 0644)) {
                    throw new RuntimeException(t('cert.check_permissions'));
                }
            } finally {
                fclose($file);
            }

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
            @unlink($directory . '/' . $token);
        }
    }

    public static function passed(array $checks): bool
    {
        return $checks !== [] && array_column($checks, 'status') === array_fill(0, count($checks), 'ok');
    }

    private static function result(string $host, string $address, string $status, int $code = 0): array
    {
        return compact('host', 'address', 'status', 'code');
    }

    private function probe(string $host, string $address, string $token, string $value): array
    {
        $curl = curl_init('http://' . $host . self::PATH . '/' . $token);
        $target = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $body = '';
        curl_setopt_array($curl, [
            CURLOPT_RESOLVE => [$host . ':80:' . $target],
            CURLOPT_PROXY => '',
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS => 2500,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $bytes) use (&$body): int {
                if (strlen($body) + strlen($bytes) > 512) {
                    return 0;
                }
                $body .= $bytes;

                return strlen($bytes);
            },
        ]);
        $ok = curl_exec($curl);
        $code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return self::result($host, $address, match (true) {
            $code === 0 => 'connection',
            $code >= 300 && $code < 400 => 'redirect',
            $code !== 200 => 'http',
            $ok !== true || !hash_equals($value, $body) => 'content',
            default => 'ok',
        }, $code);
    }
}
