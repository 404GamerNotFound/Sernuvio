<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\FirewallRepository;

/**
 * Eigene Firewall-Regeln des Servers: Dienste nur für bestimmte Adressen
 * öffnen (SSH, FTP, MySQL …) und Adressen ganz sperren.
 *
 * Die Regeln stehen in `firewall_rules`; `apply()` schickt den Gesamtzustand an
 * den root-Helfer deploy/sernuvio-firewall, der mit ufw oder firewalld abgleicht.
 * Er fasst nur an, was er selbst angelegt hat — die Grundregeln aus install.sh
 * bleiben, wie sie sind.
 *
 * **Aussperren verhindern:** eine Sperre, die die Adresse des gerade
 * angemeldeten Administrators trifft, wird abgewiesen. Dafür gibt es keinen
 * Schalter: wer seine eigene Adresse sperren will, tut das auf der Konsole.
 */
final class FirewallManager
{
    public const HELPER = '/usr/local/sbin/sernuvio-firewall';
    public const MAX = 200;

    /** Quelle einer Sperre für alle von außen; VPN und Docker-Netze kommen weiter heran. */
    public const PUBLIC = 'public';

    /** Vorgaben für das Formular: Dienst → Ports und Protokoll. */
    public const SERVICES = [
        'ssh' => ['22', 'tcp'],
        'ftp' => ['21,40000:40100', 'tcp'],
        'mysql' => ['3306', 'tcp'],
        'postgres' => ['5432', 'tcp'],
        'redis' => ['6379', 'tcp'],
        'http' => ['80,443', 'tcp'],
        'mail' => ['25,465,587,993,995', 'tcp'],
        'dns' => ['53', 'both'],
        'all' => ['', 'tcp'],
        'custom' => ['', 'tcp'],
    ];

    public static function available(): bool
    {
        return function_exists('proc_open') && is_executable(self::HELPER);
    }

    /**
     * Eingaben prüfen. Dieselben Regeln wie im Helfer.
     *
     * @return array{action: string, source: string, ports: string, proto: string, service: string, note: string}
     */
    public static function validate(string $action, string $source, string $service, string $ports, string $proto, string $note): array
    {
        if (!in_array($action, ['allow', 'deny'], true)) {
            throw new RuntimeException(t('firewall.invalid_action'));
        }
        if (!isset(self::SERVICES[$service])) {
            throw new RuntimeException(t('firewall.invalid_service'));
        }
        $source = trim($source);
        if ($source === '' || strtolower($source) === 'any') {
            if ($action === 'deny') {
                throw new RuntimeException(t('firewall.deny_any'));
            }
            $quelle = 'any';
        } else {
            $netz = AdminNetworks::normalize($source);
            if ($netz === null || str_ends_with($netz, '/0')) {
                throw new RuntimeException(t('firewall.invalid_source'));
            }
            [$adresse, $praefix] = explode('/', $netz);
            $quelle = ($praefix === '32' || $praefix === '128') ? $adresse : $netz;
        }
        if ($service === 'all') {
            $ports = '';
        } elseif ($service !== 'custom') {
            [$ports, $proto] = self::SERVICES[$service];
        }
        $ports = self::normalizePorts($ports);
        if ($ports === null || ($ports === '' && $service !== 'all')) {
            throw new RuntimeException(t('firewall.invalid_ports'));
        }
        if ($action === 'allow' && $quelle === 'any' && $ports === '') {
            throw new RuntimeException(t('firewall.open_all'));
        }
        if (!in_array($proto, ['tcp', 'udp', 'both'], true)) {
            throw new RuntimeException(t('firewall.invalid_proto'));
        }

        return ['action' => $action, 'source' => $quelle, 'ports' => $ports, 'proto' => $proto, 'service' => $service,
            'note' => mb_substr(trim(preg_replace('/[\x00-\x1f]/', ' ', $note) ?? ''), 0, 120)];
    }

    /** "22, 20-21; 40000:40100" → "22,20:21,40000:40100"; null bei Unsinn. */
    public static function normalizePorts(string $eingabe): ?string
    {
        $eingabe = trim($eingabe);
        if ($eingabe === '') {
            return '';
        }
        $liste = [];
        foreach (preg_split('/[\s,;]+/', $eingabe) ?: [] as $teil) {
            if ($teil === '') {
                continue;
            }
            if (preg_match('/^(\d{1,5})(?:[:-](\d{1,5}))?$/D', $teil, $m) !== 1) {
                return null;
            }
            $von = (int) $m[1];
            $bis = isset($m[2]) ? (int) $m[2] : $von;
            if ($von < 1 || $bis > 65535 || $von > $bis) {
                return null;
            }
            $liste[] = $von === $bis ? (string) $von : $von . ':' . $bis;
        }
        $liste = array_values(array_unique($liste));

        return $liste === [] || count($liste) > 10 ? null : implode(',', $liste);
    }

    /** Trifft eine Sperre diese Adresse? */
    public static function blocksAddress(array $regel, string $ip): bool
    {
        if (($regel['action'] ?? '') !== 'deny' || $ip === '') {
            return false;
        }
        $netz = AdminNetworks::normalize((string) $regel['source']);

        return $netz !== null && AdminNetworks::matches($ip, $netz);
    }

    /**
     * Den Gesamtzustand anwenden.
     *
     * @return array{ok: bool, backend: ?string, message: string}
     */
    public static function apply(): array
    {
        $regeln = array_map(static fn (array $r): array => ['action' => (string) $r['action'], 'source' => (string) $r['source'],
            'ports' => (string) $r['ports'], 'proto' => (string) $r['proto']], (new FirewallRepository())->all());
        $ergebnis = self::call(['action' => 'apply', 'rules' => $regeln]);
        $daten = NodeApps::lastJson($ergebnis['output']) ?? [];
        if ($ergebnis['code'] === 3 || (array_key_exists('backend', $daten) && $daten['backend'] === null)) {
            return ['ok' => false, 'backend' => null, 'message' => t('firewall.no_backend')];
        }
        $fehler = implode("\n", array_map('strval', (array) ($daten['errors'] ?? [])));

        return ['ok' => $ergebnis['code'] === 0, 'backend' => isset($daten['backend']) ? (string) $daten['backend'] : null,
            'message' => $ergebnis['code'] === 0 ? '' : trim($fehler !== '' ? $fehler : NodeApps::cleanOutput($ergebnis['output']))];
    }

    /** @return array{backend: ?string, lines: list<string>, error: string} */
    public static function status(): array
    {
        if (!self::available()) {
            return ['backend' => null, 'lines' => [], 'error' => t('firewall.not_installed')];
        }
        $ergebnis = self::call(['action' => 'status']);
        $daten = NodeApps::lastJson($ergebnis['output']);
        if ($ergebnis['code'] !== 0 || $daten === null) {
            return ['backend' => null, 'lines' => [], 'error' => NodeApps::cleanOutput($ergebnis['output'])];
        }

        return ['backend' => isset($daten['backend']) ? (string) $daten['backend'] : null,
            'lines' => array_values(array_map('strval', (array) ($daten['lines'] ?? []))), 'error' => ''];
    }

    /**
     * Was von außen erreichbar ist, siehe OpenPorts::normalize(). Null, wenn der
     * Helfer fehlt oder älter ist und die Frage noch nicht kennt.
     *
     * @return ?array{backend: ?string, open: list<array<string, mixed>>, closed: list<array<string, mixed>>}
     */
    public static function openPorts(): ?array
    {
        if (!self::available()) {
            return null;
        }
        $ergebnis = self::call(['action' => 'ports']);
        $daten = NodeApps::lastJson($ergebnis['output']);

        return $ergebnis['code'] === 0 && isset($daten['ports']) ? OpenPorts::normalize($daten, OpenPorts::panelPort()) : null;
    }

    /** @param array<string, mixed> $auftrag @return array{code: int, output: string} */
    private static function call(array $auftrag): array
    {
        return ProcessRunner::run(['sudo', '-n', self::HELPER], null,
            ['SERNUVIO_FIREWALL' => json_encode($auftrag, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                'PATH' => '/usr/sbin:/usr/bin:/sbin:/bin'], 90, 262144, t('firewall.start_failed'));
    }
}
