#!/usr/bin/env bash
# shellcheck shell=bash
# Arbeitsspeicher sparen, den niemand braucht. Von install.sh und jedem Update, wiederholbar.
#   1. Rspamd: Postfix spricht nur mit dem Milter-Prozess, und der prüft selbst (self_scan). Die „normalen“ Prozesse, je
#      Prozessorkern einer, warteten deshalb immer vergeblich.
#   2. PHP: Der mitgelieferte Pool „www“ hält je PHP-Version ständig zwei Prozesse bereit, auch wenn keine Webseite ihn
#      nutzt. Mit „ondemand“ startet er bei Bedarf und endet nach einer Minute.
# Eigene Einstellungen bleiben: Geändert wird nur die unveränderte Vorgabe der Pakete.

RSPAMD_ETC="${RSPAMD_ETC:-/etc/rspamd}"
FPM_POOLS="${FPM_POOLS:-/etc/php}"

speicher_rspamd() {
    local datei="$RSPAMD_ETC/local.d/worker-normal.inc"
    command -v rspamadm >/dev/null 2>&1 && [ ! -e "$datei" ] \
        && grep -qs 'self_scan = yes' "$RSPAMD_ETC/local.d/worker-proxy.inc" || return 0
    printf '# Von Sernuvio geschrieben: Der Milter prüft selbst, siehe worker-proxy.inc\nenabled = false;\n' > "$datei"
    if rspamadm configtest >/dev/null 2>&1; then
        if systemctl is-active --quiet rspamd; then systemctl restart rspamd >/dev/null 2>&1 || true; fi
    else
        rm -f "$datei"
    fi
}

speicher_fpm() {
    local www ordner version zusatz
    for www in "$FPM_POOLS"/*/fpm/pool.d/www.conf; do
        [ -f "$www" ] || continue
        ordner="$(dirname "$www")"; zusatz="$ordner/zz-sernuvio-www.conf"
        version="$(basename "$(dirname "$(dirname "$ordner")")")"
        [ ! -e "$zusatz" ] && grep -q '^pm = dynamic' "$www" && grep -q '^pm.max_children = 5$' "$www" || continue
        # Gleicher Name: PHP-FPM ergänzt damit den Pool aus www.conf. Ohne www.conf diese Datei löschen.
        printf '; Von Sernuvio geschrieben: Prozesse nur bei Bedarf\n[www]\npm = ondemand\npm.process_idle_timeout = 60s\n' > "$zusatz"
        if "php-fpm$version" -t >/dev/null 2>&1; then
            if systemctl is-active --quiet "php$version-fpm"; then systemctl reload "php$version-fpm" >/dev/null 2>&1 || true; fi
        else
            rm -f "$zusatz"
        fi
    done
}

speicher_sparen() {
    speicher_rspamd
    speicher_fpm
}
