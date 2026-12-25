<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;

/**
 * SSH des Servers absichern: nur mit Schlüssel, nur über VPN.
 *
 * Die Arbeit macht der root-Helfer deploy/sernuvio-ssh. Von hier gilt jede
 * Verschärfung erst auf Probe: ohne Bestätigung nimmt der Helfer sie nach zehn
 * Minuten selbst zurück, und bestätigen lässt sie sich nur, solange eine danach
 * geöffnete SSH-Sitzung besteht. Das prüft der Helfer, nicht diese Klasse.
 */
final class SshGuard
{
    public const HELPER = '/usr/local/sbin/sernuvio-ssh';

    /** Von sernuvio-ssh geschrieben, solange SSH auf das VPN beschränkt ist. */
    public const VPN_MARK = '/etc/sernuvio/ssh-vpn';

    public const ACTIONS = ['keys-only', 'keys-off', 'close', 'close-sftp', 'allow-sftp', 'open', 'confirm', 'undo'];

    /** Lockern verlangt das eigene Passwort, Verschärfen den Probebetrieb. */
    public const LOOSENING = ['keys-off', 'open'];

    public const ERRORS = ['already_closed', 'busy', 'ipv6', 'key_gone', 'key_last', 'key_write', 'marker', 'no_cron', 'no_include', 'no_key', 'no_login', 'no_port',
        'no_probe', 'no_ufw', 'no_vpn', 'not_closed', 'not_effective', 'not_managed', 'probe_running', 'reload', 'request',
        'root', 'rules', 'wg_port'];

    public static function available(): bool
    {
        return function_exists('proc_open') && is_executable(self::HELPER);
    }

    public static function restrictedToVpn(): bool
    {
        return is_file(self::VPN_MARK);
    }

    /** @return array<string, mixed> der Stand danach, siehe normalize() */
    public static function call(string $action): array
    {
        if ($action !== 'status' && !in_array($action, self::ACTIONS, true)) {
            throw new RuntimeException(t('ssh.error.request'));
        }

        return self::normalize(self::send($action));
    }

    /**
     * Hinterlegte Schlüssel aller Konten mit Anmeldung, siehe normalizeKeys().
     *
     * @return array{keys: list<array<string, mixed>>, accounts: list<array{name: string, admin: bool, password: bool}>, since: int}
     */
    public static function keys(): array
    {
        return self::normalizeKeys(self::send('keys'));
    }

    /** Ob ein anderer bewährter Schlüssel bleibt, prüft der Helfer selbst noch einmal. */
    public static function removeKey(string $user, string $id): void
    {
        if (preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) !== 1 || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            throw new RuntimeException(t('ssh.error.request'));
        }
        self::send('key-remove:' . $user . ':' . $id);
    }

    /** @return array<string, mixed> */
    private static function send(string $action): array
    {
        if (!self::available()) {
            throw new RuntimeException(t('ssh.not_installed'));
        }
        $ergebnis = ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            ['SERNUVIO_SSH' => $action, 'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 90, 65536, t('ssh.failed'));
        $daten = NodeApps::lastJson($ergebnis['output']);
        if (isset($daten['error'])) {
            throw new RuntimeException(self::errorText((string) $daten['error']));
        }
        if ($ergebnis['code'] !== 0 || $daten === null) {
            throw new RuntimeException(t('ssh.failed'));
        }

        return $daten;
    }

    /**
     * @param array<string, mixed> $daten
     * @return array{keys: list<array<string, mixed>>, accounts: list<array{name: string, admin: bool, password: bool}>, since: int}
     */
    public static function normalizeKeys(array $daten): array
    {
        $aus = ['keys' => [], 'accounts' => [], 'since' => max(0, (int) ($daten['log_since'] ?? 0))];
        foreach ((array) ($daten['keys'] ?? []) as $k) {
            if (is_array($k)) {
                $aus['keys'][] = ['user' => (string) ($k['user'] ?? ''), 'id' => (string) ($k['id'] ?? ''),
                    'fingerprint' => (string) ($k['fingerprint'] ?? ''), 'comment' => (string) ($k['comment'] ?? ''),
                    'restricted' => ($k['restricted'] ?? false) === true, 'last' => max(0, (int) ($k['last'] ?? 0)),
                    'from' => (string) ($k['from'] ?? ''), 'removable' => ($k['removable'] ?? false) === true];
            }
        }
        foreach ((array) ($daten['accounts'] ?? []) as $a) {
            if (is_array($a)) {
                $aus['accounts'][] = ['name' => (string) ($a['name'] ?? ''), 'admin' => ($a['admin'] ?? false) === true,
                    'password' => ($a['password'] ?? false) === true];
            }
        }

        return $aus;
    }

    public static function errorText(string $code): string
    {
        return in_array($code, self::ERRORS, true) ? t('ssh.error.' . $code) : t('ssh.failed');
    }

    /**
     * @param array<string, mixed> $daten
     * @return array{keys_only: bool, keys_managed: bool, has_key: bool, reads_dir: bool, closed: bool, ufw: bool,
     *               mode: string, ipv6_gap: bool, cron: bool, sftp: bool, ports: string, vpn: list<array{name: string, autostart: bool}>,
     *               probe: string, remaining: int, logins: list<array{user: string, from: string}>}
     */
    public static function normalize(array $daten): array
    {
        $aus = ['ports' => (string) ($daten['ports'] ?? ''),
            'probe' => in_array($daten['probe'] ?? '', ['keys', 'vpn'], true) ? (string) $daten['probe'] : '',
            'remaining' => max(0, (int) ($daten['remaining'] ?? 0)), 'vpn' => [], 'logins' => []];
        $aus['mode'] = in_array($daten['mode'] ?? '', ['full', 'sftp'], true) ? (string) $daten['mode'] : '';
        foreach (['keys_only', 'keys_managed', 'has_key', 'reads_dir', 'closed', 'ufw', 'ipv6_gap', 'cron', 'sftp'] as $feld) {
            $aus[$feld] = ($daten[$feld] ?? false) === true;
        }
        foreach ((array) ($daten['vpn'] ?? []) as $vpn) {
            if (is_array($vpn)) {
                $aus['vpn'][] = ['name' => (string) ($vpn['name'] ?? ''), 'autostart' => ($vpn['autostart'] ?? false) === true];
            }
        }
        foreach ((array) ($daten['logins'] ?? []) as $login) {
            if (is_array($login)) {
                $aus['logins'][] = ['user' => (string) ($login['user'] ?? ''), 'from' => (string) ($login['from'] ?? '')];
            }
        }

        return $aus;
    }

    /**
     * Was dem Einschalten im Weg steht, als Kennungen aus ERRORS.
     *
     * @param array<string, mixed> $stand
     * @return list<string>
     */
    public static function obstacles(array $stand, string $kind): array
    {
        $aus = $stand['cron'] ? [] : ['no_cron'];
        if ($kind === 'keys') {
            return array_merge($aus, $stand['has_key'] ? [] : ['no_key'], $stand['reads_dir'] ? [] : ['no_include']);
        }

        return array_merge($aus, $stand['ufw'] ? [] : ['no_ufw'], $stand['ipv6_gap'] ? ['ipv6'] : [],
            $stand['sftp'] && !$stand['reads_dir'] ? ['no_include'] : [],
            in_array(true, array_column($stand['vpn'], 'autostart'), true) ? [] : ['no_vpn']);
    }

    /**
     * SSH-Zugänge aus dem Panel, die eine Beschränkung trifft: Konten auf diesem
     * Server, die nicht zum SFTP einer isolierten Webseite gehören. Sie melden
     * sich mit Passwort an und haben keinen Platz in der SFTP-Gruppe.
     *
     * @param list<array<string, mixed>> $zugaenge
     * @param list<array<string, mixed>> $webseiten
     * @return list<string> "konto (domain)"
     */
    public static function affectedAccounts(array $zugaenge, array $webseiten): array
    {
        $hier = [];
        foreach ($webseiten as $webseite) {
            if (trim((string) ($webseite['hosting_server_id'] ?? '')) === '') {
                $hier[(int) $webseite['id']] = (string) $webseite['domain'];
            }
        }
        $aus = [];
        foreach ($zugaenge as $zugang) {
            $id = (int) $zugang['website_id'];
            if ($zugang['type'] === 'ssh' && isset($hier[$id])) {
                $aus[] = $zugang['username'] . ' (' . $hier[$id] . ')';
            }
        }

        return array_values(array_unique($aus));
    }
}
