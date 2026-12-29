#!/usr/bin/env bash
# Speichergrenzen vom Dateisystem durchsetzen (Gruppen-Quote). Von install.sh geladen: dq_einrichten.
# Jede getrennte Webseite hat eine eigene Gruppe, und ihre Ordner geben sie an jede neue Datei weiter. Deshalb zählt die
# Gruppe, nicht der Benutzer: Dateien legt auch das Panel an. Die Grenzen selbst setzt sernuvio-site-isolation (limits).
#
# Nur ext4, denn dort geht es ohne Neustart. XFS kennt Quoten nur ab dem Einhängen; sind sie dort schon an, reicht das auch.

DQ_ORDNER=/var/lib/sernuvio
DQ_MARKE=/etc/sernuvio/disk-quota

# quotaon -p endet mit 1, wenn die Quote an ist: nur den Text ansehen (pipefail)
dq_an() { grep -q 'group quota on .* is on' <<<"$(quotaon -pg "$1" 2>/dev/null)"; }

dq_fehler() { local t; t="$(findmnt --verify --tab-file "$1" 2>&1 || true)"; grep -c '\[E\]' <<<"$t" || true; }

dq_einrichten() {
    local ziel typ optionen sicherung zeile grund
    read -r ziel typ <<<"$(findmnt -n -o TARGET,FSTYPE -T "$DQ_ORDNER" 2>/dev/null)"
    optionen="$(findmnt -n -o OPTIONS -T "$DQ_ORDNER" 2>/dev/null)"
    if [ -z "$ziel" ]; then txt "File system of $DQ_ORDNER not recognised" "Dateisystem von $DQ_ORDNER nicht erkannt"; return 1; fi
    if [ "$typ" = xfs ] && [[ ",$optionen," =~ ,(grpquota|gquota), ]]; then dq_merken "$ziel"; return 0; fi
    if [ "$typ" != ext4 ]; then txt "$ziel is $typ. Only ext4 enforces disk limits (XFS if it is mounted with gquota)" "$ziel ist $typ. Speichergrenzen setzt nur ext4 durch (XFS, wenn es mit gquota eingehängt ist)"; return 2; fi
    if ! command -v quotacheck >/dev/null 2>&1; then
        if command -v apt-get >/dev/null 2>&1; then DEBIAN_FRONTEND=noninteractive apt-get install -y -q quota >/dev/null 2>&1
        else dnf install -y -q quota >/dev/null 2>&1; fi
        command -v quotacheck >/dev/null 2>&1 || { txt "The package quota could not be installed" "Das Paket quota ließ sich nicht installieren"; return 1; }
    fi
    # Manche Mietserver haben einen Kernel ohne dieses Modul
    if ! grep -q quota_v2 /lib/modules/"$(uname -r)"/modules.builtin 2>/dev/null && ! modprobe quota_v2 2>/dev/null; then
        txt "The kernel does not support quotas (module quota_v2 is missing)" "Der Kernel kann keine Quoten (Modul quota_v2 fehlt)"; return 2
    fi
    if ! dq_an "$ziel"; then
        if [[ ! ",$optionen," =~ ,(grpquota|grpjquota=[^,]*), ]]; then
            mount -o remount,grpquota "$ziel" 2>/dev/null || { echo "$ziel nimmt die Option grpquota nicht an"; return 1; }
        fi
        # -m: im laufenden Betrieb zählen. Was sich währenddessen ändert, fehlt höchstens um ein paar Dateien
        grund="$(quotacheck -cgm "$ziel" 2>&1 || quotacheck -gm "$ziel" 2>&1 || true)"
        grund="$grund $(quotaon -g "$ziel" 2>&1 || true)"
        dq_an "$ziel" || { txt "Could not switch on the quota on $ziel:" "Die Quote auf $ziel ließ sich nicht einschalten:"; printf ' %s' "$(tr '\n' ' ' <<<"$grund" | tail -c 300)"; return 1; }
    fi
    # Damit es einen Neustart übersteht. Erst hier: Eine fstab, die nicht stimmt, hielte den Server beim Start auf
    zeile="$(awk -v z="$ziel" '$1 !~ /^#/ && $2 == z {print NR; exit}' /etc/fstab)"
    if [ -n "$zeile" ] && ! sed -n "${zeile}p" /etc/fstab | grep -qE 'grpj?quota'; then
        sicherung="/etc/fstab.vor-sernuvio"
        [ -e "$sicherung" ] || cp -p /etc/fstab "$sicherung"
        cp -p /etc/fstab /etc/fstab.neu
        awk -v n="$zeile" 'NR == n {$4 = $4 ",grpquota"} {print}' /etc/fstab > /etc/fstab.neu
        # Nur neue Fehler zählen: Einträge, die schon vorher nicht stimmten, ändert das hier nicht
        if [ "$(dq_fehler /etc/fstab.neu)" -gt "$(dq_fehler /etc/fstab)" ]; then
            rm -f /etc/fstab.neu; txt "The changed fstab does not pass the check; the quota is off after a restart" "Die geänderte fstab besteht die Prüfung nicht; nach einem Neustart ist die Quote aus"
        else
            mv /etc/fstab.neu /etc/fstab; systemctl daemon-reload 2>/dev/null || true
        fi
    elif [ -z "$zeile" ]; then
        txt "$ziel is not in /etc/fstab; the quota is off after a restart" "$ziel steht nicht in /etc/fstab; nach einem Neustart ist die Quote aus"
    fi
    dq_merken "$ziel"
    return 0
}

dq_merken() { printf '%s\n' "$1" > "$DQ_MARKE"; chmod 0644 "$DQ_MARKE"; }
