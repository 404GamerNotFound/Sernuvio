#!/usr/bin/env bash
# Den Port des privaten Netzes in der Firewall offen halten. Geladen von hardening.sh und apply-release.sh.
#
# WireGuard läuft im Kernel über UDP und taucht unter den lauschenden TCP-Ports nicht auf. Ist der Port zu,
# reißt die Verbindung zwischen den Servern spätestens nach einem Neustart ab, und zwar ohne Meldung.

# Ports, zu denen es in der Firewall noch keine Regel gibt. Wer sie auf einzelne Adressen beschränkt hat, behält das.
# wg-admin verwaltet sernuvio-vpn selbst; ohne festen ListenPort wechselt der Port bei jedem Start.
wireguard_ports() {
    local regeln schnittstelle port conf ordner="${WIREGUARD_ORDNER:-/etc/wireguard}"
    command -v wg >/dev/null 2>&1 || return 0
    regeln="$(ufw show added 2>/dev/null || true; firewall-cmd --list-all 2>/dev/null || true)"
    wg show all listen-port 2>/dev/null | while read -r schnittstelle port; do
        [ "$schnittstelle" != wg-admin ] && [[ "$port" =~ ^[1-9][0-9]*$ ]] || continue
        conf="$ordner/$schnittstelle.conf"
        if [ -f "$conf" ] && ! grep -qiE '^[[:space:]]*ListenPort[[:space:]]*=' "$conf"; then continue; fi
        grep -qE "(^|[^0-9])$port([^0-9]|\$)" <<<"$regeln" || printf '%s/udp\n' "$port"
    done
}

# Für Updates: nachholen, was frühere Fassungen des Serverschutzes vergessen haben. Nur im Verbund.
wireguard_nachziehen() {
    local ordner="${SERNUVIO_ORDNER:-/etc/sernuvio}" p
    [ -f "$ordner/sync-receiver.conf" ] || [ -f "$ordner/sync.key" ] || return 0
    for p in $(wireguard_ports); do
        if ufw status 2>/dev/null | grep -q '^Status: active'; then
            ufw allow "$p" comment sernuvio-wireguard >/dev/null || continue
        elif firewall-cmd --state >/dev/null 2>&1; then
            firewall-cmd --permanent --add-port="$p" >/dev/null && firewall-cmd --reload >/dev/null || continue
        else
            continue
        fi
        printf '%s\n' "$(txt "Firewall: opened $p for the private connection between the servers" "Firewall: $p für die private Verbindung zwischen den Servern freigegeben")"
    done
}
