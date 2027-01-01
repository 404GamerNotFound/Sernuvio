#!/usr/bin/env bash
# Prüft deploy/sernuvio-vm mit nachgebauten Befehlen in einem Wegwerfordner.
# Braucht kein root und ändert nichts am System: bash tests/vm.sh
set -u
. "$(cd "$(dirname "$0")/.." && pwd)"/deploy/lang.sh; sprache_waehlen de; export SV_LANG; export -f txt   # geprüft werden die deutschen Meldungen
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
    'init '*' --empty '*) cat > "$r/init-$2"; echo Stopped > "$m/$2" ;;
    'init '*) [ -e "$r/ladefehler" ] && { echo 'Error: image not found' >&2; exit 1; }; cat > "$r/init-$3"; echo Stopped > "$m/$3" ;;
    'start '*) [ -e "$r/qemufehler" ] && { echo "Error: Failed to run: forklimits limit=memlock:unlimited -- /usr/bin/qemu-system-x86_64 $(printf 'x%.0s' {1..900}) : : exit status 1" >&2; exit 1; }; if grep -q svboot "$r/init-$2" && [ ! -e "$r/cd-weg-$2" ]; then echo Stopped > "$m/$2"; else echo Running > "$m/$2"; fi ;;
    'config device remove '*) touch "$r/cd-weg-$4" ;;
    'restart '*) echo Running > "$m/$2" ;;
    'stop '*) echo Stopped > "$m/$2" ;;
    'delete '*) rm -f "$m/$3" ;;
    'exec '*) cat > "$r/exec" ;;
    'query /1.0') echo "{\"api_extensions\":[\"cpu_hotplug\"$(cat "$r/erweiterung" 2>/dev/null)]}" ;;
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
for b in rm cp chmod; do ln -s "$(command -v "$b")" "$r/bin/$b"; done
stub iptables-restore <<'STUB'
cat > "$r/desktop"
STUB
stub 7z <<'STUB'
ziel=''; for a in "$@"; do case "$a" in -o*) ziel="${a#-o}" ;; esac; done
case "$*" in
    'e -so'*install.wim) cat "$r/wim" ;;
    'e -so'*) exit 1 ;;
    *virtio.iso*) for v in 2k16 2k19 2k22 2k25; do for d in vioscsi NetKVM Balloon vioserial viorng vioinput; do mkdir -p "$ziel/$d/$v/amd64"; echo x > "$ziel/$d/$v/amd64/$d.inf"; done; done ;;
    *) mkdir -p "$ziel/boot" "$ziel/EFI/Microsoft/Boot" "$ziel/sources"; head -c 300 /dev/zero > "$ziel/sources/boot.wim"; touch "$ziel/boot/etfsboot.com" "$ziel/EFI/Microsoft/Boot/efisys_noprompt.bin" ;;
esac
STUB
stub wimlib-imagex <<'STUB'
case "$4" in *' /sernuvio') q="${4#--command=add }"; cp -R "${q% /sernuvio}" "$r/dazu" ;; esac
STUB
stub genisoimage <<'STUB'
aus=''; while [ $# -gt 1 ]; do [ "$1" = -o ] && aus="$2"; shift; done
[ -e "$1/sernuvio/unattend.xml" ] && { rm -rf "$r/antworten"; cp -R "$1/sernuvio" "$r/antworten"; }
echo iso > "$aus"
STUB
stub curl <<'STUB'
while [ $# -gt 1 ]; do [ "$1" = -o ] && echo treiber > "$2"; shift; done
STUB
for b in apt-get systemctl modprobe; do stub "$b" <<< 'exit 0'; done
stub dpkg-query <<< 'case " $(cat "$r/fehlende" 2>/dev/null) " in *" ${@: -1} "*) exit 1 ;; esac; printf installed'
n=0; schlecht=0
h() { SERNUVIO_VM_TEST="$r" SERNUVIO_VM="$1" php "$hier/deploy/sernuvio-vm" "${@:2}" 2>&1; }
ist() { n=$((n + 1)); case "$2" in *"$3"*) ;; *) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$3" "$(printf '%s' "$2" | tail -c 400)" ;; esac; }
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
nicht 'altes Incus kennt die Einstellung nicht' "$i" 'memory.hotplug'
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
printf ',"limits_memory_hotplug"' > "$r/erweiterung"
mkdir -p "$r/var/log/incus/sv4"; printf 'qemu-system-x86_64: warning: egal\nqemu-system-x86_64: -spice unix=on: invalid option\n' > "$r/var/log/incus/sv4/qemu.log"
touch "$r/qemufehler"; echo 'ovmf qemu-system-modules-spice' > "$r/fehlende"; : > "$r/aufrufe"; h "$(neu 4)" >/dev/null; rm "$r/qemufehler" "$r/fehlende"
qemu="$(h '{"action":"status"}')"; ist 'Grund aus dem Protokoll von QEMU' "$qemu" '-spice unix=on: invalid option'; ist 'Ende der Meldung' "$qemu" 'exit status 1'; nicht 'ohne Warnungen' "$qemu" 'warning: egal'
ist 'ohne Speicherreserve, sonst zu wenig Adressen auf 36-Bit-Prozessoren' "$(cat "$r/init-sv4")" '"limits.memory.hotplug":"false"'
ist 'fehlende Pakete nachgeholt' "$(cat "$r/aufrufe")" 'apt-get install -y -q ovmf qemu-system-modules-spice'
: > "$r/aufrufe"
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
# --- Windows
export SERNUVIO_VM_SHA; SERNUVIO_VM_SHA="$(echo treiber | shasum -a 256 | cut -d' ' -f1)"
printf 'Projekt: %s/panel\n' "$r" > "$r/etc/sernuvio/installed"; mkdir -p "$r/panel/storage/vm-iso"
wim() { php -r '$x = mb_convert_encoding("<WIM><IMAGE INDEX=\"1\"><WINDOWS><ARCH>$argv[2]</ARCH><EDITIONID>ServerStandardEval</EDITIONID><INSTALLATIONTYPE>Server Core</INSTALLATIONTYPE><LANGUAGES><LANGUAGE>de-DE</LANGUAGE><DEFAULT>de-DE</DEFAULT></LANGUAGES><VERSION><BUILD>$argv[3]</BUILD></VERSION></WINDOWS><NAME>Standard</NAME></IMAGE><IMAGE INDEX=\"2\"><WINDOWS><ARCH>$argv[2]</ARCH><INSTALLATIONTYPE>$argv[4]</INSTALLATIONTYPE></WINDOWS><DISPLAYNAME>Standard &amp; Desktop</DISPLAYNAME></IMAGE></WIM>", "UTF-16LE", "UTF-8");
    file_put_contents($argv[1], "MSWIM\0\0\0" . str_repeat("\0", 64) . substr(pack("P", strlen($x)), 0, 7) . "\0" . pack("P", 3000000) . str_repeat("\0", 120) . str_repeat("a", 3000000 - 208) . $x);' "$r/wim" "$@"; }
hoch() { echo iso > "$r/panel/storage/vm-iso/00112233aabbccdd.iso"; h '{"action":"windows-import","upload":"00112233aabbccdd"}'; }
win() { printf '{"action":"%s","id":%s,"type":"vm","image":"windows-2025","edition":%s,"hostname":"buero-server-nord","password":"%s","product_key":"%s","cpu":2,"memory":4096,"disk":32%s}' "${5:-create}" "$1" "${2:-2}" "${3:-Geheim<&1234}" "${4:-}" "${6:-,\"rdp_from\":[\"198.51.100.7\"]}"; }
ist 'Windows ohne ISO' "$(h "$(win 20)")" '"error":"windows_missing"'
ist 'fremder Pfad' "$(h '{"action":"windows-import","upload":"../../etc/passwd"}')" '"error":"request"'
ln -s "$r/pool" "$r/panel/storage/vm-iso/00112233aabbccdd.iso"
ist 'Verknüpfung' "$(h '{"action":"windows-import","upload":"00112233aabbccdd"}')" '"error":"upload"'; rm -f "$r/panel/storage/vm-iso/00112233aabbccdd.iso"
wim 9 26100 Client; hoch >/dev/null
ist 'kein Server' "$(h '{"action":"status"}')" '"state":"failed","step":"read","error":"not_windows"'
wim 12 26100 Server; hoch >/dev/null
ist 'falscher Prozessor' "$(h '{"action":"status"}')" '"error":"not_x64"'
wim 9 26100 Server; SERNUVIO_VM_SHA=x hoch >/dev/null
ist 'Treiber verändert' "$(h '{"action":"status"}')" '"step":"drivers","error":"Die Pr'
ist 'angenommen' "$(hoch)" '"ok":true'
s="$(h '{"action":"status"}')"
ist 'steht zur Auswahl' "$s" '"windows-2025":{"language":"de-DE","eval":true'
ist 'Editionen' "$s" '{"index":2,"name":"Standard & Desktop","core":false'
ist 'Vorbereitung fertig' "$s" '"job":{"state":"done"'
ist 'nichts bleibt liegen' "$(ls "$r/var/lib/sernuvio/vm-windows" | tr '\n' ' ')" 'drivers job.json windows-2025-boot.iso windows-2025.iso windows-2025.json '
ist 'Treiber in der Start-CD' "$(find "$r/dazu" -name '*.inf' | wc -l)" '6'
ist 'Windows-Zeilenenden' "$(od -c "$r/dazu/install.cmd" | head -1)" '\r  \n'
nicht 'nur ASCII' "$(LC_ALL=C grep -c '[^ -~[:space:]]' "$r/dazu/install.cmd" | sed 's/^0$//')" '1'
ist 'schwaches Kennwort' "$(h "$(win 20 2 nurkleinbuchstaben)")" '"error":"password_windows"'
ist 'Edition' "$(h "$(win 20 7)")" '"error":"edition"'
ist 'Produktschlüssel' "$(h "$(win 20 2 'Geheim<&1234' 'AAAAA')")" '"error":"product_key"'
ist 'fremde Quelle' "$(h "$(win 20 2 'Geheim<&1234' '' create ',"rdp_from":["1.2.3.4 -j ACCEPT"]')")" '"error":"rdp_from"'
ist 'Windows anlegen' "$(h "$(win 20)")" '"ok":true'
s="$(h '{"action":"status"}')"
ist 'Windows läuft' "$s" '"sv20":{"status":"running","job":{"action":"create","state":"done"'
ist 'Remotedesktop von selbst' "$s" '"target":3389}]'
ist 'nur für eine Adresse' "$(cat "$r/desktop")" '--dport 3389 -s 198.51.100.7 -j ACCEPT'
ist 'für alle anderen zu' "$(cat "$r/desktop")" '-p tcp --dport 3389 -j DROP'
i="$(cat "$r/init-sv20")"
ist 'Windows ohne Speicherreserve' "$i" '"limits.memory.hotplug":"false"'
ist 'erst die Platte, dann die CD' "$i" '"boot.priority":"10"'
ist 'eigener Anschluss' "$i" 'unix:/run/incus/sv20/sernuvio.qmp,server=on,wait=off'
ist 'CDs wieder weg' "$(cat "$r/aufrufe")" 'incus config device remove sv20 svconfig'
ist 'Kennwort-CD gelöscht' "$(ls "$r/var/lib/sernuvio/vms" | grep -c config || true)" '0'
nicht 'kein Kennwort im Stand' "$(cat "$r/var/lib/sernuvio/vms/sv20.json")" 'Geheim'
nicht 'kein Kennwort in Befehlen' "$(cat "$r/aufrufe")" 'Geheim'
ist 'Rechnername gekürzt' "$(cat "$r/antworten/unattend.xml")" '<ComputerName>buero-server-no</ComputerName>'
ist 'Edition gewählt' "$(cat "$r/antworten/settings.cmd")" 'set EDITION=2'
ist 'Antworten sind gültiges XML' "$(php -r 'echo simplexml_load_file($argv[1]) ? "ja" : "nein";' "$r/antworten/unattend.xml")" 'ja'
ist 'Kennwort lesbar für Windows' "$(php -r 'preg_match("#<AdministratorPassword><Value>([^<]+)#", file_get_contents($argv[1]), $m); echo mb_convert_encoding(base64_decode($m[1]), "UTF-8", "UTF-16LE");' "$r/antworten/unattend.xml")" 'Geheim<&1234AdministratorPassword'
ist 'Adressen ändern' "$(h '{"action":"desktop","id":20,"rdp_from":["203.0.113.0/24"]}')" '"ok":true'
ist 'neue Adresse gilt' "$(cat "$r/desktop")" '-s 203.0.113.0/24 -j ACCEPT'
ist 'nicht für Linux' "$(h '{"action":"desktop","id":1,"rdp_from":[]}')" '"error":"request"'
ist 'Kennwort nur in Windows' "$(h "{\"action\":\"password\",\"id\":20,\"password\":\"$HASH\"}")" '"error":"request"'
ist 'Bildschirm nur bei Windows' "$(h '{"action":"screen","id":1}')" '"error":"unknown"'

# Bildschirm gegen ein nachgebautes QEMU: nimmt die offene Datei entgegen und schreibt ein Bild hinein
mkdir -p "/tmp/sv$$"; mkdir -p "$r/run/incus"; ln -s "/tmp/sv$$" "$r/run/incus/sv20"
cat > "$r/qemu.php" <<'QEMU'
<?php
$l = socket_create(AF_UNIX, SOCK_STREAM, 0); socket_bind($l, $argv[1]); socket_listen($l);
$s = socket_accept($l); socket_write($s, "{\"QMP\":{}}\n"); $datei = null;
while (true) {
    $m = ['controllen' => socket_cmsg_space(SOL_SOCKET, SCM_RIGHTS, 1), 'buffer_size' => 65536];
    if (@socket_recvmsg($s, $m) < 1) { break; }
    if (isset($m['control'][0]['data'][0])) { $datei = $m['control'][0]['data'][0]; }
    $r = json_decode($m['iov'][0], true); file_put_contents($argv[2], $m['iov'][0], FILE_APPEND);
    if ($r['execute'] === 'screendump') { $d = "P6\n2 1\n255\n\xff\x00\x00\x00\x00\xff"; is_resource($datei) ? fwrite($datei, $d) : socket_write($datei, $d); is_resource($datei) && fflush($datei); }
    socket_write($s, "{\"event\":\"X\"}\n{\"return\":{}}\n");
}
QEMU
php "$r/qemu.php" "/tmp/sv$$/sernuvio.qmp" "$r/qmp" & qemu=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do [ -e "/tmp/sv$$/sernuvio.qmp" ] && break; sleep .2; done
b="$(h '{"action":"screen","id":20,"events":[{"key":"KeyA","down":true},{"key":"$(id)","down":true},{"x":99999,"y":5,"button":0,"down":true}]}')"
( sleep 5; kill "$qemu" 2>/dev/null ) & wait "$qemu" 2>/dev/null; rm -rf "/tmp/sv$$"
ist 'Bild' "$b" '"width":2,"height":1,"png":"'
ist 'gültiges PNG' "$(printf '%s' "$b" | php -r '$p = json_decode(stream_get_contents(STDIN), true); $i = getimagesizefromstring(base64_decode($p["png"])); echo $i[0], "x", $i[1], " ", $i["mime"];')" '2x1 image/png'
ist 'Taste' "$(cat "$r/qmp")" '"qcode","data":"a"'
nicht 'unbekannte Taste' "$(cat "$r/qmp")" 'id)'
ist 'Maus bleibt im Bild' "$(cat "$r/qmp")" '"axis":"x","value":32767'
ist 'auf Linux wechseln' "$(h "$(neu 20 vm debian-13 web "$HASH" '' 2048 rebuild 32)")" '"ok":true'
ist 'dann wieder SSH' "$(h '{"action":"status"}' | grep -o '"sv20".*' | cut -c1-400)" '"target":22}]'
nicht 'Regel ist weg' "$(cat "$r/desktop")" '3389'
ist 'ISO löschen' "$(h '{"action":"windows-delete","image":"windows-2025"}')" '"ok":true'
nicht 'nicht mehr zur Auswahl' "$(h '{"action":"status"}')" 'windows-2025'
rm -f "$r/eingerichtet"; echo 12884901888 > "$r/frei"; : > "$r/aufrufe"
ist 'zu wenig Platz' "$(h '' --setup)" '12 GB'
nicht 'dann keine Pakete' "$(cat "$r/aufrufe")" 'apt-get install'
printf '%s Prüfungen, %s fehlgeschlagen\n' "$n" "$schlecht"
[ "$schlecht" -eq 0 ]
