<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Einstellungen aus config/app.php, die sich in der Oberfläche ändern lassen.
 *
 * Die Datei bleibt die Vorgabe. In panel_settings stehen nur Abweichungen
 * (`option.<schlüssel>`); App::init() legt sie über die Datei, damit gelten sie
 * für Oberfläche, Planer und Arbeiter gleichermaßen.
 *
 * WAS HIER NICHT STEHT, FEHLT ABSICHTLICH: Pfade, Befehle, Programme, Benutzer,
 * Zugangsdaten und Schalter, die einen Schutz aufheben (trust_forwarded_for,
 * allow_plain, csp, no_sandbox …). Über sie käme ein übernommenes Admin-Konto
 * vom Panel auf den Server. Neue Einträge deshalb nur mit fester Form: Schalter,
 * begrenzte Zahl, Auswahl, Hostname, Adresse.
 *
 * Jeder Wert wird beim Speichern und beim Laden geprüft. Ein von Hand
 * verfälschter Eintrag in der Datenbank gilt als nicht vorhanden.
 */
final class PanelOptions
{
    public const PREFIX = 'option.';

    /**
     * Bereich → Schlüssel → Form. `default` muss der Vorgabe im Code entsprechen
     * (ein Test vergleicht sie mit config/app.php). `env` sperrt das Feld, wenn
     * die Umgebungsvariable gesetzt ist. `hint` heißt: es gibt einen Hilfetext.
     * `scale` ist der Faktor zwischen Anzeige und gespeichertem Wert.
     */
    public const GROUPS = [
        'general' => [
            'name' => ['type' => 'name', 'default' => 'Sernuvio', 'hint' => true],
            'url' => ['type' => 'origin', 'default' => '', 'hint' => true],
            'timezone' => ['type' => 'timezone', 'default' => 'Europe/Berlin'],
            'cron.timezone' => ['type' => 'timezone', 'default' => '', 'empty' => true, 'env' => 'SERNUVIO_TIMEZONE', 'hint' => true],
            'usage_report.enabled' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'audit.keep_days' => ['type' => 'int', 'default' => 365, 'min' => 30, 'max' => 3650, 'unit' => 'days'],
        ],
        'login' => [
            'auth.min_password_length' => ['type' => 'int', 'default' => 10, 'min' => 8, 'max' => 64, 'unit' => 'chars'],
            'auth.max_per_account' => ['type' => 'int', 'default' => 5, 'min' => 3, 'max' => 50],
            'auth.max_per_ip' => ['type' => 'int', 'default' => 20, 'min' => 5, 'max' => 500],
            'auth.window_minutes' => ['type' => 'int', 'default' => 15, 'min' => 5, 'max' => 1440, 'unit' => 'minutes', 'hint' => true],
            'auth.session_idle_minutes' => ['type' => 'int', 'default' => 720, 'min' => 5, 'max' => 10080, 'unit' => 'minutes'],
            'auth.session_max_days' => ['type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'unit' => 'days'],
            'auth.app_login' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'auth.app_token_days' => ['type' => 'int', 'default' => 90, 'min' => 1, 'max' => 365, 'unit' => 'days'],
            'auth.cookie_secure' => ['type' => 'choice', 'default' => 'auto', 'values' => ['auto', 'always'], 'cast' => ['always' => true], 'hint' => true],
            'security.hsts_seconds' => ['type' => 'choice', 'default' => 0, 'values' => ['0', '86400', '15552000', '31536000'], 'cast' => 'int', 'hint' => true],
        ],
        'backups' => [
            'backups.hour' => ['type' => 'int', 'default' => 3, 'min' => 0, 'max' => 23, 'unit' => 'hour', 'hint' => true],
            'backups.keep' => ['type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'hint' => true],
            'backups.exclude' => ['type' => 'names', 'default' => ['node_modules', '.cache'], 'hint' => true],
            'backups.timeout' => ['type' => 'int', 'default' => 1800, 'min' => 60, 'max' => 86400, 'unit' => 'seconds'],
            'backups.keep_jobs' => ['type' => 'int', 'default' => 20, 'min' => 5, 'max' => 500],
        ],
        'updates' => [
            'update.panel_auto' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'update.panel_auto_hour' => ['type' => 'int', 'default' => 5, 'min' => 0, 'max' => 23, 'unit' => 'hour'],
            'update.schedule' => ['type' => 'choice', 'default' => '', 'values' => ['', 'daily', 'weekly'], 'hint' => true],
            'update.schedule_weekday' => ['type' => 'choice', 'default' => 7, 'values' => ['1', '2', '3', '4', '5', '6', '7'], 'cast' => 'int'],
            'update.schedule_hour' => ['type' => 'int', 'default' => 4, 'min' => 0, 'max' => 23, 'unit' => 'hour'],
            'update.keep_runs' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 500],
            'php.auto_install' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'php.min_version' => ['type' => 'version', 'default' => '8.1', 'empty' => true, 'hint' => true],
            'wordpress.auto_update_hour' => ['type' => 'int', 'default' => 3, 'min' => 0, 'max' => 23, 'unit' => 'hour'],
            'wordpress.vulndb_hour' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 23, 'unit' => 'hour'],
            'malware.auto_scan_hour' => ['type' => 'int', 'default' => 4, 'min' => 0, 'max' => 23, 'unit' => 'hour'],
        ],
        'mail' => [
            'mail.send_limit' => ['type' => 'int', 'default' => 200, 'min' => 0, 'max' => 100000, 'hint' => true],
            'mail.web_limit' => ['type' => 'int', 'default' => 200, 'min' => 0, 'max' => 100000, 'hint' => true],
        ],
        'tasks' => [
            'cron.timeout' => ['type' => 'int', 'default' => 300, 'min' => 10, 'max' => 3600, 'unit' => 'seconds'],
            'cron.max_tasks_per_website' => ['type' => 'int', 'default' => 50, 'min' => 1, 'max' => 500],
            'cron.keep_runs' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 500],
            'cron.max_output_bytes' => ['type' => 'int', 'default' => 65536, 'min' => 1024, 'max' => 1048576, 'scale' => 1024, 'unit' => 'kb'],
            'cron.catch_up_minutes' => ['type' => 'int', 'default' => 30, 'min' => 0, 'max' => 1440, 'unit' => 'minutes', 'hint' => true],
            'cron.stale_after_minutes' => ['type' => 'int', 'default' => 60, 'min' => 5, 'max' => 1440, 'unit' => 'minutes'],
            'cron.heartbeat_warn_minutes' => ['type' => 'int', 'default' => 15, 'min' => 2, 'max' => 1440, 'unit' => 'minutes'],
            'git.job_timeout' => ['type' => 'int', 'default' => 600, 'min' => 30, 'max' => 7200, 'unit' => 'seconds'],
            'git.log_limit' => ['type' => 'int', 'default' => 15, 'min' => 5, 'max' => 200],
        ],
        'monitoring' => [
            'monitor.sample_minutes' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 60, 'unit' => 'minutes'],
            'monitor.keep_days' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365, 'unit' => 'days'],
            'monitor.keep_traffic_days' => ['type' => 'int', 'default' => 400, 'min' => 31, 'max' => 3650, 'unit' => 'days'],
            'quotas.measure_after_minutes' => ['type' => 'int', 'default' => 60, 'min' => 10, 'max' => 10080, 'unit' => 'minutes'],
            'ssl.warn_days' => ['type' => 'int', 'default' => 21, 'min' => 3, 'max' => 60, 'unit' => 'days', 'hint' => true],
            'notices.customers' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'screenshots.auto_refresh' => ['type' => 'bool', 'default' => true],
            'screenshots.max_age_days' => ['type' => 'int', 'default' => 7, 'min' => 1, 'max' => 365, 'unit' => 'days'],
            'screenshots.retry_after_minutes' => ['type' => 'int', 'default' => 60, 'min' => 5, 'max' => 10080, 'unit' => 'minutes'],
            'screenshots.wait_ms' => ['type' => 'int', 'default' => 4000, 'min' => 0, 'max' => 20000, 'scale' => 1000, 'unit' => 'seconds'],
        ],
        'hosting' => [
            'hosting.default_php_version' => ['type' => 'version', 'default' => '', 'empty' => true, 'env' => 'SERNUVIO_DEFAULT_PHP_VERSION', 'hint' => true],
            'hosting.fpm_pool_children' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 99, 'hint' => true],
            'hosting.allow_custom_docroot' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'hosting.access_host' => ['type' => 'host', 'default' => '', 'env' => 'SERNUVIO_ACCESS_HOST', 'hint' => true],
            'hosting.ssh_port' => ['type' => 'int', 'default' => 22, 'min' => 1, 'max' => 65535, 'env' => 'SERNUVIO_SSH_PORT', 'hint' => true],
            'hosting.ftp_port' => ['type' => 'int', 'default' => 21, 'min' => 1, 'max' => 65535, 'env' => 'SERNUVIO_FTP_PORT'],
            'ssl.auto' => ['type' => 'bool', 'default' => true, 'hint' => true],
            'files.max_upload_bytes' => ['type' => 'int', 'default' => 33554432, 'min' => 1048576, 'max' => 1073741824, 'scale' => 1048576, 'unit' => 'mb', 'hint' => true],
            'files.max_edit_bytes' => ['type' => 'int', 'default' => 1048576, 'min' => 65536, 'max' => 10485760, 'scale' => 1024, 'unit' => 'kb'],
            'files.max_entries' => ['type' => 'int', 'default' => 2000, 'min' => 100, 'max' => 20000],
            'logs.max_lines' => ['type' => 'int', 'default' => 2000, 'min' => 100, 'max' => 20000],
            'logs.poll_seconds' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 60, 'unit' => 'seconds'],
            'protection.min_password_length' => ['type' => 'int', 'default' => 6, 'min' => 6, 'max' => 64, 'unit' => 'chars'],
            'protection.max_per_website' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 200],
        ],
        'services' => [
            'dns.ipv4' => ['type' => 'ipv4', 'default' => '', 'hint' => true],
            'dns.ipv6' => ['type' => 'ipv6', 'default' => ''],
            'dns.mail_host' => ['type' => 'hostname', 'default' => ''],
            'dns.nameservers' => ['type' => 'hosts', 'default' => []],
            'dns.diagnose_resolver' => ['type' => 'ip', 'default' => '', 'hint' => true],
            'login_server.issuer' => ['type' => 'origin', 'default' => '', 'hint' => true],
            'login_server.support' => ['type' => 'text', 'default' => '', 'hint' => true],
            'login_server.max_redirect_uris' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 50],
            'billing.due_days' => ['type' => 'int', 'default' => 14, 'min' => 1, 'max' => 90, 'unit' => 'days'],
            'billing.number_format' => ['type' => 'invoice', 'default' => 'RE-{year}-{number}', 'hint' => true],
        ],
        'features' => [
            'files.enabled' => ['type' => 'bool', 'default' => true],
            'git.enabled' => ['type' => 'bool', 'default' => true],
            'ssl.enabled' => ['type' => 'bool', 'default' => true],
            'backups.enabled' => ['type' => 'bool', 'default' => true],
            'logs.enabled' => ['type' => 'bool', 'default' => true],
            'monitor.enabled' => ['type' => 'bool', 'default' => true],
            'uptime.enabled' => ['type' => 'bool', 'default' => true],
            'quotas.enabled' => ['type' => 'bool', 'default' => true],
            'protection.enabled' => ['type' => 'bool', 'default' => true],
            'php_settings.enabled' => ['type' => 'bool', 'default' => true],
            'screenshots.enabled' => ['type' => 'bool', 'default' => true],
            'discovery.enabled' => ['type' => 'bool', 'default' => true],
            'update.enabled' => ['type' => 'bool', 'default' => true],
            'login_server.enabled' => ['type' => 'bool', 'default' => true],
            'billing.enabled' => ['type' => 'bool', 'default' => false],
            'cron.enabled' => ['type' => 'bool', 'default' => true, 'hint' => true],
        ],
    ];

    /** @return array<string, mixed>|null */
    public static function anchor(string $key): string
    {
        return 'sv-o-' . str_replace(['.', '_'], '-', $key);
    }

    public static function definition(string $key): ?array
    {
        foreach (self::GROUPS as $felder) {
            if (isset($felder[$key])) {
                return $felder[$key];
            }
        }

        return null;
    }

    /**
     * Legt die gespeicherten Abweichungen über die Werte der Datei.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $stored Inhalt von panel_settings
     * @return array<string, mixed>
     */
    public static function overlay(array $config, array $stored): array
    {
        foreach ($stored as $name => $wert) {
            $name = (string) $name;
            if (!str_starts_with($name, self::PREFIX)) {
                continue;
            }
            $key = substr($name, strlen(self::PREFIX));
            $form = self::definition($key);
            if ($form === null || self::environmentFixed($form) || !self::valid($form, $wert)) {
                continue;
            }
            $ziel = &$config;
            foreach (explode('.', $key) as $teil) {
                // Fehlt der Abschnitt in einer älteren config/app.php, entsteht er hier
                $ziel ??= [];
                if (!is_array($ziel)) {
                    continue 2;
                }
                $ziel = &$ziel[$teil];
            }
            $ziel = self::cast($form, $wert);
            unset($ziel);
        }

        return $config;
    }

    /**
     * Alle Felder eines Bereichs mit Stand und Vorgabe, für die Oberfläche.
     *
     * @return array<string, array{form: array<string, mixed>, value: string, base: string, changed: bool, fixed: string}>
     *         `value` und `base` in Anzeigeform; `fixed` '' | 'env' | 'file'
     */
    public static function fields(string $group): array
    {
        $felder = [];
        foreach (self::GROUPS[$group] ?? [] as $key => $form) {
            $basis = self::base($key, $form);
            $gespeichert = SecuritySettings::all()[self::PREFIX . $key] ?? null;
            $fest = self::environmentFixed($form) ? 'env' : ($basis === null ? 'file' : '');
            $abweichend = $fest === '' && $gespeichert !== null && self::valid($form, $gespeichert);
            $felder[$key] = [
                'form' => $form,
                'value' => self::display($form, $abweichend ? $gespeichert : ($basis ?? '')),
                'base' => self::display($form, $basis ?? ''),
                'changed' => $abweichend,
                'fixed' => $fest,
            ];
        }

        return $felder;
    }

    /**
     * Prüft die Eingaben eines Bereichs, ohne etwas zu speichern.
     *
     * @param array<string, mixed> $input Schlüssel → Text aus dem Formular
     * @return array{values: array<string, string>, invalid: list<string>}
     */
    public static function check(string $group, array $input): array
    {
        $werte = [];
        $falsch = [];
        foreach (self::fields($group) as $key => $feld) {
            if ($feld['fixed'] !== '') {
                continue;
            }
            $roh = $input[$key] ?? ($feld['form']['type'] === 'bool' ? '0' : null);
            // Steht in der Datei ein Wert außerhalb der Grenzen, darf er stehen bleiben
            $wert = is_string($roh) && trim($roh) === $feld['base']
                ? self::base($key, $feld['form'])
                : (is_string($roh) ? self::parse($feld['form'], $roh) : null);
            if ($wert === null) {
                $falsch[] = $key;
            } else {
                $werte[$key] = $wert;
            }
        }

        return ['values' => $werte, 'invalid' => $falsch];
    }

    /**
     * Speichert geprüfte Werte. Was der Vorgabe entspricht, wird nicht
     * gespeichert: so wirkt eine spätere Änderung der Vorgabe weiter.
     *
     * @param array<string, string> $values Schlüssel → gespeicherte Form
     * @return list<string> die geänderten Schlüssel
     */
    public static function save(array $values): array
    {
        $vorher = SecuritySettings::all();
        $setzen = [];
        $entfernen = [];
        foreach ($values as $key => $wert) {
            $form = self::definition($key);
            if ($form === null || self::environmentFixed($form)) {
                continue;
            }
            $name = self::PREFIX . $key;
            if ($wert === self::base($key, $form)) {
                if (isset($vorher[$name])) {
                    $entfernen[] = $name;
                }
            } elseif (self::valid($form, $wert) && ($vorher[$name] ?? null) !== $wert) {
                $setzen[$name] = $wert;
            }
        }
        if ($setzen !== []) {
            SecuritySettings::save($setzen);
        }
        SecuritySettings::remove($entfernen);
        App::reloadOptions();

        return array_map(static fn (string $name): string => substr($name, strlen(self::PREFIX)),
            [...array_keys($setzen), ...$entfernen]);
    }

    /** Zurück auf die Vorgabe. @param list<string> $keys @return list<string> die geänderten Schlüssel */
    public static function reset(array $keys): array
    {
        $vorhanden = array_values(array_filter($keys,
            static fn (string $key): bool => isset(SecuritySettings::all()[self::PREFIX . $key])));
        SecuritySettings::remove(array_map(static fn (string $key): string => self::PREFIX . $key, $vorhanden));
        App::reloadOptions();

        return $vorhanden;
    }

    /** Eingabe aus dem Formular → gespeicherte Form, null bei ungültiger Eingabe. @param array<string, mixed> $form */
    public static function parse(array $form, string $eingabe): ?string
    {
        $wert = trim($eingabe);
        switch ($form['type']) {
            case 'bool':
                $wert = $wert === '' || $wert === '0' ? '0' : '1';
                break;
            case 'int':
                $wert = str_replace(',', '.', $wert);
                if (preg_match('/^\d{1,10}(\.\d{1,3})?$/D', $wert) !== 1) {
                    return null;
                }
                $zahl = (float) $wert * ($form['scale'] ?? 1);
                if ($zahl !== floor($zahl)) {
                    return null;
                }
                $wert = (string) (int) $zahl;
                break;
            case 'names':
            case 'hosts':
                $wert = implode(',', array_unique(preg_split('/[\s,;]+/', $wert, -1, PREG_SPLIT_NO_EMPTY) ?: []));
                break;
            case 'origin':
                $wert = rtrim($wert, '/');
                break;
        }
        if (in_array($form['type'], ['origin', 'host', 'hostname', 'hosts', 'ipv6'], true)) {
            $wert = strtolower($wert);
        }

        return self::valid($form, $wert) ? $wert : null;
    }

    /** Ist die gespeicherte Form gültig? @param array<string, mixed> $form */
    public static function valid(array $form, string $wert): bool
    {
        // Leer heißt bei diesen Feldern: selbst ermitteln
        if ($wert === '' && (($form['empty'] ?? false) || in_array($form['type'],
            ['origin', 'host', 'hostname', 'hosts', 'names', 'ip', 'ipv4', 'ipv6', 'text'], true))) {
            return true;
        }

        return match ($form['type']) {
            'bool' => $wert === '0' || $wert === '1',
            'int' => preg_match('/^(0|[1-9]\d{0,10})$/D', $wert) === 1 && (int) $wert >= $form['min'] && (int) $wert <= $form['max'],
            'choice' => in_array($wert, $form['values'], true),
            'timezone' => in_array($wert, timezone_identifiers_list(), true),
            'version' => preg_match('/^[5-9]\.\d{1,2}$/D', $wert) === 1,
            'name' => preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .&+_-]{0,39}$/Du', $wert) === 1,
            'text' => mb_strlen($wert) <= 120 && preg_match('/^[^\p{C}]+$/Du', $wert) === 1,
            'origin' => self::validOrigin($wert),
            'hostname' => Hosting::isValidHostname($wert),
            'host' => Hosting::isValidHostname($wert) || filter_var($wert, FILTER_VALIDATE_IP) !== false,
            'hosts' => self::every($wert, 8, Hosting::isValidHostname(...)),
            // Nur Namen: das landet als Muster bei tar
            'names' => self::every($wert, 30, static fn (string $n): bool =>
                preg_match('/^[A-Za-z0-9._][A-Za-z0-9._-]{0,63}$/D', $n) === 1 && $n !== '.' && $n !== '..'),
            'ip' => filter_var($wert, FILTER_VALIDATE_IP) !== false,
            'ipv4' => filter_var($wert, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false,
            'ipv6' => filter_var($wert, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false,
            'invoice' => preg_match('/^[A-Za-z0-9_\/.-]{0,20}(\{year\}[A-Za-z0-9_\/.-]{0,20}\{number\}|\{number\}[A-Za-z0-9_\/.-]{0,20}\{year\})[A-Za-z0-9_\/.-]{0,20}$/D', $wert) === 1,
            default => false,
        };
    }

    /** Gespeicherte Form → Wert, wie ihn config/app.php geliefert hätte. @param array<string, mixed> $form */
    public static function cast(array $form, string $wert): mixed
    {
        $cast = $form['cast'] ?? null;

        return match (true) {
            $form['type'] === 'bool' => $wert === '1',
            $form['type'] === 'int', $cast === 'int' => (int) $wert,
            in_array($form['type'], ['names', 'hosts'], true) => $wert === '' ? [] : explode(',', $wert),
            is_array($cast) => $cast[$wert] ?? $wert,
            default => $wert,
        };
    }

    /** Wert aus der Datei → gespeicherte Form, null wenn er sich hier nicht abbilden lässt. @param array<string, mixed> $form */
    public static function store(array $form, mixed $wert): ?string
    {
        if (is_array($form['cast'] ?? null) && ($name = array_search($wert, $form['cast'], true)) !== false) {
            return (string) $name;
        }
        $text = match (true) {
            is_array($wert) => implode(',', array_map('strval', $wert)),
            $form['type'] === 'bool' => is_bool($wert) ? ($wert ? '1' : '0') : null,
            is_bool($wert), $wert === null => null,
            default => (string) $wert,
        };

        // Eine Zahl außerhalb der Grenzen darf in der Datei stehen; angezeigt wird sie trotzdem
        return $text !== null && ($form['type'] === 'int' ? ctype_digit($text) : self::valid($form, $text)) ? $text : null;
    }

    /** @param array<string, mixed> $form */
    public static function display(array $form, string $wert): string
    {
        if ($form['type'] === 'int' && isset($form['scale']) && $wert !== '') {
            return rtrim(rtrim(number_format((int) $wert / $form['scale'], 3, '.', ''), '0'), '.');
        }

        return in_array($form['type'], ['names', 'hosts'], true) ? str_replace(',', ', ', $wert) : $wert;
    }

    /** @param array<string, mixed> $form */
    private static function base(string $key, array $form): ?string
    {
        return self::store($form, App::fileConfig($key, $form['default']));
    }

    /** @param array<string, mixed> $form */
    private static function environmentFixed(array $form): bool
    {
        return isset($form['env']) && (string) getenv($form['env']) !== '';
    }

    private static function validOrigin(string $wert): bool
    {
        if (preg_match('#^https://([a-z0-9.-]+)(?::(\d{1,5}))?$#D', $wert, $m) !== 1) {
            return false;
        }

        return (Hosting::isValidHostname($m[1]) || filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false)
            && (!isset($m[2]) || ((int) $m[2] >= 1 && (int) $m[2] <= 65535));
    }

    /** @param callable(string): bool $pruefung */
    private static function every(string $liste, int $hoechstens, callable $pruefung): bool
    {
        $teile = explode(',', $liste);

        return count($teile) <= $hoechstens && array_filter($teile, static fn (string $t): bool => !$pruefung($t)) === [];
    }
}
