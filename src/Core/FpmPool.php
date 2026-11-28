<?php

declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * Eigener PHP-FPM-Pool für eine Webseite, die nicht isoliert ist. Der Pool läuft im
 * gemeinsamen PHP-FPM-Dienst als Webserver-Benutzer, bekommt aber einen eigenen
 * Socket, eigene Prozessgrenzen und ein eigenes open_basedir. Die Datei schreibt
 * der Root-Helfer sernuvio-fpm-pool; diese Klasse baut nur den Inhalt.
 */
final class FpmPool
{
    public const HELPER = 'sernuvio-fpm-pool';
    public const SOCKET_DIR = '/run/php';

    /** Erlaubte Zeilen im Pool. Der Helfer hat dieselbe Liste. */
    private const ERLAUBT = [
        'user' => 'web',
        'group' => 'web',
        'listen' => '#^/run/php/sernuvio-[a-f0-9]{20}\.sock$#D',
        'listen.owner' => 'web',
        'listen.group' => 'web',
        'listen.mode' => '#^0[0-7]{3}$#D',
        'pm' => '#^(ondemand|dynamic|static)$#D',
        'pm.max_children' => '#^[1-9][0-9]?$#D',
        'pm.process_idle_timeout' => '#^[0-9]{1,4}s$#D',
        'pm.max_requests' => '#^[0-9]{1,6}$#D',
        'clear_env' => '#^(yes|no)$#D',
        'security.limit_extensions' => '#^\.php$#D',
        'chdir' => '#^/(?!.*\.\.)[A-Za-z0-9._/-]{1,250}$#D',
        'php_admin_value[open_basedir]' => '#^[A-Za-z0-9._/:-]{1,500}$#D',
        'php_admin_value[upload_tmp_dir]' => '#^/tmp$#D',
    ];

    public static function name(array $site): string
    {
        return 'sernuvio-' . substr(hash('sha256', $site['id'] . ':' . $site['domain']), 0, 20);
    }

    public static function socket(array $site): string
    {
        return self::SOCKET_DIR . '/' . self::name($site) . '.sock';
    }

    /** Ein Pool gilt nur für nicht isolierte Webseiten; isolierte haben ihren eigenen Dienst. */
    public static function enabled(array $site): bool
    {
        return (int) ($site['fpm_pool'] ?? 0) === 1 && !SiteIsolation::enabled($site);
    }

    /** Die Zeile, die der Helfer ohnehin prüft, damit die Anwendung nie etwas Ungültiges schickt. */
    public static function check(string $config, string $name, string $webUser): ?string
    {
        if (strlen($config) > 4096 || preg_match('/[\x00\r]/', $config) === 1) {
            return t('fpm.invalid_config');
        }

        $zeilen = explode("\n", $config);
        // Kommentare und Leerzeilen dürfen vor dem Abschnitt stehen
        while ($zeilen !== [] && (trim($zeilen[0]) === '' || str_starts_with(trim($zeilen[0]), ';'))) {
            array_shift($zeilen);
        }
        $kopf = trim((string) array_shift($zeilen));
        if ($kopf !== '[' . $name . ']') {
            return t('fpm.invalid_config');
        }

        foreach ($zeilen as $zeile) {
            $zeile = trim($zeile);
            if ($zeile === '' || str_starts_with($zeile, ';')) {
                continue;
            }
            if (preg_match('/^([a-z_.]+(?:\[[a-z_]+\])?)\s*=\s*(.*)$/', $zeile, $m) !== 1
                || !array_key_exists($m[1], self::ERLAUBT)) {
                return t('fpm.invalid_config');
            }
            $regel = self::ERLAUBT[$m[1]];
            $wert = trim($m[2]);
            $ok = $regel === 'web' ? $wert === $webUser : preg_match($regel, $wert) === 1;
            if (!$ok) {
                return t('fpm.invalid_config');
            }
        }

        return null;
    }

    /** Inhalt der Pool-Datei. Alle Werte stammen aus der Webseite oder der Konfiguration. */
    public static function config(array $site, string $webUser, int $kinder): string
    {
        $name = self::name($site);
        $docroot = rtrim((string) $site['document_root'], '/');

        return implode("\n", [
            '; Von Sernuvio geschrieben. Nicht von Hand ändern.',
            '[' . $name . ']',
            'user = ' . $webUser,
            'group = ' . $webUser,
            'listen = ' . self::socket($site),
            'listen.owner = ' . $webUser,
            'listen.group = ' . $webUser,
            'listen.mode = 0660',
            'pm = ondemand',
            'pm.max_children = ' . max(1, min(99, $kinder)),
            'pm.process_idle_timeout = 10s',
            'pm.max_requests = 500',
            'clear_env = no',
            'security.limit_extensions = .php',
            'chdir = ' . $docroot,
            'php_admin_value[open_basedir] = ' . $docroot . '/:/tmp/',
            'php_admin_value[upload_tmp_dir] = /tmp',
            '',
        ]);
    }

    /**
     * Schreibt oder entfernt den Pool über den Helfer. Gibt den Fehler zurück, statt ihn
     * zu werfen, damit der Aufrufer die Einstellung nicht speichert.
     */
    public static function apply(array $site): ?string
    {
        try {
            if (self::enabled($site)) {
                $version = Hosting::phpVersion((string) ($site['php_version'] ?? ''));
                if ($version === '') {
                    throw new RuntimeException(t('fpm.no_version'));
                }
                $webUser = Hosting::webGroup();
                $kinder = (int) App::config('hosting.fpm_pool_children', 5);
                $config = self::config($site, $webUser, $kinder);
                $fehler = self::check($config, self::name($site), $webUser);
                if ($fehler !== null) {
                    throw new RuntimeException($fehler);
                }
                self::run(['action' => 'write', 'pool' => self::name($site), 'version' => $version, 'config' => $config]);
            } else {
                self::run(['action' => 'remove', 'pool' => self::name($site)]);
            }

            return null;
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /** @param array<string, mixed> $request */
    private static function run(array $request): void
    {
        $process = proc_open(
            ['sudo', '-n', '/usr/local/sbin/' . self::HELPER],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException(t('fpm.helper_unavailable'));
        }
        fwrite($pipes[0], json_encode($request, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $ausgabe = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);

        if (proc_close($process) !== 0) {
            throw new RuntimeException(t('fpm.failed') . ' ' . $ausgabe);
        }
    }
}
