#!/usr/bin/env bash
# Prüft deploy/sernuvio-cluster (Aufnahme neuer Server) mit nachgebauten Befehlen und einem nachgebauten Hauptpanel.
# Braucht kein root und ändert nichts am System: bash tests/cluster.sh
set -u
hier="$(cd "$(dirname "$0")/.." && pwd)"
t="$(mktemp -d)"; trap 'rm -rf "$t"' EXIT
n=0; schlecht=0
ist() { n=$((n + 1)); case "$2" in *"$3"*) ;; *) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$3" "$2" ;; esac; }
nicht() { n=$((n + 1)); case "$2" in *"$3"*) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  darf nicht vorkommen: %s\n  in: %s\n' "$1" "$3" "$2" ;; esac; }
K='KKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKKA='; L='LLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLLA='
PIN="sha256//$(printf 'P%.0s' {1..43})="

server() { # Ordner: ein nachgebauter Server mit eigenem Schlüssel
    local r="$1" key="$2"
    mkdir -p "$r"/{bin,run,projekt/bin,projekt/deploy} "$r"/etc/{sernuvio,ssh,systemd/system} "$r/var/lib/sernuvio-sync/incoming"
    echo "Projekt: $r/projekt" > "$r/etc/sernuvio/installed"
    echo "ssh-ed25519 $(printf 'A%.0s' {1..68}) root@x" > "$r/etc/ssh/ssh_host_ed25519_key.pub"
    stub() { { echo '#!/bin/bash'; echo "r='$r'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
    stub wg <<STUB
case "\$*" in
    genkey) echo 'PPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPA=' ;;
    pubkey) cat >/dev/null; echo '$key' ;;
    syncconf*) cat >/dev/null ;;
    *latest-handshakes) [ -e "\$r/stumm" ] || printf '$K\t%s\n' "\$(date +%s)" ;;
    *dump) printf 'priv\tpub\t51872\toff\n$L\t(none)\t203.0.113.9:1\t10.213.78.2/32\t1700000000\t1\t2\toff\n' ;;
esac
STUB
    stub ip <<'STUB'
case "$*" in
    '-4 route show table all') printf 'default via 192.0.2.1 dev eth0\n192.0.2.0/24 dev eth0\n10.213.78.0/24 dev wg-sernuvio\n'; [ -e "$r/belegt" ] && echo '10.213.0.0/16 dev eth1' ;;
    'link show dev wg-sernuvio') exit 1 ;;
    'link add'*) [ ! -e "$r/ohnekernel" ] ;;
esac
STUB
    stub systemctl <<'STUB'
case "$*" in
    *firewalld) exit 1 ;;
    is-active*) [ -e "$r/laeuft" ] ;;
    'restart wg-quick@wg-sernuvio') [ -e "$r/startfehler" ] && exit 1; touch "$r/laeuft" ;;
esac
STUB
    stub ufw <<'STUB'
[ "$1" = status ] && printf 'Status: active\n[ 1] 51872/udp ALLOW IN Anywhere # sernuvio-cluster\n[ 2] 22/tcp ALLOW IN Anywhere\n'
exit 0
STUB
    for b in wg-quick systemd-run userdel ssh-keygen journalctl; do stub "$b" </dev/null; done
    ln -sf "$(command -v bash)" "$r/bin/bash"
    cat > "$r/projekt/bin/cluster-login.php" <<PHP
<?php file_put_contents('$r/aufrufe', 'login ' . implode(' ', array_slice(\$argv, 1)) . "\n", FILE_APPEND);
\$f = '$r/etc/sernuvio/cluster-login.json'; \$c = is_file(\$f) ? json_decode(file_get_contents(\$f), true) : [];
if (\$argv[1] === 'init') { \$c = ['mode' => 'issuer', 'origin' => \$argv[2], 'targets' => []]; }
if (\$argv[1] === 'allow') { \$c['targets'][] = \$argv[2]; }
if (\$argv[1] === 'deny') { \$c['targets'] = array_values(array_diff(\$c['targets'], [\$argv[2]])); }
if (\$argv[1] === 'trust') { \$c = ['mode' => 'target', 'origin' => \$argv[2], 'issuer' => \$argv[3], 'public_key' => \$argv[4]]; }
file_put_contents(\$f, json_encode(\$c));
PHP
    cat > "$r/projekt/bin/cluster-hosting.php" <<PHP
<?php file_put_contents('$r/aufrufe', 'hosting ' . implode(' ', array_slice(\$argv, 1)) . "\n", FILE_APPEND);
if (is_file('$r/hostingfehler')) { echo 'kaputt'; exit(1); }
\$f = '$r/etc/sernuvio/cluster-hosting.json'; \$c = is_file(\$f) ? json_decode(file_get_contents(\$f), true) : [];
\$c['nodes'][\$argv[1]] = ['origin' => \$argv[2], 'public_ip' => \$argv[3], 'pin' => \$argv[4], 'port' => (int) \$argv[5]]; file_put_contents(\$f, json_encode(\$c));
PHP
    printf '<?php echo $argv[1] === "--sites" ? (is_file("%s/seiten") ? 3 : 0) : "1.2.3";' "$r" > "$r/projekt/bin/cluster-node.php"
    printf 'echo "sync $*" >> "%s/aufrufe"\necho "ssh-ed25519 %s" > "%s/etc/sernuvio/sync.key.pub"\n' "$r" "$(printf 'S%.0s' {1..68})" "$r" > "$r/projekt/deploy/sernuvio-sync"
}
h="$t/haupt"; k="$t/knoten"; server "$h" "$K"; server "$k" "$L"
auf() { printf '%s' "$2" | SERNUVIO_LANG=de SERNUVIO_CLUSTER_TEST="$1" php "$hier/deploy/sernuvio-cluster" 2>&1; }
im() { local r="$1"; shift; SERNUVIO_LANG=de SERNUVIO_CLUSTER_TEST="$r" php "$hier/deploy/sernuvio-cluster" "$@" 2>&1; }
rechte() { ls -l "$1" | cut -c1-10; }

# --- Hauptserver
ist 'Stand ohne Verbund' "$(auf "$h" '{"action":"status"}')" '"role":""'
ist 'Aufnehmen vor dem Vorbereiten' "$(auf "$h" '{"action":"add"}')" '"error":"request"'
ist 'Herkunft geprüft' "$(auf "$h" '{"action":"prepare","origin":"http://x","panel_port":8443}')" '"error":"request"'
touch "$h/ohnekernel"; ist 'ohne WireGuard im Kernel' "$(auf "$h" '{"action":"prepare","origin":"https://panel.test:8443","panel_port":8443}')" '"error":"no_kernel"'; rm "$h/ohnekernel"
ist 'vorbereitet' "$(auf "$h" '{"action":"prepare","origin":"https://panel.test:8443","panel_port":8443}')" '"role":"hub","active":true,"address":"10.213.78.1"'
c="$h/etc/wireguard/wg-sernuvio.conf"
ist 'Schlüssel und Konfiguration nur für root' "$(rechte "$c")$(rechte "$h/etc/wireguard/wg-sernuvio.key")" '-rw--------rw-------'
ist 'Port des VPN von außen' "$(cat "$h/aufrufe")" 'ufw allow 51872/udp comment sernuvio-cluster'
ist 'eigene Regel ersetzt' "$(cat "$h/aufrufe")" 'ufw --force delete 1'
nicht 'fremde Regel bleibt' "$(cat "$h/aufrufe")" 'delete 2'
ist 'Anmeldung angelegt' "$(cat "$h/aufrufe")" 'login init https://panel.test:8443'
neu() { printf '{"action":"add","name":"%s","key":"%s","pin":"%s","public_ip":"203.0.113.9","panel_port":8443,"routes":[%s]}' "${1:-Zwei}" "${2:-$L}" "$PIN" "${3:-}"; }
for x in "$(neu 'a\nPostUp = id')" "$(neu Zwei kurz)" "$(neu Zwei "$L" | sed 's/203.0.113.9/x/')" "$(neu Zwei "$L" | sed 's/8443/0/')"; do ist "abgelehnt: ${x:0:60}" "$(auf "$h" "$x")" '"error":"request"'; done
touch "$h/hostingfehler"; ist 'Fehler beim Eintragen' "$(auf "$h" "$(neu)")" '"error":"hosting","detail":"kaputt"'; rm "$h/hostingfehler"
nicht 'danach ist er wieder weg' "$(cat "$c")" "$L"
ist 'aufgenommen' "$(auf "$h" "$(neu)")" '"new":{"address":"10.213.78.2","origin":"https://10.213.78.2:8443","subnet":"10.213.78.0/24","hub_address":"10.213.78.1"'
ist 'nur seine eigene Adresse' "$(cat "$c")" "AllowedIPs = 10.213.78.2/32"
ist 'noch einmal: dieselbe Adresse' "$(auf "$h" "$(neu)")" '"new":{"address":"10.213.78.2"'
ist 'Hosting-Eintrag' "$(cat "$h/etc/sernuvio/cluster-hosting.json")" '203.0.113.9'
ist 'Netz beim Neuen belegt, Verbund nicht leer' "$(auf "$h" "$(neu Drei "$K" '"10.213.0.0/16"')")" '"error":"overlap"'
ist 'öffentliche Adresse geändert' "$(auf "$h" '{"action":"public","address":"10.213.78.2","public_ip":"203.0.113.10"}'; cat "$h/etc/sernuvio/cluster-hosting.json")" '203.0.113.10'
ist 'Handschlag gemeldet' "$(auf "$h" '{"action":"status"}')" '"seen":1700000000'
ist 'Hauptserver tritt nicht selbst bei' "$(im "$h" --join="$(php -r 'echo rtrim(strtr(base64_encode(json_encode(["u"=>"https://x.test","p"=>$argv[1],"i"=>str_repeat("a",16),"s"=>str_repeat("b",40)])),"+/","-_"),"=");' "$PIN")")" 'selbst Hauptserver'
auf "$h" '{"action":"remove","address":"10.213.78.2"}' >/dev/null
nicht 'entfernt: VPN' "$(cat "$c")" "$L"; nicht 'entfernt: Hosting' "$(cat "$h/etc/sernuvio/cluster-hosting.json")" '10.213.78.2'; nicht 'entfernt: Anmeldung' "$(cat "$h/etc/sernuvio/cluster-login.json")" '10.213.78.2'
ist 'leerer Verbund weicht auf ein freies Netz aus' "$(auf "$h" "$(neu Zwei "$L" '"10.213.0.0/16"')")" '"new":{"address":"172.29.214.2"'

# --- Neuer Server, gegen ein nachgebautes Hauptpanel mit TLS
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 2 -subj /CN=127.0.0.1 -keyout "$t/k.pem" -out "$t/c.pem" 2>/dev/null
cat "$t/c.pem" "$t/k.pem" > "$t/beides.pem"
cat > "$t/panel.php" <<'PHP'
<?php // Hauptpanel: hello → waiting, zweimal wait → approved, erstes ready scheitert
$s = stream_socket_server('ssl://127.0.0.1:0', $a, $b, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $argv[1] . '/beides.pem']]));
file_put_contents($argv[1] . '/port', substr(strrchr(stream_socket_get_name($s, false), ':'), 1));
$warte = $fertig = 0;
while (true) {
    $c = @stream_socket_accept($s, 60);
    if (!$c) { continue; }
    // Bricht der andere beim falschen Zertifikat ab, wartet PHP unter Linux sonst eine Minute auf ihn
    stream_set_timeout($c, 2);
    $kopf = ''; while (($z = fgets($c)) !== false && trim($z) !== '') { $kopf .= $z; }
    if (!preg_match('/Content-Length: (\d+)/i', $kopf, $m)) { fclose($c); continue; }
    $roh = ''; while (strlen($roh) < (int) $m[1] && ($z = fread($c, 8192)) !== false && $z !== '') { $roh .= $z; }
    $d = json_decode($roh, true); file_put_contents($argv[1] . '/anfragen', $roh . "\n", FILE_APPEND);
    $port = (int) trim(file_get_contents($argv[1] . '/port'));
    $config = ['subnet' => '10.213.78.0/24', 'address' => '10.213.78.2', 'hub_address' => '10.213.78.1', 'hub_key' => $argv[2], 'hub_endpoint' => is_file($argv[1] . '/boese') ? "x\nPostUp = id" : 'panel.test', 'hub_port' => 51872,
        'issuer' => 'https://panel.test:8443', 'origin' => 'https://10.213.78.2:' . $port, 'public_key' => str_repeat('p', 43), 'sync_key' => 'ssh-ed25519 ' . str_repeat('S', 68)];
    $x = match ($d['step']) {
        'hello' => ['state' => 'waiting'], 'wait' => ++$warte < 2 ? ['state' => 'waiting'] : ['state' => 'approved', 'config' => $config],
        'ready' => ++$fertig < 2 ? ['error' => 'noch nicht'] : ['state' => 'done'] };
    $x = json_encode($x);
    fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($x) . "\r\nConnection: close\r\n\r\n" . $x); fclose($c);
}
PHP
php "$t/panel.php" "$t" "$K" 2>/dev/null & panel=$!; disown; trap 'kill $panel 2>/dev/null; rm -rf "$t"' EXIT
for _ in $(seq 50); do [ -s "$t/port" ] && break; sleep 0.1; done; port="$(cat "$t/port")"
echtpin="sha256//$(openssl x509 -in "$t/c.pem" -pubkey -noout | openssl pkey -pubin -outform DER | openssl dgst -sha256 -binary | openssl base64 -A)"
code() { php -r 'echo rtrim(strtr(base64_encode(json_encode(["u"=>$argv[1],"p"=>$argv[2],"i"=>str_repeat("a",16),"s"=>str_repeat("b",40)])),"+/","-_"),"=");' "https://127.0.0.1:$port" "$1"; }
ist 'kaputter Code' "$(im "$k" --join=abc)" 'Code ist ungültig'
ist 'unbekannter Schalter' "$(im "$k" --join=abc --x)" 'sernuvio-cluster --join=CODE'
touch "$k/seiten"; ist 'Server mit Webseiten abgelehnt' "$(im "$k" --join="$(code "$echtpin")" --panel-port="$port")" 'schon 3 Webseite(n)'; rm "$k/seiten"
ist 'falsches Zertifikat des Hauptservers' "$(im "$k" --join="$(code "$PIN")" --panel-port="$port")" 'anderer Server'
nicht 'bis hier nichts eingerichtet' "$(ls "$k/etc/wireguard")" '.conf'
touch "$t/boese"; ist 'eingeschleuste Zeile abgelehnt' "$(im "$k" --join="$(code "$echtpin")" --panel-port="$port")" '(answer)'; rm "$t/boese"
nicht 'auch danach nichts eingerichtet' "$(ls "$k/etc/wireguard")" '.conf'
touch "$k/stumm"; ist 'kein Handschlag nennt den Port' "$(im "$k" --join="$(code "$echtpin")" --panel-port="$port")" 'panel.test:51872/udp'; rm "$k/stumm"
s="$(im "$k" --join="$(code "$echtpin")" --panel-port="$port")"
ist 'aufgenommen, zweiter Versuch von ready' "$s" 'Fertig. Dieser Server gehört jetzt zu https://panel.test:8443'
w="$(php -r 'require $argv[1]."/src/Core/ClusterJoin.php"; echo Sernuvio\Core\ClusterJoin::words(str_repeat("a",16), $argv[2], $argv[3], "ssh-ed25519 ".str_repeat("A",68));' "$hier" "$L" "$echtpin")"
ist 'derselbe Vergleichscode wie im Panel' "$s" "$w"
ist 'Verbindung geht vom neuen Server aus' "$(cat "$k/etc/wireguard/wg-sernuvio.conf")" 'Endpoint = panel.test:51872'
ist 'nur der Hauptserver im Netz' "$(cat "$k/etc/wireguard/wg-sernuvio.conf")" 'AllowedIPs = 10.213.78.1/32'
ist 'Firewall nur für den Hauptserver' "$(cat "$k/aufrufe")" 'ufw prepend allow in on wg-sernuvio from 10.213.78.1 to any port 2222 proto tcp comment sernuvio-cluster'
ist 'vertraut dem Hauptserver' "$(cat "$k/aufrufe")" "login trust https://10.213.78.2:$port https://panel.test:8443"
ist 'Datenaustausch' "$(cat "$k/aufrufe")" 'sync receive 10.213.78.2 10.213.78.1 ssh-ed25519'
nicht 'privater Schlüssel bleibt da' "$(cat "$t/anfragen")" 'PPPPPPPPPPPPPPPP'
ist 'neue Adresse des Hauptservers' "$(im "$k" --repair=203.0.113.77; cat "$k/etc/wireguard/wg-sernuvio.conf")" 'Endpoint = 203.0.113.77:51872'
ist 'vom Panel nur leave' "$(auf "$k" '{"action":"prepare"}')" '"error":"is_node"'
ist 'Abmelden läuft abgekoppelt' "$(auf "$k" '{"action":"leave"}'; cat "$k/aufrufe")" 'systemd-run --quiet --collect --on-active=3 /usr/local/sbin/sernuvio-cluster --leave'
im "$k" --leave >/dev/null
nicht 'abgemeldet: VPN weg' "$(ls "$k/etc/wireguard")" 'sernuvio'; nicht 'abgemeldet: Anmeldung weg' "$(ls "$k/etc/sernuvio")" 'cluster'
ist 'empfangene Kopien bleiben' "$(ls "$k/var/lib")" 'sernuvio-sync.20'
ist 'zweimal abmelden' "$(im "$k" --leave)" 'nicht mit einem Code aufgenommen'
echo "$n Prüfungen, $schlecht fehlgeschlagen"
[ "$schlecht" = 0 ]
