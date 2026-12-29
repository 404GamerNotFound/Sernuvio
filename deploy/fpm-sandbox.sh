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

fpm_laeuft() { systemctl is-active --quiet "php$1-fpm.service" 2>/dev/null; }

# Unter welcher PHP-Version liegt der Pool $1? Bei mehreren: die des php auf der Kommandozeile, sonst eine laufende, sonst die erste.
# Gibt nichts aus, wenn es ihn nicht gibt.
fpm_pool_version() {
    local pool v cli erste="" laufend=""
    cli="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    for pool in "$FPM_ETC"/php/*/fpm/pool.d/"$1".conf; do
        [ -f "$pool" ] || continue
        v="${pool#"$FPM_ETC"/php/}"; v="${v%%/*}"
        if [ "$v" = "$cli" ]; then printf '%s' "$v"; return 0; fi
        erste="${erste:-$v}"
        if [ -z "$laufend" ] && fpm_laeuft "$v"; then laufend="$v"; fi
    done
    printf '%s' "${laufend:-$erste}"
}

# Bis 0.35.0 nahm install.sh für die Oberfläche die neueste PHP-Version. Kam später eine dazu, lag derselbe Pool in zweien. Beide
# wollen denselben Socket, und einer der beiden PHP-Dienste startet nicht mehr, samt aller Webseiten darin.
fpm_doppelte() {
    local name bleibt pool v noetig
    for name in sernuvio-panel sernuvio-webmail sernuvio-analytics; do
        bleibt="$(fpm_pool_version "$name")"
        [ -n "$bleibt" ] || continue
        noetig=0
        for pool in "$FPM_ETC"/php/*/fpm/pool.d/"$name".conf; do
            v="${pool#"$FPM_ETC"/php/}"; v="${v%%/*}"
            [ -f "$pool" ] && [ "$v" != "$bleibt" ] || continue
            mv -f -- "$pool" "$pool.doppelt" || continue
            noetig=1
            systemctl reset-failed "php$v-fpm.service" 2>/dev/null || true
            if fpm_laeuft "$v" || systemctl is-enabled --quiet "php$v-fpm.service" 2>/dev/null; then
                systemctl restart "php$v-fpm.service" 2>/dev/null || printf 'php%s-fpm startet nicht: journalctl -u php%s-fpm\n' "$v" "$v"
            fi
            printf '%s\n' "$(txt "Pool $name existed twice, now only in PHP $bleibt (no longer in $v)." "Pool $name lag doppelt vor, jetzt nur noch in PHP $bleibt (nicht mehr in $v).")"
        done
        # Der andere Dienst nimmt den gemeinsamen Socket beim Beenden mit
        if [ "$noetig" -eq 1 ]; then
            systemctl reset-failed "php$bleibt-fpm.service" 2>/dev/null || true
            systemctl restart "php$bleibt-fpm.service" 2>/dev/null || printf 'php%s-fpm startet nicht: journalctl -u php%s-fpm\n' "$bleibt" "$bleibt"
        fi
    done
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
            printf '%s\n' "$(txt "Removed the sandbox of $dienst, otherwise the helpers could not set anything up." "Abschottung von $dienst aufgehoben, sonst könnten die Helfer nichts einrichten.")"
        else
            rm -f -- "$ordner/sernuvio.conf"
            systemctl daemon-reload
            systemctl restart "$dienst" || true
            fehler=1
        fi
    done < <(fpm_panel_dienste "$@" | sort -u)
    return "$fehler"
}
