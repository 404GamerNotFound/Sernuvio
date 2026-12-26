#!/usr/bin/env bash
#
# Einzelne Teile von install.sh mit nachgebauten Befehlen prüfen. Ändert nichts am System.
#
#   bash tests/install.sh
#
set -uo pipefail
PROJEKT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/sernuvio-install.XXXXXX")"
trap 'rm -rf -- "$T"' EXIT
FEHLER=0
hat() { # Name, Muster, Text
    if grep -qF -- "$2" <<<"$3"; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: »%s« fehlt in »%s«\n' "$1" "$2" "$3"; FEHLER=1; fi
}
hat_nicht() {
    if grep -qF -- "$2" <<<"$3"; then printf '  FEHLER %s: »%s« steht da\n' "$1" "$2"; FEHLER=1; else printf '  ok     %s\n' "$1"; fi
}
teil() { sed -n "/$1/,/$2/p" "$PROJEKT/install.sh"; }

mkdir "$T/bin"
# crond gibt es auf Debian nicht: systemctl endet dann mit 1
cat > "$T/bin/systemctl" <<'S'
#!/bin/sh
case "$*" in *list-unit-files*crond*) exit 1 ;; *list-unit-files*) echo "test-fpm.service enabled" ;; esac
S
printf '#!/bin/sh\nprintf "Filesystem 1M Used Available Cap Mounted\\n/dev/x 9 9 %%s 99%%%% /\\n" "$(cat "%s/frei")"\n' "$T" > "$T/bin/df"
printf '#!/bin/sh\necho /dev/mapper/ubuntu--vg-ubuntu--lv\n' > "$T/bin/findmnt"
printf '#!/bin/sh\ncat "%s/rest" 2>/dev/null\n' "$T" > "$T/bin/lvs"
chmod 0755 "$T/bin/"*

{
    echo 'set -euo pipefail; F_GRUEN=""; F_GELB=""; F_ROT=""; F_AUS=""; JA=1; PM=apt; OHNE_PAKETE=0; PHPBIN=/bin/true; OFFENE_ERWEITERUNGEN=()'
    teil '^ok()' '^# --- Schalter'
    teil '^dienste_starten()' '^}'
    echo 'frage_ja() { return 0; }; pakete_installieren() { FEHLGESCHLAGENE_PAKETE=(mariadb-server); [ -z "${VOLL:-}" ] || echo 3 > "$VOLL"; return "${KAPUTT:-0}"; }'
    echo 'FEHLENDE_PAKETE=(mariadb-server)'
    teil '^if \[ "${#FEHLENDE_PAKETE' '^fi$'
    echo 'echo WEITER; [ -z "${STURZ:-}" ] || { false; }; echo ENDE'
} > "$T/lauf.sh"
lauf() { env PATH="$T/bin:$PATH" "$@" bash "$T/lauf.sh" 2>&1; }

echo 20000 > "$T/frei"
hat "fehlender Dienst bricht nicht ab" "ENDE" "$(lauf)"
hat "stiller Abbruch nennt die Stelle" "Unerwartet abgebrochen: lauf.sh, Zeile" "$(lauf STURZ=1)"
A="$(lauf KAPUTT=1)"
hat "fehlendes Paket wird genannt" "Nicht installiert: mariadb-server" "$A"
hat "und es geht weiter" "ENDE" "$A"
A="$(lauf KAPUTT=1 VOLL="$T/frei")"
hat "volle Platte wird erkannt" "Die Platte ist voll: nur noch 3 MB" "$A"
hat_nicht "volle Platte hält an" "WEITER" "$A"
hat_nicht "gewollter Abbruch ohne Zusatz" "Unerwartet" "$A"
echo 1200 > "$T/frei"; echo '  51200.00' > "$T/rest"
A="$(lauf)"
hat "zu wenig Platz vorher gemeldet" "nur noch 1200 MB frei" "$A"
hat "nicht zugeteilter Platz genannt" "lvextend -r -l +100%FREE /dev/mapper/ubuntu--vg-ubuntu--lv" "$A"

# sudo-rs kennt requiretty nicht: Die Regel muss trotzdem durchgehen, sonst läuft kein Helfer
echo ". '$PROJEKT/deploy/sudo-rule.sh'; sudo_regel_bauen '$PROJEKT/deploy/sernuvio.sudoers' sernuvio '$T/regel' && echo ANGENOMMEN; cat '$T/regel'" > "$T/sudo.sh"
printf '#!/bin/sh\n! grep -q "^Defaults.*requiretty" "$2"\n' > "$T/bin/visudo"; chmod 0755 "$T/bin/visudo"
A="$(PATH="$T/bin:$PATH" bash "$T/sudo.sh")"
hat_nicht "sudo-rs: Zeile entfällt" "!requiretty" "$A"
hat "sudo-rs: Helfer bleiben erlaubt" 'sernuvio ALL=(root) NOPASSWD: /usr/local/sbin/sernuvio-discover ""' "$A"
hat "sudo-rs: Aufträge gehen durch" 'env_keep += "SERNUVIO_VPN"' "$A"
hat "sudo-rs: Regel gilt" "ANGENOMMEN" "$A"
printf '#!/bin/sh\nexit 1\n' > "$T/bin/visudo"
hat_nicht "ungültige Regel wird nicht eingespielt" "ANGENOMMEN" "$(PATH="$T/bin:$PATH" bash "$T/sudo.sh")"
rm "$T/bin/visudo"
if command -v visudo >/dev/null; then
    A="$(PATH="$T/bin:$PATH" bash "$T/sudo.sh")"
    hat "echtes sudo: Zeile bleibt" "Defaults:sernuvio !requiretty" "$A"
fi

[ "$FEHLER" -eq 0 ] && echo "Installer: alles in Ordnung"
exit "$FEHLER"
