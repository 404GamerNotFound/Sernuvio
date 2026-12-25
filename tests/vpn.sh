#!/usr/bin/env bash
# Prüft deploy/sernuvio-vpn mit nachgebauten Befehlen in einem Wegwerfordner.
# Braucht kein root und ändert nichts am System: bash tests/vpn.sh
set -u
hier="$(cd "$(dirname "$0")/.." && pwd)"
r="$(mktemp -d)"; trap 'rm -rf "$r"' EXIT
mkdir -p "$r"/{bin,run} "$r"/etc/{sernuvio,wireguard,systemd/system}
A='AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='; B='BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBA='; P='PPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPPA='
stub() { { echo '#!/bin/bash'; echo "r='$r'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
stub wg <<STUB
case "\$*" in
    'show interfaces') echo 'wg0 wg-admin' ;;
    'show wg0 allowed-ips') printf 'x=\t10.10.0.2/32 fd00::2/128\ny=\t10.10.0.3/32 0.0.0.0/0\n' ;;
    'show wg-admin dump') printf 'priv\tpub\t51871\toff\n$A\t(none)\t203.0.113.9:1\t10.213.77.2/32\t1700000000\t1\t2\toff\n' ;;
    genkey) echo '$P' ;;
    pubkey) cat >/dev/null; echo '$B' ;;
    syncconf*) cat >/dev/null ;;
esac
STUB
stub ip <<'STUB'
case "$*" in
    '-o route get 10.10.0.2') echo '10.10.0.2 dev wg0 src 10.10.0.1 uid 0' ;;
    '-o route get'*) echo "$4 via 192.0.2.1 dev eth0 src 192.0.2.2" ;;
    '-o -4 addr show dev wg0') echo '3: wg0    inet 10.10.0.1/24 scope global wg0' ;;
    '-4 route show table all') printf 'default via 192.0.2.1 dev eth0\n10.10.0.0/24 dev wg0\n'; [ -e "$r/belegt" ] && echo '10.213.0.0/16 dev eth1' ;;
esac
STUB
stub systemctl <<'STUB'
case "$*" in
    *firewalld) [ -e "$r/firewalld" ] ;;
    is-active*) [ -e "$r/laeuft" ] ;;
    'restart wg-quick@wg-admin') [ -e "$r/startfehler" ] && exit 1; touch "$r/laeuft" ;;
    stop*|disable*) rm -f "$r/laeuft" ;;
esac
STUB
stub wg-quick <<'STUB'
STUB
stub ufw <<'STUB'
[ "$1" = status ] && printf 'Status: active\n[ 1] Anywhere on wg-admin ALLOW IN Anywhere # sernuvio-vpn\n[ 2] 22/tcp ALLOW IN Anywhere\n[ 3] 51871/udp ALLOW IN Anywhere # sernuvio-vpn\n'
exit 0
STUB
stub iptables <<'STUB'
case "$*" in *' -D '*|*' -C '*) exit 1 ;; esac
[ -e "$r/regelfehler" ] && [[ "$*" == *MASQUERADE* ]] && exit 1
exit 0
STUB
stub sysctl <<'STUB'
[ "$1" = -n ] && echo 0
exit 0
STUB
n=0; schlecht=0
h() { SERNUVIO_VPN_TEST="$r" SERNUVIO_VPN="$1" php "$hier/deploy/sernuvio-vpn" "${@:2}" 2>&1; }
ist() { n=$((n + 1)); case "$2" in *"$3"*) ;; *) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$3" "$2" ;; esac; }
nicht() { n=$((n + 1)); case "$2" in *"$3"*) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  darf nicht vorkommen: %s\n' "$1" "$3" ;; esac; }
neu() { printf '{"action":"add","servers":[%s],"name":"%s","owner":3,"owner_name":"Alex","key":"%s"}' "${3-\"10.10.0.2\"}" "$1" "$2"; }
conf="$r/etc/wireguard/wg-admin.conf"

s="$(h '{"action":"status","servers":["10.10.0.2"]}')"
ist 'Netz der Server erkannt' "$s" '"cluster":{"dev":"wg0","nets":["10.10.0.0/24"]}'
ist 'ohne VPN kein Verbund' "$(h '{"action":"status","servers":["10.99.0.2"]}')" '"cluster":null'
ist 'ohne Verbund kein Gerät' "$(h "$(neu Mac "$A" '"10.99.0.2"')")" '"error":"no_cluster"'
ist 'öffentliche Adresse zählt nicht' "$(h "$(neu Mac "$A" '"8.8.8.8"')")" '"error":"no_cluster"'
for x in 'kurz' "${A%=}\\nPostUp = id" "${A%AA=}AB="; do ist "Schlüssel abgelehnt: $x" "$(h "$(neu Mac "$x")")" '"error":"request"'; done
ist 'Zeilenumbruch im Namen' "$(h "$(neu 'a\nPostUp = id' "$A")")" '"error":"request"'
touch "$r/firewalld"; ist 'firewalld' "$(h "$(neu Mac "$A")")" '"error":"firewalld"'; rm "$r/firewalld"
nicht 'bis hier nichts geschrieben' "$(ls "$r/etc/wireguard")" conf

touch "$r/belegt"
ist 'belegtes Netz gemieden' "$(h "$(neu Mac "$A")")" '"new":{"ip":"172.29.213.2"'
rm "$r/belegt"
h "{\"action\":\"remove\",\"id\":\"$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["devices"][0]["id"];' "$r/etc/sernuvio/admin-vpn.json")\"}" >/dev/null
nicht 'letztes Gerät weg, Konfiguration weg' "$(ls "$r/etc/wireguard")" .conf
: > "$r/aufrufe"
s="$(h "$(neu Mac "$A")")"
ist 'Gerät angelegt' "$s" "\"new\":{\"ip\":\"10.213.77.2\",\"server_key\":\"$B\",\"server_ip\":\"10.213.77.1\",\"port\":51871,\"nets\":[\"10.10.0.0/24\"]}"
ist 'nur die eigene Adresse' "$(cat "$conf")" "AllowedIPs = 10.213.77.2/32"
ist 'Konfiguration nur für root' "$(ls -l "$conf" "$r/etc/wireguard/wg-admin.key" | cut -c1-10 | sort -u)" '-rw-------'
ist 'startet nach dem Netz der Server' "$(cat "$r"/etc/systemd/system/*/sernuvio.conf)" 'After=wg-quick@wg0.service'
ist 'Firewall geöffnet' "$(cat "$r/aufrufe")" 'ufw allow 51871/udp comment sernuvio-vpn'
ist 'eigene Regeln ersetzt' "$(cat "$r/aufrufe")" 'ufw --force delete 3'
nicht 'fremde Regel bleibt' "$(cat "$r/aufrufe")" 'delete 2'
nicht 'privater Schlüssel nie in der Antwort' "$s" "$P"
nicht 'wg0 wird nie geändert' "$(cat "$r/aufrufe")" 'wg set'

: > "$r/aufrufe"
ist 'zweites Gerät' "$(h "$(neu Handy "$B")")" '"new":{"ip":"10.213.77.3"'
ist 'ohne Neustart' "$(cat "$r/aufrufe")" 'wg syncconf wg-admin'
nicht 'ohne Neustart (2)' "$(cat "$r/aufrufe")" 'systemctl restart'
ist 'derselbe Schlüssel zweimal' "$(h "$(neu Kopie "$B")")" '"error":"request"'

: > "$r/aufrufe"
h '' --up; s="$(cat "$r/aufrufe")"
ist 'nur ins Netz der Server' "$s" '-A SERNUVIO-VPN -i wg-admin -o wg0 -s 10.213.77.0/24 -d 10.10.0.0/24 -j ACCEPT'
ist 'sonst nirgendwohin' "$s" '-A SERNUVIO-VPN -i wg-admin -j DROP'
ist 'Geräte nicht von außen erreichbar' "$s" '-A SERNUVIO-VPN -o wg-admin -j DROP'
ist 'andere Server leiten nicht über diesen' "$s" '-i wg0 -m conntrack --ctstate NEW -j DROP'
ist 'NAT' "$s" '-s 10.213.77.0/24 -o wg0 -j MASQUERADE'
ist 'Weiterleitung erst nach den Regeln' "$(tail -2 "$r/aufrufe" | head -1)" 'net/ipv4/conf/wg-admin/forwarding=1'
nicht 'nie für alle Schnittstellen' "$s" 'ip_forward'

vorher="$(cat "$conf")"
touch "$r/regelfehler"
ist 'Regelfehler' "$(h "$(neu Drittes "$P")")" '"error":"apply"'
ist 'voriger Stand zurück' "$(cat "$conf")" "$vorher"
rm "$r/regelfehler"
ist 'unbekanntes Gerät' "$(h '{"action":"remove","id":"ffffffffffff"}')" '"error":"unknown_device"'
ist 'Handshake' "$(h '{"action":"status","servers":["10.10.0.2"]}')" '"seen":1700000000'
ist 'Argumente abgelehnt' "$(h '{"action":"status"}' --x)" '"error":"request"'
echo "$n Prüfungen, $schlecht fehlgeschlagen"
[ "$schlecht" -eq 0 ]
