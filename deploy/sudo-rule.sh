#!/usr/bin/env bash
# Die sudo-Regel der Helfer aus der Vorlage bauen. Geladen von install.sh und apply-release.sh.

# $1 Vorlage, $2 Panel-Benutzer, $3 Zieldatei. Scheitert, wenn visudo das Ergebnis nicht annimmt.
sudo_regel_bauen() {
    sed "s/@PANEL_USER@/$2/" "$1" > "$3"
    visudo -cf "$3" >/dev/null 2>&1 && return 0
    # sudo-rs (Ubuntu ab 25.10) kennt requiretty nicht und verwirft deswegen die ganze Datei
    sed -i.bak '/^Defaults.*requiretty/d' "$3"
    rm -f "$3.bak"
    visudo -cf "$3" >/dev/null 2>&1
}
