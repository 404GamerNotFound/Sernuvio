#!/usr/bin/env bash
# Prüft deploy/sernuvio-vm mit nachgebauten Befehlen in einem Wegwerfordner.
# Braucht kein root und ändert nichts am System: bash tests/vm.sh
set -u
hier="$(cd "$(dirname "$0")/.." && pwd)"
r="$(mktemp -d)"; trap 'rm -rf "$r"' EXIT
mkdir -p "$r"/{bin,run,dev,proc} "$r"/etc/{sernuvio,systemd/system} "$r/var/lib"
printf 'MemTotal:       16777216 kB\n' > "$r/proc/meminfo"
touch "$r/dev/kvm"; echo 214748364800 > "$r/frei"
stub() { { echo '#!/bin/bash'; echo "r='$r'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
stub incus <<'STUB'
m="$r/maschinen"; mkdir -p "$m"
case "$*" in
    'list --format json') echo '['; k=''; for f in "$m"/*; do [ -e "$f" ] || continue; n="$(basename "$f")"
        printf '%s{"name":"%s","status":"%s","config":{},"snapshots":[{"name":"s1","created_at":"2026-12-27T10:00:00Z"}],"state":{"memory":{"usage":1048576},"network":{"eth0":{"type":"broadcast","counters":{"bytes_received":10,"bytes_sent":20}},"lo":{"type":"loopback","counters":{"bytes_received":99}}}}}' "$k" "$n" "$(cat "$f")"; k=','; done; echo ']' ;;
    'list ^'*) n="${2#^}"; tr a-z A-Z < "$m/${n%\$}" ;;
    'info '*) [ -e "$m/$2" ] ;;
    '--version') echo 6.0.4 ;;
    'config get '*) [ -e "$m/$3" ] && [ "$3" != sv99 ] && echo 1 || exit 1 ;;
    'init '*) [ -e "$r/ladefehler" ] && { echo 'Error: image not found' >&2; exit 1; }; cat > "$r/init-$3"; echo Stopped > "$m/$3" ;;
    'start '*|'restart '*) echo Running > "$m/$2" ;;
    'stop '*) echo Stopped > "$m/$2" ;;
    'delete '*) rm -f "$m/$3" ;;
    'exec '*) cat > "$r/exec" ;;
    'query '*) cat "$r/pool" 2>/dev/null || echo '{"space":{"used":1073741824,"total":107374182400}}' ;;
    'storage show '*|'network show '*) [ -e "$r/eingerichtet" ] ;;
    'network create '*) touch "$r/eingerichtet" ;;
    'network forward list '*) if [ -e "$r/fw" ]; then echo '[{"listen_address":"203.0.113.5"}]'; else echo '[]'; fi ;;
    'network forward create '*) touch "$r/fw" ;;
    'network forward edit '*) cat > "$r/forward-$5" ;;
esac
STUB
stub ip <<'STUB'
case "$*" in
    '-4 -o route get'*) echo '1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.5 uid 0' ;;
    '-4 -o addr show') printf '2: eth0    inet 203.0.113.5/24 scope global eth0\n2: eth0    inet 8.8.4.4/32 scope global eth0\n3: wg0    inet 10.10.0.1/24 scope global wg0\n' ;;
    '-4 route show table all') printf 'default via 203.0.113.1 dev eth0\n10.214.0.0/16 dev wg0\n' ;;
esac
STUB
stub ss <<'STUB'
printf 'tcp   LISTEN 0      4096         0.0.0.0:20005      0.0.0.0:*\n'
STUB
stub apt-cache <<'STUB'
[ -e "$r/alt" ] && printf 'incus:\n  Candidate: (none)\n' || printf 'incus:\n  Candidate: 6.0.4-2\n'
STUB
stub iptables <<'STUB'
case "$*" in *' -D '*|*' -C '*) exit 1 ;; esac
STUB
stub ip6tables <<'STUB'
case "$*" in *' -C '*) exit 1 ;; esac
STUB
for b in apt-get systemctl modprobe; do stub "$b" <<< 'exit 0'; done
n=0; schlecht=0
h() { SERNUVIO_VM_TEST="$r" SERNUVIO_VM="$1" php "$hier/deploy/sernuvio-vm" "${@:2}" 2>&1; }
ist() { n=$((n + 1)); case "$2" in *"$3"*) ;; *) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$3" "${2: -400}" ;; esac; }
nicht() { n=$((n + 1)); case "$2" in *"$3"*) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  darf nicht vorkommen: %s\n' "$1" "$3" ;; esac; }
HASH="\$6\$abcdefgh\$$(printf 'x%.0s' {1..86})"
neu() { printf '{"action":"%s","id":%s,"type":"%s","image":"%s","hostname":"%s","password":"%s","ssh_keys":[%s],"cpu":2,"memory":%s,"disk":%s}' "${8:-create}" "$1" "${2:-vm}" "${3:-debian-13}" "${4:-web}" "${5:-$HASH}" "${6:-}" "${7:-2048}" "${9:-20}"; }

ist 'vor der Einrichtung' "$(h '{"action":"status"}')" '"installed":false'
ist 'ohne Einrichtung kein Auftrag' "$(h "$(neu 1)")" '"error":"not_installed"'
mv "$r/bin/incus" "$r/incus"; touch "$r/alt"
ist 'zu altes System' "$(h '' --setup --size=20)" 'Debian ab 13'
mv "$r/incus" "$r/bin/incus"; rm "$r/alt"
mkdir -p "$r/run/systemd"; touch "$r/run/systemd/container"
ist 'im Container nicht' "$(h '' --setup --size=20)" 'selbst ein Container'
rm "$r/run/systemd/container"
rm "$r/dev/kvm"; ist 'ohne KVM eine Meldung' "$(h '' --setup --size=100)" '/dev/kvm fehlt'; touch "$r/dev/kvm"
ist 'Ordner für alle betretbar' "$(ls -ld "$r/var/lib/sernuvio")" 'drwxr-xr-x'
ist 'Stand nur für root' "$(ls -ld "$r/var/lib/sernuvio/vms")" 'drwx------'
ini="$(cat "$r/etc/sernuvio/vm.ini")"
ist 'Größe gemerkt' "$ini" 'pool_gb = 100'
ist 'belegtes Netz gemieden' "$ini" 'subnet = 10.88.214'
a="$(cat "$r/aufrufe")"
ist 'eigener Speicher' "$a" 'incus storage create sernuvio lvm size=100GiB'
ist 'eigenes Netz ohne IPv6' "$a" 'ipv6.address=none'
ist 'privates Netz zu' "$a" 'iptables -w -A SERNUVIO-VM-FOR -i svbr0 -d 10.0.0.0/8 -m conntrack --ctstate NEW -j REJECT'
ist 'Dienste des Servers zu' "$a" 'iptables -w -A SERNUVIO-VM-INP -i svbr0 -d 10.0.0.0/8 -j REJECT'
ist 'IPv6 zu' "$a" 'ip6tables -w -I INPUT 1 -i svbr0 -j DROP'

ist 'anlegen' "$(h "$(neu 1 vm debian-13 web "$HASH" '"ssh-ed25519 AAAAC3Nza a@b"')")" '"ok":true'
i="$(cat "$r/init-sv1")"
ist 'Grenze für RAM' "$i" '"limits.memory":"2048MiB"'
ist 'Platte im eigenen Speicher' "$i" '"pool":"sernuvio","size":"20GiB"'
ist 'keine fremde Adresse' "$i" '"security.ipv4_filtering":"true","security.port_isolation":"true"'
ist 'Passwort per SSH aus' "$i" '\"ssh_pwauth\":false'
ist 'Kennzeichen' "$i" '"user.sernuvio":"1"'
s="$(h '{"action":"status"}')"
ist 'läuft' "$s" '"sv1":{"status":"running"'
ist 'Auftrag fertig' "$s" '"action":"create","state":"done"'
nicht 'kein Hash im Stand' "$s" 'xxxxxxxx'
nicht 'kein Hash auf der Platte' "$(cat "$r/var/lib/sernuvio/vms/sv1.json")" 'xxxxxxxx'
nicht 'kein Hash in Befehlen' "$(cat "$r/aufrufe")" 'xxxxxxxx'
ist 'Loopback zählt nicht' "$s" '"received":10,"sent":20'
ist 'zweite Adresse des Servers' "$s" '"extra":["8.8.4.4"]'
ist 'zweimal geht nicht' "$(h "$(neu 1)")" '"error":"exists"'
ist 'SSH von selbst erreichbar' "$s" '"ports":[{"protocol":"tcp","listen":20000,"target":22}]'
ist 'Container' "$(h "$(neu 2 container)")" '"ok":true'
ist 'Container ohne Rechte' "$(cat "$r/init-sv2")" '"security.privileged":"false"'
ist 'andere Adresse' "$(cat "$r/init-sv2")" '10.88.214.11'
rm "$r/dev/kvm"; ist 'VM ohne KVM' "$(h "$(neu 3)")" '"error":"no_kvm"'; touch "$r/dev/kvm"
ist 'fremdes Image' "$(h "$(neu 3 vm https://evil)")" '"error":"image"'
ist 'Name mit Sonderzeichen' "$(h "$(neu 3 vm debian-13 'a;b')")" '"error":"hostname"'
ist 'Klartext als Kennwort' "$(h "$(neu 3 vm debian-13 web geheim)")" '"error":"password"'
ist 'Schlüssel mit Zeilenumbruch' "$(h "$(neu 3 vm debian-13 web "$HASH" '"ssh-rsa AAAA x\ny"')")" '"error":"ssh_key"'
ist 'RAM reicht nicht' "$(h "$(neu 3 vm debian-13 web "$HASH" '' 12000)")" '"error":"memory_full","detail":"11264"'
ist 'Platte reicht nicht' "$(h "$(neu 3 vm debian-13 web "$HASH" '' 512 create 60)")" '"error":"disk_full","detail":"55"'
touch "$r/ladefehler"; h "$(neu 4)" >/dev/null; rm "$r/ladefehler"
ist 'Grund steht da' "$(h '{"action":"status"}')" '"state":"failed","error":"image not found"'
ist 'noch einmal versuchen' "$(h "$(neu 4)")" '"ok":true'

ist 'laufende VM nicht ändern' "$(h '{"action":"resize","id":1,"cpu":4,"memory":4096,"disk":30}')" '"error":"must_stop"'
h '{"action":"stop","id":1}' >/dev/null
ist 'Platte nur größer' "$(h '{"action":"resize","id":1,"cpu":4,"memory":4096,"disk":10}')" '"error":"disk"'
h '{"action":"resize","id":1,"cpu":4,"memory":4096,"disk":30}' >/dev/null
ist 'geändert' "$(cat "$r/aufrufe")" 'incus config device set sv1 root size=30GiB'
h '{"action":"snapshot","id":1,"snapshot":"s-1"}' >/dev/null
ist 'Schnappschuss' "$(cat "$r/aufrufe")" 'incus snapshot create sv1 s-1'
ist 'Name des Schnappschusses' "$(h '{"action":"restore","id":1,"snapshot":"--force"}')" '"error":"snapshot"'
echo '{"space":{"used":95,"total":100}}' > "$r/pool"
ist 'Speicher fast voll' "$(h '{"action":"snapshot","id":1,"snapshot":"s-2"}')" '"error":"pool_low"'; rm "$r/pool"
h "{\"action\":\"password\",\"id\":1,\"password\":\"$HASH\"}" >/dev/null
ist 'Kennwort über die Eingabe' "$(cat "$r/exec")" 'root:$6$abcdefgh'
ist 'täglich' "$(h '{"action":"auto","id":1,"enabled":true,"days":7}')" '"ok":true'

ist 'Port weiterleiten' "$(h '{"action":"network","id":1,"ports":[{"protocol":"tcp","listen":20011,"target":80}],"address":""}')" '"ok":true'
ist 'Ziel stimmt' "$(cat "$r/forward-203.0.113.5")" '"listen_port":"20011","target_port":"80","protocol":"tcp","target_address":"10.88.214.10"'
ist 'Port vergeben' "$(h '{"action":"network","id":2,"ports":[{"protocol":"tcp","listen":20011,"target":22}],"address":""}')" '"error":"port_used"'
ist 'Port des Servers' "$(h '{"action":"network","id":2,"ports":[{"protocol":"tcp","listen":20005,"target":22}],"address":""}')" '"error":"port_used"'
ist 'Port 443 nie' "$(h '{"action":"network","id":2,"ports":[{"protocol":"tcp","listen":443,"target":443}],"address":""}')" '"error":"listen"'
ist 'Adresse des Panels nie' "$(h '{"action":"network","id":2,"ports":[],"address":"203.0.113.5"}')" '"error":"address"'
ist 'eigene Adresse' "$(h '{"action":"network","id":2,"ports":[],"address":"8.8.4.4"}')" '"ok":true'
ist 'Adresse nur einmal' "$(h '{"action":"network","id":1,"ports":[],"address":"8.8.4.4"}')" '"error":"address"'

echo Running > "$r/maschinen/sv99"
ist 'fremde Maschine' "$(h '{"action":"stop","id":99}')" '"error":"unknown"'
h '{"action":"delete","id":99}' >/dev/null
[ -e "$r/maschinen/sv99" ]; ist 'fremde Maschine bleibt' "$?" 0
h '{"action":"delete","id":2}' >/dev/null
[ -e "$r/maschinen/sv2" ] || [ -e "$r/var/lib/sernuvio/vms/sv2.json" ]; ist 'gelöscht' "$?" 1
ist 'unbekannter Auftrag' "$(h '{"action":"sh"}')" '"error"'
printf '%s Prüfungen, %s fehlgeschlagen\n' "$n" "$schlecht"
[ "$schlecht" -eq 0 ]
