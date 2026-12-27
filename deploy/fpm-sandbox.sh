# shellcheck shell=bash
# Debian ab 13 (und packages.sury.org) startet PHP-FPM mit ProtectSystem=full, RestrictNamespaces und weiteren Sperren. Was
# das Panel über sudo als root startet, erbt sie: /etc ist dort schreibgeschützt, und kein Helfer kann den Webserver
# einrichten, Pakete einspielen oder Netzregeln setzen. Deshalb gelten sie für den Dienst mit dem Pool der Oberfläche
# nicht. Isolierte Webseiten haben eigene, weiterhin abgeschottete Dienste.
# Benutzt von install.sh und apply-release.sh.

FPM_ETC="${FPM_ETC:-/etc}"

# Dienst mit dem Pool der Oberfläche. Ohne eigenen Pool alle genannten ($@), dann läuft sie in einem davon mit
fpm_panel_dienste() {
    local pool gefunden=""
    for pool in "$FPM_ETC"/php/*/fpm/pool.d/sernuvio-panel.conf; do
        [ -f "$pool" ] || continue
        gefunden=1
        pool="${pool#"$FPM_ETC"/php/}"
        printf 'php%s-fpm.service\n' "${pool%%/*}"
    done
    if [ -f "$FPM_ETC/php-fpm.d/sernuvio-panel.conf" ]; then
        gefunden=1
        printf 'php-fpm.service\n'
    fi
    [ -n "$gefunden" ] || [ $# -eq 0 ] || printf '%s\n' "$@"
}

fpm_abgeschottet() {
    local werte
    werte="$(systemctl show "$1" -p ProtectSystem -p RestrictNamespaces -p PrivateDevices -p ProtectKernelTunables -p ProtectKernelModules \
        -p ProtectControlGroups -p NoNewPrivileges 2>/dev/null)" || return 1
    # Nicht über eine Leitung: Mit pipefail gälte ein früh zufriedenes grep als Fehler
    grep -qvE '=(no)?$' <<< "$werte"
}

# $@ laufende PHP-Dienste. Startet nur neu, was wirklich abgeschottet lief. Rückgabe 1: hat nicht geklappt
fpm_freigeben() {
    local dienst ordner fehler=0
    while IFS= read -r dienst; do
        [ -n "$dienst" ] && fpm_abgeschottet "$dienst" || continue
        ordner="$FPM_ETC/systemd/system/$dienst.d"
        mkdir -p "$ordner" && chmod 0755 "$ordner" || return 1
        cat > "$ordner/sernuvio.conf" <<'EINHEIT'
# Von Sernuvio angelegt: Die Oberfläche startet über sudo Helfer, die als root unter /etc schreiben.
[Service]
ProtectSystem=no
PrivateDevices=no
ProtectKernelModules=no
ProtectKernelTunables=no
ProtectControlGroups=no
RestrictRealtime=no
RestrictAddressFamilies=
RestrictNamespaces=no
NoNewPrivileges=no
EINHEIT
        chmod 0644 "$ordner/sernuvio.conf"
        systemctl daemon-reload
        if systemctl try-restart "$dienst"; then
            printf 'Abschottung von %s aufgehoben, sonst könnten die Helfer nichts einrichten.\n' "$dienst"
        else
            rm -f -- "$ordner/sernuvio.conf"
            systemctl daemon-reload
            systemctl restart "$dienst" || true
            fehler=1
        fi
    done < <(fpm_panel_dienste "$@" | sort -u)
    return "$fehler"
}
