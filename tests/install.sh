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

# Datenbankserver: mariadbd allein (Paket -core) ist noch kein Server, und der Zugang entsteht von selbst
D="$T/db"; mkdir -p "$D/bin" "$D/etc"
cat > "$D/bin/systemctl" <<'S'
#!/bin/sh
case "$1 $2" in "cat mariadb.service") [ -e "$D/dienst" ] ;; "enable --now") [ -e "$D/kaputt" ] || touch "$D/laeuft" ;; *) exit 1 ;; esac
S
cat > "$D/bin/mysql" <<'S'
#!/bin/sh
[ -e "$D/laeuft" ] || exit 1
case "$*" in *"SELECT COUNT"*) cat "$D/konten" ;; *"SELECT 1"*) echo 1 ;; *DROP*) echo "$*" >> "$D/sql" ;; *) cat >> "$D/sql" ;; esac
S
printf '#!/bin/sh\nexit 1\n' > "$D/bin/pgrep"
printf '#!/bin/sh\nexit 0\n' | tee "$D/bin/mariadbd" "$D/bin/chown" > /dev/null
printf '#!/bin/sh\nshift 2; exec /bin/mv -f "$@"\n' > "$D/bin/mv"
chmod 0755 "$D/bin/"*
{
    echo 'set -euo pipefail; F_GRUEN=""; F_GELB=""; F_ROT=""; F_AUS=""; JA=1; OHNE_MYSQL=0; DB_PAUSE=0; PANELGRUPPE=x; PHPBIN=php'
    echo 'MYSQL_LOKAL="${LOKAL:-1}"; MYSQL_VORGABE_USER="${EXTERN:-}"; MYSQL_VORGABE_HOST=db.example.de; MYSQL_VORGABE_PORT=3306; MYSQL_VORGABE_PASSWORT=neu'
    teil '^ok()' '^# --- Schalter'
    echo ". '$PROJEKT/deploy/database-local.sh'"
    teil '^mysql_einrichten() ' '^)$'
    teil '^mysql_lokal()' '^}'
    teil '^mysql_speichern() ' '^)$'
    # Gilt, sobald der Server läuft und der Zugang nicht als ungültig markiert ist
    echo 'mysql_pruefen() { [ -e "$D/laeuft" ] && [ -e "$1" ] && ! grep -q alt "$1" && [ ! -e "$D/abgelehnt" ]; }'
    echo 'db_vorhanden && echo VORHANDEN || echo FEHLT'
    echo 'if mysql_einrichten; then echo GUT; else echo SCHLECHT; fi'
} | sed "s#/etc/sernuvio#$D/etc#g" > "$D/lauf.sh"
db() { rm -f "$D/sql"; env D="$D" PATH="$D/bin:$PATH" "$@" bash "$D/lauf.sh" 2>&1; }
echo 0 > "$D/konten"; J="$D/etc/mysql.json"

A="$(db)"
hat "nur mariadbd ohne Dienst zählt nicht als Server" "FEHLT" "$A"
hat "fehlender Server wird genannt" "Paket: mariadb-server" "$A"
touch "$D/dienst"
A="$(db)"
hat "Zugang entsteht von selbst" "GUT" "$A"
hat "Zugang ist gespeichert" '"host":"127.0.0.1","port":3306,"user":"sernuvio"' "$(cat "$J" 2>&1)"
hat "Konto darf Datenbanken anlegen" "TO 'sernuvio'@'127.0.0.1' WITH GRANT OPTION" "$(cat "$D/sql")"
hat_nicht "Passwort nicht in der Ausgabe" "$(php -r 'echo json_decode(file_get_contents($argv[1]))->password;' "$J")" "$A"
hat "zweiter Lauf ändert nichts" "bereits eingerichtet" "$(db)"
rm "$D/laeuft"
A="$(db)"
hat "stehender Server wird gestartet" "der hinterlegte Zugang gilt" "$A"
[ ! -e "$D/sql" ] || hat "ohne neues Konto" "nichts" "$(cat "$D/sql")"
rm "$J"; echo 2 > "$D/konten"
A="$(db)"
hat "fremdes Konto sernuvio bleibt" '"user":"sernuvio_' "$(cat "$J" 2>&1)"
hat_nicht "und wird nicht verändert" "'sernuvio'@" "$(cat "$D/sql")"
echo '{"host":"127.0.0.1","port":3306,"user":"sernuvio","password":"alt"}' > "$J"
A="$(db)"
hat "ungültiger lokaler Zugang wird ersetzt" "GUT" "$A"
hat "der alte bleibt daneben" "alt" "$(cat "$J.vorher" 2>&1)"
echo '{"host":"db.example.de","port":3306,"user":"x","password":"alt"}' > "$J"
A="$(db)"
hat "Zugang zu anderem Server bleibt" "SCHLECHT" "$A"
hat "unverändert" "db.example.de" "$(cat "$J")"
hat "neue Eingabe ersetzt ihn" '"user":"neuer"' "$(db EXTERN=neuer LOKAL=0 >/dev/null; cat "$J")"
rm "$J"; touch "$D/abgelehnt"
A="$(db)"
hat "gescheiterte Anlage wird gemeldet" "SCHLECHT" "$A"
hat "und hinterlässt kein Konto" "DROP USER" "$(cat "$D/sql")"
rm "$D/abgelehnt" "$D/laeuft"; touch "$D/kaputt"
hat "Server startet nicht: klare Meldung" "systemctl status mariadb" "$(db)"

[ "$FEHLER" -eq 0 ] && echo "Installer: alles in Ordnung"
exit "$FEHLER"
