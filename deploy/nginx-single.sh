#!/usr/bin/env bash
# Übrig gebliebene nginx-Hauptprozesse beenden. Geladen von install.sh und apply-release.sh.
#
# Debian und Ubuntu tauschen nginx bei jeder Paketinstallation im laufenden Betrieb aus („Upgrading binary nginx“). Dabei laufen kurz zwei
# Hauptprozesse, und manchmal bleibt der alte übrig. Er beantwortet weiter Anfragen mit seinem alten Stand, während systemd nur den neuen
# neu lädt: Eine frisch angelegte Webseite zeigt dann „Welcome to nginx“, und ein Neustart scheitert am belegten Port.

# Hauptprozesse dieses Systems mit der üblichen Konfiguration, je Zeile eine Nummer. Container und ein eigenes nginx (-c) zählen nicht.
nginx_hauptprozesse() {
    local p pid
    for p in "${NGINX_PROC:-/proc}"/[0-9]*; do
        pid="${p##*/}"
        case "$(tr '\0' ' ' < "$p/cmdline" 2>/dev/null)" in
            *" -c "*) ;;
            "nginx: master process nginx"*|"nginx: master process /usr/sbin/nginx"*)
                [ "$(readlink "$p/ns/pid" 2>/dev/null)" = "$(readlink "${NGINX_PROC:-/proc}/self/ns/pid" 2>/dev/null)" ] && printf '%s\n' "$pid" ;;
        esac
    done
    return 0
}

# Rückgabe 0: alles gut oder in Ordnung gebracht
nginx_einer() {
    command -v nginx >/dev/null 2>&1 && command -v systemctl >/dev/null 2>&1 || return 0
    local alle zahl i pid
    # Ein Wechsel dauert ein paar Sekunden und räumt meist selbst auf
    for ((i = 0; i < ${NGINX_WARTEN:-8}; i++)); do
        alle="$(nginx_hauptprozesse)"
        zahl="$(grep -c . <<<"$alle" || true)"
        [ "$zahl" -gt 1 ] || return 0
        sleep 1
    done
    nginx -t >/dev/null 2>&1 || return 1
    systemctl stop nginx >/dev/null 2>&1 || true
    for pid in $(nginx_hauptprozesse); do kill -QUIT "$pid" 2>/dev/null || true; done
    for ((i = 0; i < ${NGINX_WARTEN:-8}; i++)); do [ -n "$(nginx_hauptprozesse)" ] || break; sleep 1; done
    for pid in $(nginx_hauptprozesse); do kill -KILL "$pid" 2>/dev/null || true; done
    systemctl start nginx >/dev/null 2>&1
}
