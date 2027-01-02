#!/usr/bin/env bash
#
# Einzelne Teile von install.sh mit nachgebauten Befehlen prüfen. Ändert nichts am System.
#
#   bash tests/install.sh
#
set -uo pipefail
. "$(cd "$(dirname "$0")/.." && pwd)"/deploy/lang.sh; sprache_waehlen de; export SV_LANG; export -f txt   # geprüft werden die deutschen Meldungen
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

# Lauscht das Panel gerade nicht (nginx startet neu), muss sein Port trotzdem offen sein
mkdir "$T/web"; printf 'server {\n    listen 8443 ssl;\n    listen [::]:8443 ssl;\n}\n' > "$T/web/sernuvio.conf"
fw() { bash -c 'PM=apt; MIT_GAMENODE=0; HD_SSH_VPN_MARKE=/gibtesnicht; . "$1/deploy/hardening.sh" 2>/dev/null; HD_WEB_KONF="$2"; PANEL_PORT="$3"
    ss() { echo "LISTEN 0 1 0.0.0.0:80 0.0.0.0:*"; }; systemctl() { return 1; }; sshd() { echo "port 22"; }; install() { :; }; wireguard_ports() { :; }; hinweis() { :; }; hd_firewall_ufw() { echo "Ports: $1"; }; hd_firewall' _ "$PROJEKT" "$T/web" "$1" 2>&1; }
hat 'Firewall: Port der Oberfläche, auch wenn er gerade nicht lauscht' '8443/tcp' "$(fw 8443)"
hat 'Firewall: Apache' '8444/tcp' "$(echo 'Listen 8444' > "$T/web/a.conf"; fw 8444)"
hat_nicht 'Firewall: kein Port, den niemand benutzt' '844/tcp' "$(fw 844)"

# Der vHost gibt PHP den Namen mit Port, auch ein bestehender
printf 'server {\n    location ~ x {\n        include fastcgi_params;\n        fastcgi_read_timeout 120;\n    }\n}\n' > "$T/web/h.conf"
( . "$PROJEKT/deploy/panel-ipv6.sh"; panel_http_host "$T/web/h.conf"; panel_http_host "$T/web/h.conf" && echo zweimal >> "$T/web/h.conf" )
hat 'vHost: Name mit Port nachgetragen' '        fastcgi_param HTTP_HOST $http_host;' "$(cat "$T/web/h.conf")"
hat_nicht 'vHost: nur einmal' zweimal "$(cat "$T/web/h.conf")"
hat 'vHost: neue Server' 'fastcgi_param HTTP_HOST \$http_host;' "$(cat "$PROJEKT/install.sh")"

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
    printf 'PROJEKT=%q\n' "$PROJEKT"; echo 'FEHLENDE_PAKETE=(mariadb-server)'
    teil '^if \[ "${#FEHLENDE_PAKETE' '^fi$'
    echo 'echo WEITER; [ -z "${STURZ:-}" ] || { false; }; echo ENDE'
} > "$T/lauf.sh"
lauf() { env PATH="$T/bin:$PATH" "$@" bash "$T/lauf.sh" 2>&1; }

# Zwei Sprachen: Englisch ohne Angabe, Deutsch auf Wunsch
hilfe() { env -u SERNUVIO_LANG -u SV_LANG bash "$PROJEKT/install.sh" --help "$@" 2>&1; }
hat "ohne Angabe englisch" "do not ask any questions" "$(hilfe)"
hat "--lang=de" "keine Rückfragen stellen" "$(hilfe --lang=de)"
hat "Hilfe nennt in beiden Sprachen dieselben Schalter" "$(hilfe | grep -oE '^  --[a-z-]+' | sort)" "$(hilfe --lang=de | grep -oE '^  --[a-z-]+' | sort)"
hat "unbekannte Sprache wird abgelehnt" "please use en or de" "$(env -u SERNUVIO_LANG bash "$PROJEKT/install.sh" --lang=xx 2>&1 || true)"
EINSPRACHIG="$(cd "$PROJEKT" && php -r 'foreach (array_slice($argv, 1) as $f) foreach (file($f) as $n => $z)
    if (preg_match("/(?:^|[ ;{(&|])(?:ok|hinweis|fehler|abbruch|schritt|frage_ja|hd_frage|fail) \"[^\"]*[äöüßÄÖÜ]/u", $z)) echo $f, ":", $n + 1, " ";' install.sh deploy/*.sh)"
hat "jede Meldung beginnt mit Englisch" "x${EINSPRACHIG}x" "xx"

hat "install.sh ist ausführbar (sonst: Befehl nicht gefunden)" "ja" "$([ -x "$PROJEKT/install.sh" ] && echo ja)"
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

# WireGuard lauscht über UDP. Fehlt der Port in der Firewall, reißt der Verbund nach einem Neustart ab
W="$T/wg"; mkdir -p "$W/bin" "$W/conf" "$W/etc"; touch "$W/etc/sync.key"
printf '#!/bin/sh\nprintf "wg0\\t51820\\nwg-admin\\t51871\\nwg1\\t40000\\nwg2\\t51999\\nwg3\\toff\\n"\n' > "$W/bin/wg"
cat > "$W/bin/ufw" <<'S'
#!/bin/sh
case "$*" in "show added") echo "ufw allow from 10.1.1.1 to any port 51999 proto udp"; cat "$W/regeln" 2>/dev/null ;; status) echo "Status: ${UFW:-active}" ;; allow*) echo "ufw $*" >> "$W/regeln" ;; esac
S
printf '#!/bin/sh\nexit 1\n' > "$W/bin/firewall-cmd"; chmod 0755 "$W/bin/"*
echo 'ListenPort = 51820' > "$W/conf/wg0.conf"; echo '[Interface]' > "$W/conf/wg1.conf"
wgl() { env W="$W" WIREGUARD_ORDNER="$W/conf" SERNUVIO_ORDNER="$W/etc" PATH="$W/bin:$PATH" "$@" bash -c "set -euo pipefail; . '$PROJEKT/deploy/wireguard-port.sh'; $BEFEHL" 2>&1; }
BEFEHL=wireguard_ports; A="$(wgl)"
[ "$A" = "51820/udp" ] || hat "nur der feste, noch geschlossene Port" "genau 51820/udp" "$A"
hat "Port des privaten Netzes" "51820/udp" "$A"
BEFEHL=wireguard_nachziehen
hat_nicht "abgeschaltete Firewall bleibt unberührt" "freigegeben" "$(wgl UFW=inactive)"
hat "Update gibt ihn frei" "Firewall: 51820/udp" "$(wgl)"
hat "Regel steht" "ufw allow 51820/udp" "$(cat "$W/regeln")"
hat_nicht "zweites Update ändert nichts" "freigegeben" "$(wgl)"
rm "$W/etc/sync.key" "$W/regeln"
hat_nicht "ohne Verbund keine Freigabe" "freigegeben" "$(wgl)"

# Zertifikat der Oberfläche: erneuern darf den Schlüssel nicht wechseln, daran erkennt der Hauptserver den Knoten
C="$T/cert"; mkdir -p "$C/bin" "$C/panel"
printf '#!/bin/sh\necho 0\n' > "$C/bin/id"
printf '#!/bin/sh\nexit 0\n' | tee "$C/bin/install" "$C/bin/chown" "$C/bin/logger" > /dev/null
printf '#!/bin/sh\nexit 1\n' > "$C/bin/hostname"; chmod 0755 "$C/bin/"*
sed "s#/etc/sernuvio/panel#$C/panel#g" "$PROJEKT/deploy/sernuvio-panel-cert" > "$C/lauf.sh"
zert() { PATH="$C/bin:$PATH" bash "$C/lauf.sh" "$@" 2>&1; }
pin() { openssl x509 -in "$C/panel/cert.pem" -noout -pubkey | openssl dgst -sha256; }
hat "Zertifikat entsteht" "neu erzeugt (fehlte)" "$(zert --host knoten.test)"
P="$(pin)"; S="$(openssl x509 -in "$C/panel/cert.pem" -noout -serial)"
openssl req -x509 -new -key "$C/panel/key.pem" -days 3 -subj /CN=knoten.test -out "$C/panel/cert.pem" 2>/dev/null
hat "ablaufendes Zertifikat wird erneuert" "läuft in 30 Tagen ab" "$(zert)"
hat_nicht "es ist ein neues" "$S" "$(openssl x509 -in "$C/panel/cert.pem" -noout -serial)"
hat "mit demselben Schlüssel" "$P" "$(pin)"
hat "für Server ausgestellt" "TLS Web Server Authentication" "$(openssl x509 -in "$C/panel/cert.pem" -noout -text)"
hat "Schlüssel passt dazu" "OK" "$(openssl x509 -in "$C/panel/cert.pem" -noout -checkend 2592000 && cmp <(openssl pkey -in "$C/panel/key.pem" -pubout) <(openssl x509 -in "$C/panel/cert.pem" -noout -pubkey) && echo OK)"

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

# Hinter einem Router: Erreicht der Server den eigenen Namen nicht, kommt er nach /etc/hosts
printf '#!/bin/sh\ncase "$*" in *--resolve*) exit 0 ;; esac\n[ -e "%s/erreichbar" ]\n' "$T" > "$T/bin/curl"; chmod 0755 "$T/bin/curl"
{ echo 'set -euo pipefail; ok() { :; }'; sed -n '/^gc_hosts()/,/^}/p' "$PROJEKT/deploy/game-connect.sh"; echo 'gc_hosts "$@"'; } > "$T/hosts.sh"
gc() { PATH="$T/bin:$PATH" GC_HOSTS="$T/hosts" bash "$T/hosts.sh" "$@"; cat "$T/hosts"; }
echo '127.0.0.1 localhost' > "$T/hosts"; touch "$T/erreichbar"
hat_nicht "erreichbarer Name bleibt draußen" spiele "$(gc spiele.example.de wings.example.de)"
rm "$T/erreichbar"; hat "sonst kommt er dazu" spiele.example.de "$(gc spiele.example.de '')"
touch "$T/erreichbar"; A="$(gc spiele.example.de wings.example.de)"; hat "Spielhost später auch" wings.example.de "$A"
hat "nichts doppelt" 1 "$(gc spiele.example.de wings.example.de | grep -c spiele.example)"


echo 'Spieleserver: vorhandenes Redis-Kennwort'
mkdir -p "$T/r/bin" "$T/r/etc" "$T/r/gp/bootstrap/cache"
# Redis mit Kennwort: ohne REDISCLI_AUTH kommt NOAUTH, CONFIG SET setzt es
cat > "$T/r/bin/redis-cli" <<'S'
#!/usr/bin/env bash
soll="$(cat "$T/r/soll" 2>/dev/null)"
if [ "${REDISCLI_AUTH:-}" != "$soll" ]; then echo 'NOAUTH Authentication required.'; exit 0; fi
case "$*" in *'CONFIG SET requirepass'*) printf '%s' "${@: -1}" > "$T/r/soll"; echo OK ;; *ping*) echo PONG ;; esac
S
printf '#!/bin/sh\nexit 0\n' | tee "$T/r/bin/redis-server" "$T/r/bin/chown" "$T/r/bin/runuser" "$T/r/bin/php" > /dev/null
printf '#!/bin/sh\necho "$*" >> "%s/r/dienste"\ncase "$*" in *pteroq*) exit 1 ;; esac\n' "$T" > "$T/r/bin/systemctl"
# chmod --reference und install -o root gibt es auf dem Mac beziehungsweise ohne root nicht
printf '#!/bin/sh\ncase "$1" in --reference*) exit 0 ;; esac\nexec /bin/chmod "$@"\n' > "$T/r/bin/chmod"
printf '#!/bin/sh\nexit 0\n' > "$T/r/bin/install"
/bin/chmod 0755 "$T/r/bin/"*
mkdir "$T/r/projekt" "$T/r/projekt/deploy"
sed "s#/etc/sernuvio#$T/r/etc#g; s#/etc/rspamd#$T/r/etc/rspamd#g; s#/etc/redis/redis.conf#$T/r/etc/redis.conf#; s#/var/www/pterodactyl#$T/r/gp#" \
    "$PROJEKT/deploy/redis-secure.sh" > "$T/r/projekt/deploy/redis-secure.sh"
redis_lauf() { # requirepass in der Datei, wirkliches Kennwort
    printf 'port 6379\n%s\n' "$1" > "$T/r/etc/redis.conf"; printf '%s' "$2" > "$T/r/soll"; rm -f "$T/r/etc/redis.pass"
    printf 'APP_KEY=x\nREDIS_PASSWORD=null\n' > "$T/r/gp/.env"
    AUS="$(T="$T" PATH="$T/r/bin:$PATH" PROJEKT="$T/r/projekt" bash -c '
        set -euo pipefail
        ok() { echo "ok $(txt "$@")"; }; hinweis() { echo "hinweis $(txt "$@")"; }; fehler() { echo "fehler $(txt "$@")"; }; schritt() { :; }; abbruch() { echo "abbruch $(txt "$@")"; exit 1; }
        '"$(sed -n '/^gp_redis() {/,/^}/p' "$PROJEKT/deploy/game-panel.sh")"'
        gp_redis; echo weiter' 2>&1)"
    ENVDATEI="$(cat "$T/r/gp/.env")"
}
K=0123456789abcdef0123456789abcdef
redis_lauf "requirepass $K" "$K"
hat 'steht vor dem ersten artisan in der .env' "REDIS_PASSWORD=$K" "$ENVDATEI"; hat 'Einrichtung geht weiter' weiter "$AUS"
hat_nicht 'kein Neustart eines Dienstes, den es noch nicht gibt' 'pteroq läuft' "$AUS"; hat_nicht 'Kennwort nicht im Protokoll' "$K" "$AUS"
redis_lauf '' ''
hat 'ohne Kennwort wird eines gesetzt' "REDIS_PASSWORD=$(cat "$T/r/soll")" "$ENVDATEI"; hat_nicht 'nicht leer' 'REDIS_PASSWORD=null' "$ENVDATEI"
redis_lauf '' 'unbekannt-und-anders'
hat 'unbekanntes Kennwort: klare Meldung' 'abbruch Redis verlangt ein Kennwort' "$AUS"; hat_nicht 'und kein Weitermachen' weiter "$AUS"
hat 'Redis kommt vor der Einrichtung' "gp_redis gp_panel_einrichten" "$(sed -n '/^gp_installieren/,/^}/p' "$PROJEKT/deploy/game-panel.sh" | tr -s ' \n' ' ')"


echo 'Spieleserver: Schlüssel für die Verbindung'
mkdir -p "$T/pt/vendor" "$T/pt/bootstrap"
# Von Pterodactyl nur, was deploy/pterodactyl-connect.php für die Schlüssel braucht, mit denselben Rückgaben
cat > "$T/pt/vendor/autoload.php" <<'P'
<?php
namespace Illuminate\Contracts\Console { interface Kernel {} }
namespace Pterodactyl\Services\Acl\Api { class AdminAcl { const READ = 1, WRITE = 2, RESOURCE_SERVERS = 'servers', RESOURCE_NODES = 'nodes', RESOURCE_ALLOCATIONS = 'allocations',
    RESOURCE_LOCATIONS = 'locations', RESOURCE_NESTS = 'nests', RESOURCE_EGGS = 'eggs', RESOURCE_USERS = 'users'; } }
namespace Pterodactyl\Models {
    class Abfrage { public function __construct(private mixed $wert) {} public function where(...$x) { return $this; } public function delete() {} public function first() { return $this->wert; } public function firstOrFail() { return $this->wert; } }
    class Modell { public static function query() { return new Abfrage(new static()); } }
    class Location extends Modell { public int $id = 3; }
    class Node extends Modell {}
    class ApiKey extends Modell { const TYPE_APPLICATION = 2; public string $identifier = 'ptla_ABCDEFGHIJK'; public string $token = 'geheim'; }
    class User extends Modell { public int $id = 1; public function createToken($memo, $ips) {
        $k = new ApiKey(); $k->identifier = 'ptlc_ABCDEFGHIJK';
        return new class($k, str_repeat('x', 32)) { public function __construct(public ApiKey $accessToken, public string $plainTextToken) {} };
    } }
}
namespace Pterodactyl\Services\Api { class KeyCreationService { public function setKeyType($t) { return $this; } public function handle($d, $r) { return new \Pterodactyl\Models\ApiKey(); } } }
namespace { function decrypt($x) { return str_repeat('y', 32); } }
P
echo '<?php return new class { public function make($k) { return interface_exists($k) ? new class { public function bootstrap() {} } : new $k(); } };' > "$T/pt/bootstrap/app.php"
SCHLUESSEL="$(cd "$T/pt" && php -- keys chef@example.test < "$PROJEKT/deploy/pterodactyl-connect.php" 2>&1)"
hat 'Client-Schlüssel samt Kennung' '"client_api_key":"ptlc_ABCDEFGHIJKxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"' "$SCHLUESSEL"
hat 'Anwendungsschlüssel samt Kennung' '"api_key":"ptla_ABCDEFGHIJKyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyyy"' "$SCHLUESSEL"
MUSTER="$(sed -nE "s/.*preg_match\('(\/\^ptlc_[^']*)'.*/\1/p" "$PROJEKT/src/Core/GameOperations.php")"
hat 'das Panel nimmt ihn an' 1 "$(php -r 'echo preg_match($argv[1], json_decode($argv[2], true)["client_api_key"]);' "$MUSTER" "$SCHLUESSEL")"

# Doppelt laufendes nginx: 11 ist der alte Rest, 12 gehört systemd, 13 hat eine eigene Konfiguration, 14 ist ein Arbeiter
nginx_proc() { rm -rf "$T/proc"; for z in "$@"; do mkdir -p "$T/proc/${z%%=*}/ns"; printf '%s' "${z#*=}" > "$T/proc/${z%%=*}/cmdline"; ln -s 'pid:[1]' "$T/proc/${z%%=*}/ns/pid"; done
    mkdir -p "$T/proc/self/ns"; ln -s 'pid:[1]' "$T/proc/self/ns/pid"; }
HAUPT='nginx: master process /usr/sbin/nginx -g daemon on; master_process on;'
nginx_proc "11=$HAUPT" "12=$HAUPT" "13=nginx: master process /usr/sbin/nginx -c /opt/x.conf" '14=nginx: worker process'
nginx_lauf() { (export NGINX_PROC="$T/proc" NGINX_WARTEN=1; . "$PROJEKT/deploy/nginx-single.sh"
    systemctl() { echo "systemctl $*" >> "$T/ng"; [ "$1" = stop ] && rm -rf "$T/proc/12"; return 0; }; nginx() { return 0; }
    kill() { echo "kill $*" >> "$T/ng"; rm -rf "$T/proc/$2"; }; : > "$T/ng"; set -e; nginx_einer; tr '\n' ';' < "$T/ng"); }
hat 'doppeltes nginx wird aufgeräumt' 'stop nginx;kill -QUIT 11;systemctl start nginx;' "$(nginx_lauf)"
nginx_proc "12=$HAUPT" '14=nginx: worker process'
hat 'ein einzelnes nginx bleibt in Ruhe' '[]' "[$(nginx_lauf)]"

[ "$FEHLER" -eq 0 ] && echo "Installer: alles in Ordnung"
exit "$FEHLER"
