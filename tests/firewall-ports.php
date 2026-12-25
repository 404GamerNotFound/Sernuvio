<?php
declare(strict_types=1);

/**
 * Prüft die Port-Übersicht und das Schließen in deploy/sernuvio-firewall mit
 * nachgebauten Ausgaben. Eigener Prozess, weil der Helfer Funktionen mit
 * allgemeinen Namen mitbringt. Aufruf: php tests/firewall-ports.php
 */
define('SERNUVIO_FIREWALL_TEST', true);
ob_start();
require __DIR__ . '/../deploy/sernuvio-firewall';
ob_end_clean();

$fehler = 0;
$gleich = static function (mixed $soll, mixed $ist, string $was) use (&$fehler): void {
    if ($soll !== $ist) {
        $fehler++;
        echo 'FEHLER ', $was, ': erwartet ', json_encode($soll), ', bekommen ', json_encode($ist), "\n";
    }
};

$oeffentlich = publicInterfaces("default via 198.51.100.254 dev eth0 proto static\n\ndefault via fe80::1 dev eth0 metric 1024 pref medium");
$gleich(['eth0'], $oeffentlich, 'öffentliche Schnittstelle');
$adressen = addresses("1: lo    inet 127.0.0.1/8 scope host lo\n2: eth0    inet 198.51.100.1/24 brd x scope global eth0\n"
    . "2: eth0    inet6 2001:db8::1/64 scope global\n3: wg0    inet 10.8.0.1/24 scope global wg0\n4: docker0    inet 172.17.0.1/16 scope global\n");
$dienste = listeners(<<<'SS'
tcp   LISTEN 0      511          0.0.0.0:80         0.0.0.0:*    users:(("nginx",pid=1,fd=6),("nginx",pid=2,fd=6))
tcp   LISTEN 0      128             [::]:22            [::]:*    users:(("sshd",pid=3,fd=4))
tcp   LISTEN 0      80         127.0.0.1:6379       0.0.0.0:*    users:(("redis-server",pid=4,fd=6))
tcp   LISTEN 0      80                 *:3306             *:*    users:(("mariadbd",pid=5,fd=20))
tcp   LISTEN 0      80          10.8.0.1:9000       0.0.0.0:*    users:(("intern",pid=6,fd=3))
tcp   LISTEN 0      4096         0.0.0.0:8081       0.0.0.0:*    users:(("docker-proxy",pid=7,fd=4))
tcp   LISTEN 0      5       198.51.100.1:10000      0.0.0.0:*    users:(("miniserv.pl",pid=8,fd=5))
udp   UNCONN 0      0            0.0.0.0:51820      0.0.0.0:*
udp   UNCONN 0      0      127.0.0.53%lo:53         0.0.0.0:*    users:(("systemd-resolve",pid=9,fd=13))
tcp   LISTEN 0      5            0.0.0.0:5432       0.0.0.0:*    users:(("postgres",pid=10,fd=5))
tcp   LISTEN 0      5               [::]:7000          [::]:*    users:(("nurv6",pid=11,fd=5))
SS);
$gleich(11, count($dienste), 'Zeilen von ss');
$container = containers("web|0.0.0.0:8081->80/tcp, [::]:8081->80/tcp, 443/tcp\nlokal|127.0.0.1:5000->5000/tcp\nspiel|0.0.0.0:25565-25567->25565-25567/udp\nCannot connect to the Docker daemon");
$ufw = ufwRules(<<<'UFW'
Status: active
Logging: on (low)
Default: deny (incoming), allow (outgoing), disabled (routed)
New profiles: skip

To                         Action      From
--                         ------      ----
22/tcp on wg0              ALLOW IN    Anywhere                   # sernuvio-ssh
10.8.0.1 22/tcp            DENY IN     Anywhere                   # sernuvio-ssh
5432/tcp                   ALLOW IN    203.0.113.7
22/tcp                     LIMIT IN    Anywhere
80,443/tcp (Nginx Full)    ALLOW IN    Anywhere
10000/tcp on eth0          DENY IN     Anywhere                   # sernuvio:abcdef012345
10000:10010/tcp            ALLOW IN    Anywhere
51820/udp                  ALLOW IN    Anywhere
8081/tcp on eth0           DENY IN     Anywhere
22/tcp (v6)                LIMIT IN    Anywhere (v6)
7000/tcp (v6)              ALLOW IN    Anywhere (v6)
UFW);
$geschuetzt = ['tcp' => [22], 'udp' => [51820]];
$firewall = static fn (int $f, int $p, string $x): string => reach($ufw, $f, $p, $x, $adressen, $oeffentlich);
$liste = overview($dienste, $container, $firewall, $adressen, $oeffentlich, true, $geschuetzt);
$stand = [];
foreach ($liste as $p) {
    $stand[$p['port'] . '/' . $p['proto']] = $p['state'] . ($p['docker'] ? ' docker' : '') . ($p['protected'] ? ' fest' : '') . ' ' . $p['program'];
}
$gleich([
    '22/tcp' => 'open fest sshd', '80/tcp' => 'open nginx', '3306/tcp' => 'blocked mariadbd', '5432/tcp' => 'limited postgres',
    '7000/tcp' => 'open nurv6', '8081/tcp' => 'open docker web', '10000/tcp' => 'blocked miniserv.pl',
    '25565/udp' => 'open docker spiel', '25566/udp' => 'open docker spiel', '25567/udp' => 'open docker spiel', '51820/udp' => 'open fest ',
], $stand, 'Übersicht');
$ohneV6 = array_column(overview($dienste, [], $firewall, $adressen, $oeffentlich, false, $geschuetzt), 'state', 'port');
$gleich('blocked', $ohneV6[7000], 'nur für IPv6 freigegeben, Server ohne IPv6');

// Schließen: nur auf der öffentlichen Schnittstelle, Freigaben einzelner Adressen gehen vor
$regeln = rules([
    ['action' => 'allow', 'source' => '203.0.113.7', 'ports' => '8080', 'proto' => 'tcp'],
    ['action' => 'allow', 'source' => '203.0.113.8', 'ports' => '9999', 'proto' => 'tcp'],
    ['action' => 'deny', 'source' => '192.0.2.1', 'ports' => '', 'proto' => 'tcp'],
    ['action' => 'deny', 'source' => 'public', 'ports' => '8080', 'proto' => 'tcp'],
], $oeffentlich, $geschuetzt);
$aufrufe = [];
foreach ($regeln as $einheit) {
    foreach (ufwCommands('ufw', 'x', $einheit) as $aufruf) {
        $aufrufe[] = implode(' ', $aufruf);
    }
}
$gleich([
    'ufw prepend deny in on eth0 proto tcp from any to any port 8080 comment sernuvio:x',
    'ufw prepend allow in on eth0 proto tcp from 203.0.113.7 to any port 8080 comment sernuvio:x',
    'ufw allow proto tcp from 203.0.113.7 to any port 8080 comment sernuvio:x',
    'ufw allow proto tcp from 203.0.113.8 to any port 9999 comment sernuvio:x',
    'ufw prepend deny from 192.0.2.1 to any comment sernuvio:x',
], $aufrufe, 'ufw-Aufrufe');

// Abgewiesenes endet den Prozess, deshalb je ein eigener
foreach ([
    'SSH' => [['action' => 'deny', 'source' => 'public', 'ports' => '20:30', 'proto' => 'tcp'], ['eth0']],
    'WireGuard' => [['action' => 'deny', 'source' => 'public', 'ports' => '51820', 'proto' => 'both'], ['eth0']],
    'alle Ports' => [['action' => 'deny', 'source' => 'public', 'ports' => '', 'proto' => 'tcp'], ['eth0']],
    'öffnen' => [['action' => 'allow', 'source' => 'public', 'ports' => '80', 'proto' => 'tcp'], ['eth0']],
    'ohne Schnittstelle' => [['action' => 'deny', 'source' => 'public', 'ports' => '8080', 'proto' => 'tcp'], []],
    'Sperre für alle' => [['action' => 'deny', 'source' => 'any', 'ports' => '8080', 'proto' => 'tcp'], ['eth0']],
] as $was => [$regel, $schnittstellen]) {
    $code = 'define("SERNUVIO_FIREWALL_TEST", 1); ob_start(); require ' . var_export(realpath(__DIR__ . '/../deploy/sernuvio-firewall'), true)
        . '; rules([' . var_export($regel, true) . '], ' . var_export($schnittstellen, true) . ', ' . var_export($geschuetzt, true) . ');';
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null', $egal, $rueckgabe);
    $gleich(1, $rueckgabe, 'abgewiesen: ' . $was);
}

echo $fehler === 0 ? "ok\n" : $fehler . " Fehler\n";
exit($fehler === 0 ? 0 : 1);
