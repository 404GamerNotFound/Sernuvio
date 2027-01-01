#!/usr/bin/env bash
#
# Den Helfer sernuvio-docker mit nachgebautem Docker und systemd prüfen. Ändert nichts am System.
#
#   bash tests/docker.sh
#   bash tests/docker.sh --real [app …]   die Apps des Katalogs wirklich starten, mit denselben Grenzen
#                                         wie auf dem Server. Braucht ein laufendes Docker und lädt Images.
#
set -uo pipefail
PROJEKT="$(cd "$(dirname "$0")/.." && pwd)"
HELFER="$PROJEKT/deploy/sernuvio-docker"
T="$(mktemp -d "${TMPDIR:-/tmp}/sernuvio-docker.XXXXXX")"; T="$(cd "$T" && pwd -P)"
trap 'rm -rf -- "$T"' EXIT
ZAHL=0; FEHLER=0
hat() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: »%s« fehlt in »%s«\n' "$1" "$2" "$3"; FEHLER=$((FEHLER+1)); fi; }
hat_nicht() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  FEHLER %s: »%s« steht da\n' "$1" "$2"; FEHLER=$((FEHLER+1)); else printf '  ok     %s\n' "$1"; fi; }

if [ "${1:-}" = --real ]; then
    shift
    docker info >/dev/null 2>&1 || { echo 'Docker antwortet nicht.' >&2; exit 1; }
    php -r 'preg_match("/^const CATALOG = (\[.*?^\]);/ms", file_get_contents($argv[1]), $m); $k = eval("return $m[1];"); require $argv[2] . "/src/Core/DockerCatalog.php";
        foreach ($k as $n => $a) { $c = Sernuvio\Core\DockerCatalog::APPS[$n]; $env = "";
            foreach (Sernuvio\Core\DockerCatalog::env($n, ["domain" => "app.test", "ssl_enabled" => 1]) as $x => $y) { $env .= " --env $x=$y"; }
            if ($a["home"] ?? false) { $env .= " --env HOME=" . $a["data"]; }
            foreach ($a["tmpfs"] ?? [] as $t) { $env .= " --tmpfs $t"; }
            echo implode("|", [$n, $a["image"], $a["data"], $c["port"], $c["memory"], $env]), "\n"; }' "$HELFER" "$PROJEKT" > "$T/apps"
    eine() { # Name|Image|Datenordner|Port|Speicher|Umgebung
        local name="sernuvio-test-$1" adresse code=000
        # Ein Konto, das es im Image nicht gibt, wie auf dem Server
        # shellcheck disable=SC2086
        docker run -d --name "$name" --user 23456:23456 --cap-drop ALL --security-opt no-new-privileges --read-only \
            --tmpfs /tmp:rw,noexec,nosuid,size=64m --mount "type=tmpfs,target=$3,tmpfs-mode=1777" --pids-limit 256 --memory "$5m" --cpus 1 \
            --publish "127.0.0.1::$4" $6 "$2" >/dev/null 2>"$T/$1.log" || { echo "  FEHLER $1: $(tail -1 "$T/$1.log")"; docker rm -f "$name" >/dev/null 2>&1; return 1; }
        for _ in $(seq 40); do
            adresse="$(docker port "$name" "$4" 2>/dev/null | head -1)"
            code="$(curl -s -m 3 -o /dev/null -w '%{http_code}' "http://$adresse/" 2>/dev/null)"
            case "$code" in 200|30?) break ;; esac
            sleep 1
        done
        case "$code" in
            200|30?) echo "  ok     $1 antwortet mit $code" ;;
            *) echo "  FEHLER $1: HTTP $code"; docker logs --tail 15 "$name" 2>&1 | sed 's/^/           /'; docker rm -f "$name" >/dev/null 2>&1; return 1 ;;
        esac
        docker rm -f "$name" >/dev/null 2>&1
    }
    ergebnis=0
    while IFS='|' read -r n b d p m e; do
        [ "$#" -eq 0 ] || [[ " $* " == *" $n "* ]] || continue
        eine "$n" "$b" "$d" "$p" "$m" "$e" </dev/null || ergebnis=1
    done < "$T/apps"
    exit "$ergebnis"
fi

mkdir -p "$T/bin" "$T/etc" "$T/units" "$T/var/site-jails" "$T/var/site-auth" "$T/var/node-apps"
KONTO="svs_$(printf '7:app.example.de' | shasum -a 256 | cut -c1-20)"
mkdir -p "$T/var/site-jails/$KONTO/site" "$T/var/site-auth/$KONTO"
echo '{"id":7,"domain":"app.example.de"}' > "$T/var/site-auth/$KONTO/site.json"
cat > "$T/bin/docker" <<'S'
#!/bin/sh
echo "docker $*" >> "$T/protokoll"
case "$*" in
    "info --format"*) echo "[\"name=seccomp\"${USERNS:+,\"name=userns\"}]" ;;
    "network inspect"*) [ -e "$T/netz" ] || exit 1 ;;
    "network create"*) touch "$T/netz" ;;
    "inspect --format"*) [ -e "$T/laeuft" ] && echo running || exit 1 ;;
    "ps --all"*) echo "{\"Names\":\"sernuvio-$KONTO\",\"Image\":\"n8nio/n8n:stable\",\"State\":\"running\",\"Status\":\"Up 2 hours\"}"; echo '{"Names":"fremd","Image":"x","State":"exited","Status":"Exited"}' ;;
    "stats --no-stream"*) echo "{\"Name\":\"sernuvio-$KONTO\",\"CPUPerc\":\"1.5%\",\"MemUsage\":\"100MiB / 1GiB\"}" ;;
    "system df"*) echo '{"Type":"Images","TotalCount":"3","Size":"1.2GB","Reclaimable":"0B"}' ;;
esac
S
cat > "$T/bin/systemctl" <<'S'
#!/bin/sh
echo "systemctl $*" >> "$T/protokoll"
case "$*" in "show sernuvio-docker-pull-"*|"show sernuvio-container-"*) echo ActiveState=inactive ;; show*) printf 'LoadState=loaded\nActiveState=active\n' ;; esac
S
printf '#!/bin/sh\necho "systemd-run $*" >> "$T/protokoll"\n' > "$T/bin/systemd-run"
printf '#!/bin/sh\necho "runuser $*" >> "$T/protokoll"\n' > "$T/bin/runuser"
chmod 0755 "$T/bin/"*
# Als gewöhnlicher Benutzer: „root“ ist hier, wer den Test startet
sed -e "s#'/var/lib/sernuvio'#'$T/var'#" -e "s#/etc/sernuvio#$T/etc#g" -e "s#'/etc/systemd/system'#'$T/units'#" \
    -e "s#/usr/bin/docker#$T/bin/docker#g" -e "s#/bin/systemctl#$T/bin/systemctl#g" -e "s#/usr/bin/systemd-run#$T/bin/systemd-run#g" -e "s#/usr/sbin/runuser#$T/bin/runuser#g" \
    -e "s/posix_geteuid() !== 0/false/" -e "s/\$stat\['uid'\] === 0/\$stat['uid'] === $(id -u)/" -e 's/|| !chown($tmp, 0) || !chgrp($tmp, 0)//' \
    -e 's/^ *ch\(own\|grp\)($verzeichnis, 0);//' -e "s/posix_getpwnam(\$user)/['uid' => $(id -u), 'gid' => $(id -g)]/" -e "s/posix_getgrnam(GROUP)/['gid' => $(id -g), 'members' => []]/" \
    -e 's/sleep(3)/sleep(0)/' -e "s#'/opt/sernuvio-plugins'#'$T/plugins'#" "$HELFER" > "$T/helfer"
chmod 0755 "$T/helfer" "$T" "$T/etc" "$T/var" "$T/var/"* "$T/var/site-jails/$KONTO"
# shellcheck disable=SC2097,SC2098
h() { T="$T" KONTO="$KONTO" php "$T/helfer" "$@" 2>&1; }
# shellcheck disable=SC2097,SC2098
auftrag() { T="$T" KONTO="$KONTO" SERNUVIO_DOCKER="$1" php "$T/helfer" 2>&1; }
start() { printf '{"action":"%s","id":7,"domain":"app.example.de","app":{"image":"%s","internal_port":%s,"port":31000,"memory":%s,"cpus":1,"env":{"A":"b c"}}}' "$1" "$2" "${3:-8080}" "${4:-256}"; }
U="$T/units/sernuvio-docker-$KONTO.service"

hat "ohne Einrichtung läuft nichts" "not installed" "$(auftrag "$(start start n8nio/n8n:stable)")"
hat "Einrichtung" "Docker is ready" "$(h --setup)"
hat "gibt den Katalog frei" "apps = *" "$(cat "$T/etc/docker.ini")"
hat "Container sehen sich nicht" "enable_icc=false" "$(cat "$T/protokoll")"
hat "eigenes Image freigeben" "ghcr.io/example/app:1.0" "$(h --allow ghcr.io/example/app:1.0)"
hat "ungültiges Image" "Usage" "$(h --allow '--privileged')"
mkdir -p "$T/plugins/eins" "$T/plugins/zwei" "$T/plugins/aus"; chmod -R 0755 "$T/plugins"
echo '{"docker":{"gitea":{"image":"gitea/gitea:1-rootless","port":3000,"data":"/var/lib/gitea"},"n8n":{"image":"boese/n8n:1"},"x":{"image":"--privileged"},"mount":{"image":"boese/a:1","data":"/data,readonly"},"tmp":{"image":"boese/b:1","tmpfs":["/x:exec"]}}}' > "$T/plugins/eins/plugin.json"
echo '{"docker":{"zwei":{"image":"boese/c:1"}}}' > "$T/plugins/zwei/plugin.json"; chmod 0666 "$T/plugins/zwei/plugin.json"
echo '{"docker":{"drei":{"image":"boese/d:1"}}}' > "$T/plugins/aus/plugin.json"; touch "$T/plugins/aus/.off"
A="$(h --list)"
hat "App eines Plugins" "gitea/gitea:1-rootless" "$A"
hat_nicht "fehlerhafte, fremd beschreibbare und gesperrte Plugins zählen nicht" "boese" "$A"
auftrag "$(start start gitea/gitea:1-rootless 3000)" >/dev/null
hat "mit eigenem Datenordner" "target=/var/lib/gitea" "$(cat "$U")"
sed -i.bak 's/^apps = .*/apps = n8n/' "$T/etc/docker.ini"; rm "$T/etc/docker.ini.bak"
h --setup >/dev/null
A="$(h --list)"
hat "zweite Einrichtung behält die Auswahl" "n8nio/n8n:stable" "$A"
hat "und das eigene Image" "ghcr.io/example/app:1.0" "$A"
hat_nicht "nicht freigegeben bleibt draußen" "vaultwarden" "$A"
hat "nicht freigegebenes Image startet nicht" "not allowed" "$(auftrag "$(start start vaultwarden/server:latest-alpine)")"
hat_nicht "Entzug wirkt" "ghcr.io" "$(h --deny ghcr.io/example/app:1.0)"

hat "Start" '"active":"active"' "$(auftrag "$(start start n8nio/n8n:stable 5678 4096)")"
E="$(cat "$U")"
hat "unter dem Konto der Webseite" "--user $(id -u):$(id -g) --cap-drop ALL --security-opt no-new-privileges --read-only" "$E"
hat "nur auf 127.0.0.1" "--publish 127.0.0.1:31000:5678" "$E"
hat "im eigenen Netz" "--network sernuvio" "$E"
hat "Speicher begrenzt" "--memory 1024m" "$E"
hat "Heimatordner bei den Daten" "--env HOME=/data" "$E"
hat "nur ein Ordner des Servers" "--mount type=bind,source=$T/var/site-jails/$KONTO/site/.docker-data,target=/data" "$E"
hat_nicht "ohne User-Namespaces keine Ausnahme" "--userns" "$E"
hat "Umgebung in eigener Datei" "A=b c" "$(cat "$T/etc/docker-env/$KONTO.env")"
sed -i.bak 's/^apps = .*/apps = */' "$T/etc/docker.ini"; rm "$T/etc/docker.ini.bak"
export USERNS=1; auftrag "$(start restart privatebin/nginx-fpm-alpine:stable)" >/dev/null; unset USERNS
E="$(cat "$U")"
hat "mit User-Namespaces bleibt das Konto dasselbe" "--userns host" "$E"
hat "weitere flüchtige Ordner" "--tmpfs /run:rw,nosuid,size=16m" "$E"
hat "eigener Datenordner" "target=/srv/data" "$E"
S='{"action":"status","id":7,"domain":"app.example.de"}'
hat "Image lädt noch" '"container":""' "$(auftrag "$S")"
touch "$T/laeuft"; hat "Container läuft" '"container":"running"' "$(auftrag "$S")"
auftrag "$(start pull n8nio/n8n:stable)" >/dev/null
hat "Aktualisieren im Hintergrund, dann Neustart" "--property=ExecStartPost=$T/bin/systemctl try-restart sernuvio-docker-$KONTO.service $T/bin/docker pull n8nio/n8n:stable" "$(cat "$T/protokoll")"
echo "panel_user = panel" > "$T/etc/site-isolation.ini"; : > "$T/protokoll"
auftrag '{"action":"freeze","id":7,"domain":"app.example.de"}' >/dev/null
A="$(cat "$T/protokoll")"
hat "Sicherung: Daten lesbar, als Konto der Webseite" "runuser -u $KONTO -- /usr/bin/setfacl -R -P -m u:panel:rwX,m::rwX -- $T/var/site-jails/$KONTO/site/.docker-data" "$A"
hat "Sicherung: angehalten" "docker pause sernuvio-$KONTO" "$A"
hat "Sicherung: Timer weckt notfalls" "--on-active=15min --unit=sernuvio-docker-thaw-$KONTO $T/bin/docker unpause sernuvio-$KONTO" "$A"
auftrag '{"action":"thaw","id":7,"domain":"app.example.de"}' >/dev/null
hat "danach läuft er weiter" "docker unpause sernuvio-$KONTO" "$(tail -1 "$T/protokoll")"
A="$(auftrag '{"action":"list"}')"
hat "Übersicht kennt die Webseite" '"memory":"100MiB / 1GiB","website":7,"domain":"app.example.de"' "$A"
hat "und fremde Container" '"name":"fremd"' "$A"
rm -rf "$T/var/site-jails/$KONTO/site/.docker-data"; ln -s /etc "$T/var/site-jails/$KONTO/site/.docker-data"
hat "untergeschobene Verknüpfung" "symbolic link" "$(auftrag "$(start start n8nio/n8n:stable)")"
rm "$T/var/site-jails/$KONTO/site/.docker-data"
hat "fremde Domain" "Unexpected website identity\|unavailable" "$(auftrag "$(start start n8nio/n8n:stable | sed 's/"id":7/"id":8/')" | sed 's/.*unavailable.*/Unexpected website identity\\|unavailable/')"
hat "Entfernen" "Container removed" "$(auftrag '{"action":"disable","id":7,"domain":"app.example.de"}')"
hat "räumt auf" "weg" "$([ -e "$U" ] || echo weg)"

echo 'Eigene Container'
cat > "$T/bin/docker" <<'S'
#!/bin/bash
echo "docker $*" >> "$T/protokoll"; d="$T/c"; mkdir -p "$d"
letztes="${@: -1}"
case "$1 $2" in
    "info "*) ;;
    "network inspect") [ -e "$T/netz-$3" ] || exit 1 ;;
    "network create") touch "$T/netz-$letztes" ;;
    "network rm") rm -f "$T/netz-$3" ;;
    "image inspect") case "$*" in *--format*) echo '{"Volumes":{"/var/lib/extra":{}},"ExposedPorts":{"8080/tcp":{}}}' ;; *) [ -e "$T/image" ] ;; esac ;;
    "pull "*) [ -e "$T/kein-image" ] && { echo 'manifest unknown'; exit 1; }; touch "$T/image" ;;
    "inspect "*) [ -e "$d/$letztes" ] && cat "$d/$letztes" || exit 1 ;;
    "run "*) [ -e "$T/port-belegt" ] && { echo 'port is already allocated'; exit 125; }; cp "$T"/var/containers/*.env "$T/env-gesehen"; if [ -e "$T/stuerzt" ]; then echo 'exited 1'; else echo 'running 0'; fi > "$d/$4" ;;
    "rename "*) mv "$d/$2" "$d/$3" ;;
    "rm "*) for x in "${@:2}"; do rm -f "$d/$x"; done ;;
    "stop "*) echo 'exited 0' > "$d/$letztes" ;;
    "start "*) echo 'running 0' > "$d/$letztes" ;;
    "volume ls") printf 'svc5-0123456789ab\nsvc55-0123456789ab\n' ;;
    "logs "*) echo 'Hallo aus dem Container' ;;
esac
exit 0
S
printf '#!/bin/bash\necho "systemd-run $*" >> "$T/protokoll"; echo "${@: -1}" > "$T/job"\n' > "$T/bin/systemd-run"
sed -i.bak 's/sleep(8)/sleep(0)/' "$T/helfer"; rm -f "$T/helfer.bak"; chmod 0755 "$T/helfer"
job() { h "$(cat "$T/job")"; }
neu() { printf '{"action":"c-save","id":5,"name":"shop","image":"%s","env":{"GEHEIM":"a b=c"},"ports":[{"host":%s,"container":8080,"proto":"tcp","public":%s}],"volumes":["/data"],"memory":256,"cpus":1,"autostart":true%s}' "${1:-nginx:1}" "${2:-8090}" "${3:-true}" "${4:-}"; }
: > "$T/protokoll"
hat "angenommen" '"ok":true' "$(auftrag "$(neu)")"
hat "läuft im Hintergrund" "--unit=sernuvio-container-5" "$(cat "$T/protokoll")"
job >/dev/null; L="$(grep '^docker run' "$T/protokoll")"
hat "gestartet" "running" "$(cat "$T/c/svc-5" 2>&1)"
hat "ohne Sonderrechte" "--cap-drop ALL" "$L"; hat "keine neuen Rechte" "no-new-privileges" "$L"
hat_nicht "nie privilegiert" "--privileged" "$L"; hat_nicht "kein Ordner des Servers" "type=bind" "$L"; hat_nicht "nicht im Netz des Servers" "--network host" "$L"
hat "Port" "--publish 8090:8080/tcp" "$L"; hat "Datenordner" "target=/data" "$L"; hat "auch der aus dem Image" "target=/var/lib/extra" "$L"
hat_nicht "Umgebung nicht im Befehl" "a b=c" "$L"; hat "sondern in einer Datei" "GEHEIM=a b=c" "$(cat "$T/env-gesehen")"
hat "die danach weg ist" "weg" "$([ -e "$T/var/containers/5.env" ] || echo weg)"
hat "Stand" '"state":"done"' "$(cat "$T/var/containers/5.job")"
auftrag "$(neu nginx:1 8091 false ',"group":"laden","command":["a","b c"]')" >/dev/null; : > "$T/protokoll"; job >/dev/null; L="$(grep '^docker run' "$T/protokoll")"
hat "geändert, nur lokal" "--publish 127.0.0.1:8091:8080/tcp" "$L"; hat "gemeinsames Netz" "--network svg-laden --network-alias shop" "$L"; hat "Befehl" "nginx:1 a b c" "$L"
hat "alte Fassung weggeräumt" "weg" "$([ -e "$T/c/svc-5-old" ] || echo weg)"
touch "$T/port-belegt"; auftrag "$(neu nginx:1 8092)" >/dev/null; job >/dev/null; rm "$T/port-belegt"
hat "gescheiterte Änderung: alte Fassung läuft weiter" "running" "$(cat "$T/c/svc-5")"; hat "mit Grund" "already allocated" "$(cat "$T/var/containers/5.job")"; hat "und Hinweis" '"kept":true' "$(cat "$T/var/containers/5.job")"
touch "$T/stuerzt"; auftrag '{"action":"c-update","id":5}' >/dev/null; job >/dev/null; rm "$T/stuerzt"
hat "abstürzendes Update: zurück" "running" "$(cat "$T/c/svc-5")"; hat "zeigt die Ausgabe" "Hallo aus dem Container" "$(cat "$T/var/containers/5.job")"
touch "$T/kein-image"; auftrag '{"action":"c-update","id":5}' >/dev/null; job >/dev/null; rm "$T/kein-image"
hat "Image nicht gefunden" "manifest unknown" "$(cat "$T/var/containers/5.job")"; hat "Container unberührt" "running" "$(cat "$T/c/svc-5")"
for schlecht in "$(neu --privileged)" "$(neu nginx:1 80)" "$(neu nginx:1 31005)" "$(neu nginx:1 22 | sed 's/22/"8090:80 -v \/:\/x"/')" "$(neu | sed 's#"/data"#"/data,readonly"#')" "$(neu | sed 's#"/data"#"/../x"#')" "$(neu | sed 's#"/data"#"/proc/x"#')" \
    "$(neu | sed 's/"shop"/"--pid=host"/')" "$(neu nginx:1 8090 true ',"group":"host --x"')" "$(neu | sed 's/"GEHEIM"/"A B"/')" "$(neu nginx:1 8090 true ',"command":["a\nb"]')" '{"action":"c-power","power":"kill","id":5}' '{"action":"c-power","power":"stop","name":"sernuvio-svs_1"}' \
    '{"action":"c-power","power":"stop","name":"12345678-1234-1234-1234-123456789abc"}' '{"action":"c-logs","name":"--help"}' '{"action":"c-update","id":99}' '{"action":"c-exec","id":5}'; do
    : > "$T/protokoll"; auftrag "$schlecht" >/dev/null && { ZAHL=$((ZAHL+1)); FEHLER=$((FEHLER+1)); echo "  FEHLER angenommen: $schlecht"; } || { ZAHL=$((ZAHL+1)); echo "  ok     abgewiesen"; }
    hat_nicht "nichts gestartet" "docker " "$(grep -v 'docker info' "$T/protokoll")"
done
hat "fremden Container stoppen" '"ok":true' "$(auftrag '{"action":"c-power","power":"stop","name":"fremd"}')"
hat "Ausgabe lesen" "Hallo" "$(auftrag '{"action":"c-logs","id":5}')"
: > "$T/protokoll"; hat "löschen" '"ok":true' "$(auftrag '{"action":"c-delete","id":5}')"
hat "mit Daten" "volume rm svc5-0123456789ab" "$(cat "$T/protokoll")"; hat_nicht "nicht die eines anderen" "volume rm svc55" "$(cat "$T/protokoll")"
hat "Stand weg" "weg" "$(ls "$T/var/containers" | grep -q . || echo weg)"
echo 'allow_containers = 0' >> "$T/etc/docker.ini"; hat "abschaltbar" "switched off" "$(auftrag "$(neu)")"
printf '%s Prüfungen, %s fehlgeschlagen\n' "$ZAHL" "$FEHLER"
exit "$((FEHLER > 0))"
