<?php
declare(strict_types=1);

namespace Sernuvio\Core;

/**
 * Was dieser Server nach außen anbietet, eingeschätzt für die Oberfläche.
 *
 * Die Liste kommt vom Helfer deploy/sernuvio-firewall (lauschende Programme
 * gegen die Firewall-Regeln gerechnet, dazu Docker-Container). Hier steht nur,
 * was davon ins Netz gehört. Eine Firewall des Anbieters davor sieht der
 * Server nicht; „offen“ heißt: dieser Server lässt es herein.
 */
final class OpenPorts
{
    /** Datenbanken und Dienste ohne eigene Anmeldung: nie öffentlich. */
    private const DANGEROUS = [23, 111, 135, 139, 445, 1433, 2049, 2375, 2376, 3306, 5432, 5984, 6379, 9200, 9300, 11211, 27017];

    /** Übliche Ports von Verwaltungsoberflächen. */
    private const ADMIN = [81, 2019, 3000, 3552, 5601, 8000, 8080, 8081, 8083, 8086, 8888, 9000, 9090, 9093, 9100, 9443, 10000, 15672, 19999];

    /** Dienste, die von außen erreichbar sein sollen. */
    private const EXPECTED = ['tcp' => [21, 22, 25, 53, 80, 110, 143, 443, 465, 587, 993, 995, 4190], 'udp' => [53, 443, 51820, 41641]];

    /** Programme, die auf jedem ihrer Ports erwartet sind. */
    private const PROGRAMS = ['sshd', 'wings', 'tailscaled', 'vsftpd', 'pure-ftpd', 'proftpd', 'murmurd', 'mumble-server'];

    /** Schließen legte die Webseiten lahm. */
    private const NEVER_CLOSE = [80, 443];

    /**
     * Stufe eines Eintrags: 'high', 'medium' (Verwaltung), 'low' (unbekannt) oder 'ok'.
     *
     * @param array{port: int, proto: string, program: string, docker: bool} $eintrag
     */
    public static function level(array $eintrag, int $panelPort): string
    {
        $port = $eintrag['port'];
        if (in_array($port, self::DANGEROUS, true)) {
            return 'high';
        }
        if (($port === $panelPort && $eintrag['proto'] === 'tcp') || in_array($port, self::EXPECTED[$eintrag['proto']] ?? [], true)
            || (!$eintrag['docker'] && in_array($eintrag['program'], self::PROGRAMS, true))
            // Spieleserver des Panels laufen in Containern mit einer UUID als Namen
            || ($eintrag['docker'] && preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $eintrag['program']) === 1)) {
            return 'ok';
        }

        return in_array($port, self::ADMIN, true) ? 'medium' : 'low';
    }

    /**
     * @param array<string, mixed> $daten Antwort des Helfers
     * @return array{backend: ?string, open: list<array<string, mixed>>, closed: list<array<string, mixed>>}
     */
    public static function normalize(array $daten, int $panelPort): array
    {
        $backend = in_array($daten['backend'] ?? null, ['ufw', 'firewalld'], true) ? (string) $daten['backend'] : null;
        $aus = ['backend' => $backend, 'open' => [], 'closed' => []];
        foreach ((array) ($daten['ports'] ?? []) as $roh) {
            $port = is_array($roh) ? (int) ($roh['port'] ?? 0) : 0;
            $proto = $roh['proto'] ?? '';
            if ($port < 1 || $port > 65535 || !in_array($proto, ['tcp', 'udp'], true)) {
                continue;
            }
            $eintrag = ['port' => $port, 'proto' => $proto, 'program' => mb_substr((string) ($roh['program'] ?? ''), 0, 80),
                'docker' => ($roh['docker'] ?? false) === true,
                'state' => in_array($roh['state'] ?? '', ['open', 'limited', 'blocked'], true) ? (string) $roh['state'] : 'open'];
            // Nur für einzelne Adressen freigegeben: so ist es richtig, auch bei Datenbanken
            $eintrag['level'] = $eintrag['state'] === 'limited' ? 'ok' : self::level($eintrag, $panelPort);
            // An Docker geht ufw vorbei, eine Sperre dort wäre wirkungslos
            $eintrag['closable'] = $backend === 'ufw' && $eintrag['state'] === 'open' && !$eintrag['docker']
                && ($roh['protected'] ?? false) !== true && $port !== $panelPort && !in_array($port, self::NEVER_CLOSE, true);
            $aus[$eintrag['state'] === 'blocked' ? 'closed' : 'open'][] = $eintrag;
        }
        $rang = ['high' => 0, 'medium' => 1, 'low' => 2, 'ok' => 3];
        usort($aus['open'], static fn (array $a, array $b): int => [$rang[$a['level']], $a['port'], $a['proto']] <=> [$rang[$b['level']], $b['port'], $b['proto']]);

        return $aus;
    }

    /** Der Port, über den diese Seite gerade ausgeliefert wird. */
    public static function panelPort(): int
    {
        return (int) ($_SERVER['SERVER_PORT'] ?? 0);
    }
}
