#!/usr/bin/env bash
# Prüft deploy/sernuvio-protect mit nachgebautem Fail2ban in einem Wegwerfordner.
# Braucht kein root und ändert nichts am System: bash tests/protect.sh
set -u
hier="$(cd "$(dirname "$0")/.." && pwd)"
r="$(mktemp -d)"; trap 'rm -rf "$r"' EXIT
mkdir -p "$r"/{bin,run} "$r"/etc/{fail2ban/jail.d,apt/apt.conf.d,sernuvio}
printf '[DEFAULT]\nbantime = 1h\nfindtime = 10m\nmaxretry = 5\nignoreip = 127.0.0.1/8 ::1 10.8.0.1/24 \n\n[recidive]\nbantime = 1w\n' > "$r/etc/fail2ban/jail.d/sernuvio.conf"
cat > "$r/bin/fail2ban-client" <<STUB
#!/bin/bash
echo "\$*" >> "$r/aufrufe"
case "\$*" in
    status) printf 'Status\n|- Number of jail:\t2\n\`- Jail list:\tsshd, recidive\n' ;;
    'status sshd') printf 'Status for the jail: sshd\n|- Filter\n|  |- Currently failed:\t2\n|  \`- Total failed:\t9\n\`- Actions\n   |- Currently banned:\t2\n   |- Total banned:\t7\n   \`- Banned IP list:\t203.0.113.5 2001:db8::1\n' ;;
    'status recidive') printf '   |- Currently banned:\t0\n   \`- Banned IP list:\t\n' ;;
    -t) [ ! -e "$r/kaputt" ] ;;
esac
STUB
printf '#!/bin/bash\nexit 0\n' > "$r/bin/unattended-upgrade"
cat > "$r/bin/apt-config" <<STUB
#!/bin/bash
f="$r/etc/apt/apt.conf.d/52sernuvio-auto-upgrades"
[ -e "$r/uebersteuert" ] && { echo "W='1'"; exit; }
[ -f "\$f" ] && echo "W='\$(sed -n 's/.*Unattended-Upgrade "\(.*\)";/\1/p' "\$f")'"
STUB
chmod +x "$r"/bin/*
n=0; schlecht=0
h() { SERNUVIO_PROTECT_TEST="$r" SERNUVIO_PROTECT="$1" php "$hier/deploy/sernuvio-protect" "${@:2}" 2>&1; }
ist() { n=$((n + 1)); case "$2" in *"$3"*) ;; *) schlecht=$((schlecht + 1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$3" "$2" ;; esac; }
eigen="$r/etc/fail2ban/jail.d/sernuvio-panel.local"

s="$(h '{"action":"status"}')"
ist 'Jails' "$s" '{"name":"sshd","failed":2,"banned":2,"total":7,"ips":["203.0.113.5","2001:db8::1"]}'
ist 'leere Jail' "$s" '"name":"recidive","failed":0,"banned":0,"total":0,"ips":[]'
ist 'Vorgabe aus install.sh, nicht aus recidive' "$s" '"bantime":"1h"'

h '{"action":"unban","ip":"203.0.113.5"}' >/dev/null
ist 'Freigeben' "$(cat "$r/aufrufe")" 'unban 203.0.113.5'
for x in '--all' '203.0.113.0/24' '1.2.3.4 5.6.7.8' ''; do ist "Freigeben abgelehnt: $x" "$(h "{\"action\":\"unban\",\"ip\":\"$x\"}")" '"error":"request"'; done

s="$(h '{"action":"fail2ban","bantime":"1d","findtime":"30m","maxretry":4,"ignore":["198.51.100.0/24","2001:DB8::5"]}')"
ist 'Gespeichert' "$s" '"bantime":"1d","findtime":"30m","maxretry":4,"ignore":["198.51.100.0/24","2001:db8::5"]'
ist 'Loopback und VPN bleiben ausgenommen' "$(cat "$eigen")" 'ignoreip = 127.0.0.1/8 ::1 10.8.0.1/24 198.51.100.0/24 2001:db8::5'
ist 'Neu geladen' "$(tail -4 "$r/aufrufe")" 'reload'
vorher="$(cat "$eigen")"
ist 'Zeit nur aus der Liste' "$(h '{"action":"fail2ban","bantime":"1s","findtime":"30m","maxretry":4,"ignore":[]}')" '"error":"request"'
ist 'Zahl begrenzt' "$(h '{"action":"fail2ban","bantime":"1h","findtime":"30m","maxretry":999,"ignore":[]}')" '"error":"request"'
ist 'Netz zu groß' "$(h '{"action":"fail2ban","bantime":"1h","findtime":"30m","maxretry":4,"ignore":["0.0.0.0/0"]}')" '"error":"network"'
ist 'Zeilenumbruch' "$(h '{"action":"fail2ban","bantime":"1h","findtime":"30m","maxretry":4,"ignore":["1.2.3.4\n[sshd]\nenabled=false"]}')" '"error":"network"'
touch "$r/kaputt"
ist 'Abgelehnte Konfiguration' "$(h '{"action":"fail2ban","bantime":"1h","findtime":"30m","maxretry":4,"ignore":[]}')" '"error":"config"'
rm "$r/kaputt"
ist 'Vorheriger Stand zurück' "$(cat "$eigen")" "$vorher"

sed -i.alt 's#10.8.0.1/24#10.9.0.1/24#' "$r/etc/fail2ban/jail.d/sernuvio.conf"
h '' --refresh >/dev/null
ist 'refresh übernimmt neue VPN-Netze' "$(cat "$eigen")" 'ignoreip = 127.0.0.1/8 ::1 10.9.0.1/24 198.51.100.0/24 2001:db8::5'
ist 'refresh behält die Regeln' "$(cat "$eigen")" 'bantime = 1d'

ist 'Updates an' "$(h '{"action":"updates","enabled":true}')" '"updates":true'
ist 'Updates aus' "$(h '{"action":"updates","enabled":false}')" '"updates":false'
ist 'Merkzettel für install.sh' "$(ls "$r/etc/sernuvio")" 'auto-updates-off'
touch "$r/uebersteuert"
ist 'Übersteuert' "$(h '{"action":"updates","enabled":false}')" '"error":"not_effective"'
ist 'Unbekannter Auftrag' "$(h '{"action":"stop"}')" '"error":"request"'
ist 'Kein JSON' "$(h 'x')" '"error":"request"'

printf '%s Prüfungen, %s fehlgeschlagen\n' "$n" "$schlecht"
[ "$schlecht" -eq 0 ]
