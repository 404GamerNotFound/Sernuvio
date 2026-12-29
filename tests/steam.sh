#!/usr/bin/env bash
# Prüft deploy/sernuvio-steam mit nachgebauten Befehlen in einem Wegwerfordner.
# Braucht kein root, kein Netz und ändert nichts am System: bash tests/steam.sh
set -u
. "$(cd "$(dirname "$0")/.." && pwd)"/deploy/lang.sh; sprache_waehlen de; export SV_LANG; export -f txt   # geprüft werden die deutschen Meldungen
hier="$(cd "$(dirname "$0")/.." && pwd)"
r="$(mktemp -d)"; r="$(cd "$r" && pwd -P)"; trap 'rm -rf "$r"' EXIT
mkdir -p "$r"/{bin,run,proc} "$r"/etc/{sernuvio,systemd/system} "$r/var/lib"
printf 'MemTotal:       16777216 kB\n' > "$r/proc/meminfo"; echo 214748364800 > "$r/frei"
stub() { { echo '#!/bin/bash'; echo "r='$r'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
for b in apt-get chgrp chown userdel; do stub "$b" </dev/null; done
for b in du tar chmod env bash mkdir ln cat; do ln -s "$(command -v "$b")" "$r/bin/$b"; done
stub timeout <<<'shift; exec "$@"'
# Den Schalter kennt nur das rm von Linux
stub rm <<<'exec /bin/rm "${@/--one-file-system/-f}"'
stub id <<'S'
[ -e "$r/user-$1" ]
S
stub useradd <<'S'
touch "$r/user-${!#}"
S
stub ip <<<"echo '1.1.1.1 via 203.0.113.1 dev eth0 src 203.0.113.5 uid 0'"
stub ss <<<"printf 'udp   UNCONN 0      0            0.0.0.0:27015      0.0.0.0:*\n'"
stub journalctl <<<"printf 'Start\e[31m rot\e[0m\n'"
stub ufw <<'S'
[ "$*" = 'show added' ] && echo 'ufw allow 2457/udp'; exit 0
S
stub systemctl <<'S'
z="$r/laeuft"; e="${!#}"
case "$1" in
    is-active) grep -qx "$e" "$z" 2>/dev/null ;;
    enable) [ "$2" != --now ] || echo "$e" >> "$z" ;;
    stop|disable) [ "$1 $2" = 'disable '"$e" ] || { grep -vx "$e" "$z" > "$z.neu"; mv "$z.neu" "$z"; } ;;
    start|restart) echo "$e" >> "$z" ;;
    --no-block) echo "$3 $2" >> "$r/schalten" ;;
    show) if grep -qx "$2" "$z" 2>/dev/null; then printf 'ActiveState=active\nMemoryCurrent=1048576\nNRestarts=2\n'; else echo ActiveState=inactive; fi ;;
esac; exit $?
S
stub curl <<'S'
mkdir -p "$r/paket/linux32" "$r/paket/linux64"
cat > "$r/paket/steamcmd.sh" <<X
#!/bin/bash
echo "steamcmd \$*" >> '$r/aufrufe'
app="\$(sed -E 's/.*app_update ([0-9]+).*/\1/' <<< "\$*")"; dir="\$(sed -E 's/.*force_install_dir ([^ ]+).*/\1/' <<< "\$*")"
[ -e '$r/kaputt' ] && { cat '$r/kaputt'; exit 8; }
[ -e '$r/einmal' ] || { touch '$r/einmal'; echo "ERROR! Failed to install app '\$app' (Missing configuration)"; exit 8; }
echo ' Update state (0x61) downloading, progress: 45.12 (123 / 456)'
echo start > "\$dir/valheim_server.x86_64"; mkdir -p "\$dir/cfg"; echo 'a=1' > "\$dir/cfg/server.ini"
echo "Success! App '\$app' fully installed."
X
chmod +x "$r/paket/steamcmd.sh"; while [ "$1" != -o ]; do shift; done; tar -czf "$2" -C "$r/paket" .
S
# Der eigene Benutzer fehlt hier; der Rest des Befehls läuft wie auf dem Server
stub runuser <<'S'
shift 3; exec "${@/PATH=/PATH=$r/bin:}"
S
stub script <<'S'
exec bash -c "$2"
S
gut=0; schlecht=0
pruefe() { if [ "$2" = "$3" ]; then gut=$((gut+1)); else schlecht=$((schlecht+1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$2" "$3"; fi; }
enthaelt() { case "$3" in *"$2"*) gut=$((gut+1)) ;; *) schlecht=$((schlecht+1)); printf 'FEHLER %s\n  fehlt: %s\n  in: %s\n' "$1" "$2" "${3: -300}" ;; esac; }
ruf() { printf '%s' "$1" | SERNUVIO_STEAM_TEST="$r" php "$hier/deploy/sernuvio-steam"; }
feld() { ruf '{"action":"status"}' | php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach (explode(".", $argv[1]) as $k) { $d=$d[$k]??null; } echo is_array($d)?json_encode($d):var_export($d,true);' "$1"; }

pruefe 'nicht eingerichtet' '{"error":"not_installed","detail":""}' "$(ruf '{"action":"status"}')"
enthaelt 'Einrichten' 'Fertig.' "$(SERNUVIO_STEAM_TEST="$r" php "$hier/deploy/sernuvio-steam" --setup)"
pruefe 'unbekannter Aufruf' 1 "$(SERNUVIO_STEAM_TEST="$r" php "$hier/deploy/sernuvio-steam" --weg 2>/dev/null; echo $?)"
v='"app":896660,"beta":"","command":["valheim_server.x86_64","-name","Ein \"Test\" $(id) ä'"'"'","-port","{port}","-q","{port+1}"],"env":{"LD_LIBRARY_PATH":"./linux64"},"ports":[{"protocol":"udp","offset":0},{"protocol":"udp","offset":1}],"memory":4096,"cpu":2'
neu='{"action":"create","id":1,"port":0,"default_port":2456,"disk":3,'"$v"'}'
pruefe 'Anlegen' '{"ok":true,"port":2456}' "$(ruf "$neu")"
pruefe 'zweimal dieselbe Nummer' '{"error":"exists","detail":""}' "$(ruf "$neu")"
pruefe 'installiert' true "$(feld servers.1.installed)"
pruefe 'Auftrag fertig' "'done'" "$(feld servers.1.job.state)"
pruefe 'läuft' "'active'" "$(feld servers.1.status)"
pruefe 'zweiter Versuch von SteamCMD' 2 "$(grep -c '^steamcmd ' "$r/aufrufe")"
enthaelt 'anonym' '+login anonymous +app_update 896660 validate +quit' "$(grep '^steamcmd ' "$r/aufrufe" | tail -1)"
d="$r/var/lib/sernuvio-steam/1"
pruefe 'Startskript' "exec './valheim_server.x86_64' '-name' 'Ein \"Test\" \$(id) ä'\\''' '-port' '2456' '-q' '2457' <&3" "$(tail -1 "$d/start.sh")"
bash -n "$d/start.sh"; pruefe 'Startskript ist gültig' 0 $?
einheit="$(cat "$r/etc/systemd/system/sernuvio-steam-1.service")"
for z in 'User=svsteam1' 'MemoryMax=4096M' 'CPUQuota=200%' 'NoNewPrivileges=yes' 'ProtectSystem=strict' "ReadWritePaths=$d/game $d/home" 'CapabilityBoundingSet='; do enthaelt 'Dienst' "$z" "$einheit"; done
enthaelt 'Firewall' 'ufw allow 2456/udp comment sernuvio-steam 1' "$(cat "$r/aufrufe")"
pruefe 'fremde Regel bleibt fremd' 0 "$(grep -c 'ufw allow 2457/udp comment' "$r/aufrufe")"
pruefe 'Rechte des Stands' 600 "$(stat -c %a "$r/var/lib/sernuvio/steam/1.json" 2>/dev/null || stat -f %Lp "$r/var/lib/sernuvio/steam/1.json")"

pruefe 'zweiter Server weicht aus' '{"ok":true,"port":2466}' "$(ruf "${neu/\"id\":1/\"id\":2}")"
pruefe 'vergebener Port' '{"error":"port_used","detail":"2457"}' "$(ruf "$(sed 's/"id":1,"port":0/"id":3,"port":2457/' <<< "$neu")")"
pruefe 'lauschender Port' '{"error":"port_used","detail":"27015"}' "$(ruf "$(sed 's/"id":1,"port":0/"id":3,"port":27015/' <<< "$neu")")"
pruefe 'Port unter 1024' '{"error":"port_used","detail":"443"}' "$(ruf "$(sed 's/"id":1,"port":0/"id":3,"port":443/' <<< "$neu")")"
for b in '["../x"]' '["/bin/sh"]' '["a","b\nc"]' '[]' '["-x"]' '{"a":"b"}'; do
    pruefe "Startbefehl $b" '{"error":"command","detail":""}' "$(ruf "$(php -r '$d=json_decode($argv[1],true); $d["id"]=3; $d["command"]=json_decode($argv[2],true); echo json_encode($d);' "$neu" "$b")")"
done
pruefe 'Umgebung' '{"error":"command","detail":""}' "$(ruf "$(sed 's/"id":1/"id":3/; s/LD_LIBRARY_PATH/A;B/' <<< "$neu")")"
pruefe 'Beta' '{"error":"beta","detail":""}' "$(ruf "$(sed 's/"id":1/"id":3/; s/"beta":""/"beta":"x +quit"/' <<< "$neu")")"
echo 3221225472 > "$r/frei"; pruefe 'zu wenig Platz' '{"error":"disk_full","detail":"3"}' "$(ruf "$(sed 's/"id":1/"id":3/' <<< "$neu")")"; echo 214748364800 > "$r/frei"

pruefe 'Ausgabe ohne Farben' '{"log":"Start rot\n"}' "$(ruf '{"action":"log","id":1,"lines":10}')"
pruefe 'Ordner' '["game","home"]' "$(ruf '{"action":"files","id":1,"path":""}' | php -r 'echo json_encode(array_column(json_decode(stream_get_contents(STDIN),true)["entries"],"name"));')"
pruefe 'Datei lesen' "{\"content\":\"$(printf 'a=1\n' | base64)\"}" "$(ruf '{"action":"files","id":1,"path":"game/cfg/server.ini"}')"
a='{"action":"files","id":1,"path":"game/cfg/server.ini","content":"Yj0y"}'; pruefe 'Datei schreiben' '{"ok":true}' "$(ruf "$a")"
pruefe 'geschrieben' 'b=2' "$(cat "$d/game/cfg/server.ini")"
ln -s /etc "$d/game/raus"; printf 'a\0b' > "$d/game/bin"
for p in ../2 game/../../2 start.sh game/raus/hosts fehlt; do a='{"action":"files","id":1,"path":"'"$p"'"}'; pruefe "Pfad $p" '{"error":"path","detail":""}' "$(ruf "$a")"; done
pruefe 'Binärdatei' '{"error":"file_binary","detail":""}' "$(ruf '{"action":"files","id":1,"path":"game/bin"}')"

aendern="{\"action\":\"configure\",\"id\":1,\"port\":3000,${v/\"cpu\":2/\"cpu\":0}}"
pruefe 'Einstellungen' '{"ok":true}' "$(ruf "$aendern")"
enthaelt 'alte Freigabe weg' 'ufw --force delete allow 2456/udp' "$(cat "$r/aufrufe")"
enthaelt 'neuer Port' "'-port' '3000'" "$(cat "$d/start.sh")"
pruefe 'ohne Grenze' 0 "$(grep -c CPUQuota "$r/etc/systemd/system/sernuvio-steam-1.service")"
pruefe 'anderes Spiel' '{"error":"app","detail":""}' "$(ruf "${aendern/896660/730}")"
ruf '{"action":"stop","id":1}' > /dev/null; pruefe 'Anhalten' 'sernuvio-steam-1.service stop' "$(tail -1 "$r/schalten")"

: > "$r/aufrufe"; pruefe 'Aktualisieren' '{"ok":true}' "$(ruf '{"action":"update","id":1}')"
pruefe 'Update lässt Einstellungen in Ruhe' 0 "$(grep -c validate "$r/aufrufe")"
pruefe 'läuft danach wieder' "'active'" "$(feld servers.1.status)"
for f in 'No subscription:login' 'Invalid Platform:platform' 'Not enough disk space:disk_full'; do
    echo "ERROR! Failed to install app '896660' (${f%:*})" > "$r/kaputt"; ruf '{"action":"update","id":1}' > /dev/null
    pruefe "Grund ${f%:*}" "'${f#*:}'" "$(feld servers.1.job.error)"
done
pruefe 'alte Fassung läuft weiter' "'active'" "$(feld servers.1.status)"; rm "$r/kaputt"

pruefe 'Befehl mit Zeilenumbruch' '{"error":"request","detail":""}' "$(ruf '{"action":"send","id":1,"line":"a\nb"}')"
mkfifo "$d/home/console"; exec 9<>"$d/home/console"; pruefe 'Befehl' '{"ok":true}' "$(ruf '{"action":"send","id":1,"line":"save $(id)"}')"; zeile=''; read -r -t 5 zeile <&9; exec 9>&-
pruefe 'kommt unverändert an' 'save $(id)' "$zeile"

pruefe 'Löschen' '{"ok":true}' "$(ruf '{"action":"delete","id":1}')"
pruefe 'alles weg' '' "$(ls -d "$d" "$r/etc/systemd/system/sernuvio-steam-1.service" "$r/var/lib/sernuvio/steam/1.json" 2>/dev/null)"
enthaelt 'Benutzer weg' 'userdel svsteam1' "$(cat "$r/aufrufe")"
pruefe 'der andere bleibt' true "$(feld servers.2.installed)"
pruefe 'unbekannt' '{"error":"unknown","detail":""}' "$(ruf '{"action":"start","id":1}')"
echo "$gut geprüft, $schlecht Fehler"; [ "$schlecht" -eq 0 ]
