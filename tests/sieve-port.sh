#!/usr/bin/env bash
# Port 2000 von Dovecot schließen, mit nachgebauten Befehlen (ändert nichts am Rechner).
set -euo pipefail
hier="$(cd "$(dirname "$0")/.." && pwd)"
t="$(mktemp -d)"; trap 'rm -rf "$t"' EXIT
mkdir "$t/bin"; fehler=0
pruefe() { if [ "$2" = "$3" ]; then echo "ok    $1"; else echo "FEHLER $1: erwartet '$2', war '$3'"; fehler=1; fi; }
for b in doveconf systemctl ss ufw; do printf '#!/usr/bin/env bash\necho "%s $*" >> "%s/log"\ncase "%s" in doveconf) [ ! -e "%s/kaputt" ];; ss) cat "%s/ss";; ufw) if [ "$1" = status ]; then cat "%s/ufw"; fi;; esac\n' "$b" "$t" "$b" "$t" "$t" "$t" > "$t/bin/$b"; chmod +x "$t/bin/$b"; done
export PATH="$t/bin:$PATH" SIEVE_DATEI="$t/93.conf"
. "$hier/deploy/sieve-port.sh"
neu() { printf 'service managesieve-login {\n}\n' > "$SIEVE_DATEI"; : > "$t/log"; echo 'LISTEN 0 100 127.0.0.1:4190 0.0.0.0:*' > "$t/ss"; printf '2000/tcp                   ALLOW       Anywhere\n' > "$t/ufw"; rm -f "$t/kaputt"; }
geloescht() { grep -c 'ufw delete allow 2000/tcp' "$t/log" || true; }
neu; sieve_port_schliessen
pruefe "Port abgeschaltet" 1 "$(grep -c 'sieve_deprecated' "$SIEVE_DATEI")"
pruefe "Freigabe zurückgenommen" 1 "$(geloescht)"
: > "$t/log"; sieve_port_schliessen; pruefe "zweiter Lauf ändert nichts" "" "$(cat "$t/log")"
neu; echo 'LISTEN 0 5 0.0.0.0:2000 0.0.0.0:*' >> "$t/ss"; sieve_port_schliessen
pruefe "anderes Programm auf 2000: Freigabe bleibt" 0 "$(geloescht)"
neu; printf '2000/tcp                   ALLOW       Anywhere                   # meins\n' > "$t/ufw"; sieve_port_schliessen
pruefe "eigene Regel bleibt" 0 "$(geloescht)"
neu; touch "$t/kaputt"; r=0; sieve_port_schliessen || r=$?
pruefe "ungültig: Fehler gemeldet" 1 "$r"; pruefe "ungültig: alter Stand zurück" 0 "$(grep -c sieve_deprecated "$SIEVE_DATEI" || true)"
rm "$SIEVE_DATEI"; sieve_port_schliessen; pruefe "ohne Webmail geschieht nichts" nein "$([ -e "$SIEVE_DATEI" ] && echo ja || echo nein)"
exit "$fehler"
