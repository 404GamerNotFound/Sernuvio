#!/usr/bin/env bash
# Prüft deploy/fpm-sandbox.sh mit nachgebautem systemctl. Ändert nichts am System.
set -uo pipefail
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
printf '%d Prüfungen, %d fehlgeschlagen\n' "$gut" "$schlecht"
[ "$schlecht" -eq 0 ]
