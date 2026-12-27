#!/usr/bin/env bash
#
# Den Helfer sernuvio-update mit nachgebautem apt prüfen. Ändert nichts am System.
#
#   bash tests/update.sh
#
set -uo pipefail
PROJEKT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/sernuvio-update.XXXXXX")"; T="$(cd "$T" && pwd -P)"
trap 'rm -rf -- "$T"' EXIT
ZAHL=0; FEHLER=0
hat() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: »%s« fehlt in »%s«\n' "$1" "$2" "$3"; FEHLER=$((FEHLER+1)); fi; }
hat_nicht() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  FEHLER %s: »%s« steht da\n' "$1" "$2"; FEHLER=$((FEHLER+1)); else printf '  ok     %s\n' "$1"; fi; }

mkdir -p "$T"/{bin,jobs,run,usr/bin,etc/sernuvio}
printf 'jobs_dir = %s\nprofile = debian\ntimeout = 60\n' "$T/jobs" > "$T/etc/sernuvio/update.conf"
# Der Helfer mit Pfaden im Prüfordner und ohne die Frage nach root
sed -E "s#/(etc/sernuvio|usr/bin/systemd-run|run/)#$T/\1#g; s#'PATH' => '#'T' => '$T', 'PATH' => '$T/bin:#; s#ordner === '/'#ordner === '$T'#; s#posix_geteuid\(\) !== 0#false#; s#\\\$stat\['uid'\] !== 0#false#" "$PROJEKT/deploy/sernuvio-update" > "$T/helfer"
export T
cat > "$T/bin/apt-get" <<'X'
#!/usr/bin/env bash
echo "apt-get $*" >> "$T/aufrufe"
case "$*" in
    -s*) ;;
    *upgrade) echo 'Setting up php8.4-fpm ...'; [ ! -e "$T/langsam" ] || sleep 4; echo 'Ende apt' ;;
esac
X
cat > "$T/bin/dpkg" <<'X'
#!/usr/bin/env bash
echo "dpkg $*" >> "$T/aufrufe"; [ ! -e "$T/halb" ] || { rm "$T/halb"; echo 'Setting up php8.4-cli ...'; }
X
cat > "$T/usr/bin/systemd-run" <<'X'
#!/usr/bin/env bash
echo "systemd-run $*" >> "$T/aufrufe"; [ ! -e "$T/kein-systemd" ]
X
chmod +x "$T"/bin/* "$T/usr/bin/systemd-run"
A=20260101-000000-00000a; B=20260101-000001-00000b; C=20260101-000002-00000c; D=20260101-000003-00000d

echo 'Raus aus dem PHP-Dienst'
mkdir -p "$T/run/systemd/system"; : > "$T/aufrufe"; echo '{"action":"upgrade"}' > "$T/jobs/$A.json"
php "$T/helfer"; hat 'startet sich neu' "systemd-run --quiet --collect --no-block --setenv=SERNUVIO_DETACHED=1 --setenv=SUDO_USER= $T/helfer" "$(cat "$T/aufrufe")"
hat_nicht 'und arbeitet hier nicht selbst' apt-get "$(cat "$T/aufrufe")"
SERNUVIO_DETACHED=1 php "$T/helfer"; hat 'losgelöst läuft er durch' "$A.done" "$(ls "$T/jobs")"
hat 'wartet auf ein anderes apt' 'DPkg::Lock::Timeout=600' "$(cat "$T/aufrufe")"
touch "$T/kein-systemd"; echo '{"action":"check"}' > "$T/jobs/$B.json"; php "$T/helfer"; hat 'ohne systemd-run an Ort und Stelle' "$B.done" "$(ls "$T/jobs")"

echo 'Nach einer Unterbrechung'
touch "$T/halb" "$T/jobs/$C.running"; echo '{"action":"upgrade"}' | tee "$T/jobs/$C.json" > "$T/jobs/$D.json"; : > "$T/aufrufe"; php "$T/helfer"
hat 'abgebrochener Lauf gilt als gescheitert' "$C.failed" "$(ls "$T/jobs")"; hat_nicht 'nicht mehr als laufend' .running "$(ls "$T/jobs")"
hat 'mit Grund' unterbrochen "$(cat "$T/jobs/$C.log")"
hat 'der nächste läuft' "$D.done" "$(ls "$T/jobs")"; hat 'und räumt dpkg auf' 'Setting up php8.4-cli' "$(cat "$T/jobs/$D.log")"
hat 'vor dem Upgrade' 'dpkg --force' "$(grep -B1 -- '-y -q' "$T/aufrufe")"

echo 'Protokoll während des Laufs'
E=20260101-000004-00000e; touch "$T/langsam"; echo '{"action":"upgrade"}' > "$T/jobs/$E.json"; php "$T/helfer" & sleep 3
hat 'Ausgabe steht schon da' 'Setting up php8.4-fpm' "$(cat "$T/jobs/$E.log")"; hat_nicht 'obwohl apt noch arbeitet' 'Ende apt' "$(cat "$T/jobs/$E.log")"
FREI='require $argv[1]; echo Sernuvio\Core\ProcessRunner::lockFree($argv[2]) ? "frei" : "belegt";'
hat 'das Panel sieht die Sperre' belegt "$(php -r "$FREI" "$PROJEKT/src/Core/ProcessRunner.php" "$T/run/sernuvio-update.lock")"
wait; hat 'und ihr Ende' frei "$(php -r "$FREI" "$PROJEKT/src/Core/ProcessRunner.php" "$T/run/sernuvio-update.lock")"
hat 'danach vollständig' 'Ende apt' "$(cat "$T/jobs/$E.log")"; hat 'nichts doppelt' 1 "$(grep -c 'Setting up php8.4-fpm' "$T/jobs/$E.log")"

echo 'Abbrechen'
F=20260101-000005-00000f; echo '{"action":"upgrade"}' > "$T/jobs/$F.json"; : > "$T/aufrufe"; php "$T/helfer" & sleep 2; touch "$T/jobs/$F.cancel"; wait
A="$(cat "$T/jobs/$F.log"; ls "$T/jobs" | grep "$F")"; hat 'gilt als gescheitert' "$F.failed" "$A"; hat 'mit Grund' 'Abbruch angefordert' "$A"; hat_nicht 'apt kam nicht ans Ende' 'Ende apt' "$A"
hat_nicht 'der Wunsch ist erledigt' "$F.cancel" "$A"; hat 'danach räumt dpkg auf' 'dpkg --force' "$(tail -n 2 "$T/aufrufe")"
G=20260101-000006-00000a; echo '{"action":"check"}' > "$T/jobs/$G.json"; touch -t 202601010000 "$T/jobs/$G.json"; php "$T/helfer"
hat 'ein vergessener Auftrag läuft nicht Stunden später los' "$G.failed" "$(ls "$T/jobs")"
if [ -d /proc/self ]; then # Linux: ein Lauf, der auf nichts hört
    H=20260101-000007-00000b; sed -i 's/FORCE_AFTER = 90/FORCE_AFTER = 2/' "$T/helfer"
    printf '#!/usr/bin/env bash\ntrap "" TERM\ncase "$*" in *upgrade) sleep 300 & wait; sleep 300 ;; esac\n' > "$T/bin/apt-get"
    echo '{"action":"upgrade"}' > "$T/jobs/$H.json"; php "$T/helfer" & sleep 2; touch "$T/jobs/$H.cancel"
    ANFANG=$(date +%s); php "$T/helfer"; hat 'ein zweiter Helfer beendet ihn' "$H.failed" "$(ls "$T/jobs")"; hat 'zügig' ja "$([ $(($(date +%s) - ANFANG)) -lt 15 ] && echo ja)"
    hat 'mit allem, was er gestartet hat' 0 "$(pgrep -fc 'sleep 300' || true)"; wait 2>/dev/null
fi

echo 'Spieleserver einrichten'
mkdir -p "$T/projekt/deploy"; chmod 755 "$T/projekt" "$T/projekt/deploy"; echo "Projekt: $T/projekt" > "$T/etc/sernuvio/installed"
printf 'printf "%%s\\n" "$@"; [ ! -e "$T/kaputt" ]\n' > "$T/projekt/install.sh"
N=10; spiel() { N=$((N+1)); J="20260101-0000$N-0000aa"; echo "$1" > "$T/jobs/$J.json"; php "$T/helfer"; A="$(cat "$T/jobs/$J.log"; ls "$T/jobs" | grep "$J")"; }
GUT='{"action":"games","host":"spiele.example.de","email":"a@example.de","node_host":"wings.example.de","origin":"https://192.0.2.1:8443"}'
spiel "$GUT"; hat 'läuft durch' "$J.done" "$A"; hat 'mit Namen' '--game-panel-host=spiele.example.de' "$A"; hat 'mit Spielhost' '--game-node-host=wings.example.de' "$A"
hat 'mit Adresse der Oberfläche' '--game-origin=https://192.0.2.1:8443' "$A"
spiel "${GUT/wings.example.de/}"; hat_nicht 'ohne Spielhost kein Wings' '--with-game-node' "$A"
for schlecht in "${GUT/spiele.example.de/x.de --web}" "${GUT/spiele.example.de/--web}" "${GUT/a@example.de/a@b.de;id}" "${GUT/wings.example.de/spiele.example.de}" "${GUT/https:/http:}"; do
    spiel "$schlecht"; hat 'unpassende Angabe abgelehnt' ungültig "$A"; hat 'gescheitert' "$J.failed" "$A"; hat_nicht 'install.sh nicht gestartet' --games-only "$A"
done
printf "GP_HOST='alt.example.de'\nGP_ADMIN_MAIL='b@example.de'\n" > "$T/etc/sernuvio/game-panel.env"; spiel "$GUT"; hat 'vorhandenes Pterodactyl behält seinen Namen' '--game-panel-host=alt.example.de' "$A"
touch "$T/kaputt"; spiel "$GUT"; hat 'Fehler von install.sh zählt' "$J.failed" "$A"; rm "$T/kaputt"
chmod 777 "$T/projekt/deploy"; spiel "$GUT"; hat 'fremd beschreibbarer Code wird nicht ausgeführt' 'Muss root gehören' "$A"; hat_nicht 'wirklich nicht' --games-only "$A"; chmod 755 "$T/projekt/deploy"
echo 'Virtuelle Maschinen einrichten'
VMS='{"action":"vms","size":"80"}'; spiel "$VMS"; hat 'Maschinen einrichten' --vms-only "$A"; hat 'mit Speicherplatz' --vm-size=80 "$A"; hat 'Maschinen fertig' "$J.done" "$A"
spiel '{"action":"vms","size":"80; id"}'; hat 'Platz nur als Zahl' "$J.failed" "$A"; hat_nicht 'dann läuft nichts' --vms-only "$A"
echo 'allow_games = 0' >> "$T/etc/sernuvio/update.conf"; spiel "$GUT"; hat 'abschaltbar' "$J.failed" "$A"; hat_nicht 'dann läuft nichts' --games-only "$A"

echo "$ZAHL Prüfungen, $FEHLER fehlgeschlagen"
[ "$FEHLER" -eq 0 ]
