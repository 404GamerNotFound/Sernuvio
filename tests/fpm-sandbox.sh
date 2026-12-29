#!/usr/bin/env bash
# Prüft deploy/fpm-sandbox.sh mit nachgebautem systemctl. Ändert nichts am System.
set -uo pipefail
. "$(cd "$(dirname "$0")/.." && pwd)"/deploy/lang.sh; sprache_waehlen de; export SV_LANG; export -f txt   # geprüft werden die deutschen Meldungen
cd "$(dirname "$0")/.." || exit 1
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
gut=0; schlecht=0
gleich() { if [ "$1" = "$2" ]; then gut=$((gut+1)); else schlecht=$((schlecht+1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$3" "$1" "$2"; fi; }

export FPM_ETC="$T/etc"
mkdir -p "$T/etc/php/8.3/fpm/pool.d" "$T/etc/php/8.4/fpm/pool.d" "$T/etc/systemd/system"
: > "$T/laufend"
# Ein Dienst ist abgeschottet, solange die Ergänzung nicht geladen und er nicht neu gestartet ist
systemctl() {
    printf '%s\n' "$*" >> "$T/laufend"
    case "$1" in
        show)
            if [ -f "$T/frei" ]; then printf 'ProtectSystem=no\nRestrictNamespaces=no\nPrivateDevices=no\n'
            else printf 'ProtectSystem=full\nRestrictNamespaces=cgroup ipc\nPrivateDevices=yes\n'; fi ;;
        try-restart) [ ! -f "$T/kaputt" ] ;;
    esac
}
. deploy/fpm-sandbox.sh
D="$T/etc/systemd/system/php8.4-fpm.service.d/sernuvio.conf"

: > "$T/etc/php/8.4/fpm/pool.d/sernuvio-panel.conf"
gleich php8.4-fpm.service "$(fpm_panel_dienste php8.3-fpm.service php8.4-fpm.service)" 'nur der Dienst der Oberfläche'
aus="$(fpm_freigeben php8.3-fpm.service php8.4-fpm.service)"; gleich 0 $? 'Rückgabe'
gleich ja "$([ -n "$aus" ] && echo ja)" 'Meldung'
gleich 1 "$(grep -c '^ProtectSystem=no$' "$D")" 'Ergänzung geschrieben'
gleich 1 "$(grep -c '^RestrictAddressFamilies=$' "$D")" 'Adressfamilien zurückgesetzt'
gleich 'daemon-reload try-restart php8.4-fpm.service' "$(grep -v '^show' "$T/laufend" | tr '\n' ' ' | sed 's/ $//')" 'neu geladen, dann neu gestartet'
gleich '' "$(ls "$T/etc/systemd/system" | grep 8.3)" 'anderer Dienst unberührt'

: > "$T/frei"; : > "$T/laufend"
fpm_freigeben php8.4-fpm.service
gleich 0 "$(grep -c restart "$T/laufend")" 'ohne Abschottung kein Neustart'

rm "$T/frei" "$D"; : > "$T/kaputt"
fpm_freigeben php8.4-fpm.service >/dev/null; gleich 1 $? 'Neustart gescheitert'
gleich nein "$([ -f "$D" ] || echo nein)" 'Ergänzung zurückgenommen'

rm "$T/etc/php/8.4/fpm/pool.d/sernuvio-panel.conf"
gleich 'php8.3-fpm.service php8.4-fpm.service' "$(fpm_panel_dienste php8.3-fpm.service php8.4-fpm.service | tr '\n' ' ' | sed 's/ $//')" 'ohne eigenen Pool alle laufenden'
gleich '' "$(fpm_panel_dienste)" 'ohne PHP nichts'

# Derselbe Pool in mehreren PHP-Versionen: 8.4 läuft und gehört zur Kommandozeile, 8.6 ist daran gescheitert
P="$T/etc/php"; mkdir -p "$P/8.6/fpm/pool.d"; CLI=8.4; LAEUFT=' 8.4 '
php() { printf '%s' "$CLI"; }
systemctl() {
    printf '%s\n' "$*" >> "$T/laufend"
    case "$1" in is-active) local v="${3#php}"; [[ "$LAEUFT" == *" ${v%-fpm.service} "* ]] ;; esac
}
beide() { : > "$P/8.4/fpm/pool.d/sernuvio-panel.conf"; : > "$P/8.6/fpm/pool.d/sernuvio-panel.conf"; rm -f "$P"/*/fpm/pool.d/*.doppelt; : > "$T/laufend"; }
gleich '' "$(fpm_pool_version sernuvio-panel)" 'kein Pool, keine Version'
beide; gleich 8.4 "$(fpm_pool_version sernuvio-panel)" 'Version der Kommandozeile'
aus="$(fpm_doppelte)"; gleich ja "$([[ "$aus" == *'nur noch in PHP 8.4 (nicht mehr in 8.6)'* ]] && echo ja)" 'Meldung zum doppelten Pool'
gleich '8.4 8.6.doppelt' "$(cd "$P" && for f in */fpm/pool.d/sernuvio-panel.conf*; do v="${f%%/*}"; printf '%s%s ' "$v" "${f##*.conf}"; done | sed 's/ $//')" 'nur der falsche ist weg'
gleich 'reset-failed php8.6-fpm.service restart php8.6-fpm.service reset-failed php8.4-fpm.service restart php8.4-fpm.service' \
    "$(grep -E '^(restart|reset)' "$T/laufend" | tr '\n' ' ' | sed 's/ $//')" 'erst der falsche, dann der richtige'
: > "$T/laufend"; fpm_doppelte; gleich 0 "$(grep -c '^restart' "$T/laufend")" 'danach kein Neustart mehr'
beide; CLI=8.3; LAEUFT=' 8.6 '; gleich 8.6 "$(fpm_pool_version sernuvio-panel)" 'sonst die laufende'
LAEUFT=' '; gleich 8.4 "$(fpm_pool_version sernuvio-panel)" 'sonst die erste'
printf '%d Prüfungen, %d fehlgeschlagen\n' "$gut" "$schlecht"
[ "$schlecht" -eq 0 ]
