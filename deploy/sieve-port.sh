#!/usr/bin/env bash
# Debian 13 öffnet für die Mailfilter neben 4190 auch den veralteten Port 2000, auf allen Adressen
# (/etc/dovecot/conf.d/20-managesieve.conf). Bis 0.35.1 beschränkte Sernuvio nur 4190, und der Serverschutz
# gab 2000 frei, weil dort etwas lauschte. Geladen von install.sh und apply-release.sh.

SIEVE_DATEI="${SIEVE_DATEI:-/etc/dovecot/conf.d/93-sernuvio-managesieve.conf}"

# Nur für Dateien älterer Fassungen: Danach steht die Zeile darin, und die Firewall bleibt unberührt.
sieve_port_schliessen() {
    local vorher lauscht regeln
    [ -f "$SIEVE_DATEI" ] || return 0
    ! grep -q 'sieve_deprecated' "$SIEVE_DATEI" || return 0
    vorher="$(cat "$SIEVE_DATEI")"
    printf '%s\n' 'service managesieve-login {' '  inet_listener sieve_deprecated {' '    port = 0' '  }' '}' >> "$SIEVE_DATEI"
    if ! doveconf -n >/dev/null 2>&1; then
        printf '%s\n' "$vorher" > "$SIEVE_DATEI"
        return 1
    fi
    systemctl restart dovecot >/dev/null 2>&1 || return 1

    # Die Freigabe nur zurücknehmen, wenn dort niemand mehr lauscht und sie keinen eigenen Vermerk trägt
    lauscht="$(ss -H -tln 2>/dev/null | awk '{print $4}')" || return 0
    ! grep -qE ':2000$' <<< "$lauscht" || return 0
    command -v ufw >/dev/null 2>&1 || return 0
    regeln="$(ufw status 2>/dev/null)" || return 0
    if grep -qE '^2000/tcp +ALLOW +Anywhere *$' <<< "$regeln"; then
        ufw delete allow 2000/tcp >/dev/null 2>&1 || true
    fi
}
