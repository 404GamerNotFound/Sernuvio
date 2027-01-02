#!/usr/bin/env bash
# Zwei frische Server mit eigenem systemd, echtem WireGuard und dem echten Installer: aufnehmen, Webseite dort anlegen, stören, reparieren, entfernen.
# Läuft auf dem Rechner mit Docker und startet beide Server selbst (Image debian-server aus .github/workflows/real.yml):
#   SERNUVIO_REAL_TEST=wegwerfserver bash tests/real-cluster.sh
set -u
[ "${SERNUVIO_REAL_TEST:-}" = wegwerfserver ] || { echo "Nur auf einem Wegwerfserver, siehe Kopf der Datei."; exit 1; }
hier="$(cd "$(dirname "$0")/.." && pwd)"; cd "$hier" || exit 1
gut=0; schlecht=0
ok() { gut=$((gut+1)); echo "ok      $1"; }
nein() { schlecht=$((schlecht+1)); echo "FEHLER  $1"; [ -z "${2:-}" ] || printf '%s\n' "$2" | tail -n 40 | sed 's/^/        /'; }
hat() { case "$3" in *"$2"*) ok "$1" ;; *) nein "$1" "fehlt: $2
in: $(sed 's/<[^>]*>//g' <<<"$3" | grep -v '^ *$' | head -n 30)" ;; esac; }
fehlt() { case "$3" in *"$2"*) nein "$1" "darf nicht vorkommen: $2" ;; *) ok "$1" ;; esac; }
warte() { local i; for ((i = 0; i < $1; i++)); do eval "$2" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
in_() { local s="$1"; shift; docker exec -e SERNUVIO_LANG=de "$s" bash -c "$*" 2>&1; }

docker network create verbund >/dev/null
for s in haupt zweit browser; do
    docker run -d --name $s --network verbund --hostname $s --privileged --cgroupns=private --tmpfs /run --tmpfs /tmp:exec -v "$hier:/quelle:ro" debian-server >/dev/null
done
sleep 5
adr() { docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$1"; }
h="$(adr haupt)"; z="$(adr zweit)"; p=/opt/sernuvio; kw="$(openssl rand -hex 12)"
for s in haupt zweit; do in_ $s "systemctl is-system-running --wait; mkdir -p $p && cp -a /quelle/. $p/ && chown -R root:root $p" >/dev/null; done
# Der neue Server soll ein eigenes VPN behalten
in_ zweit 'apt-get install -y -q wireguard-tools >/dev/null; umask 077; mkdir -p /etc/wireguard; printf "[Interface]\nPrivateKey = %s\nAddress = 10.99.0.1/24\n" "$(wg genkey)" > /etc/wireguard/wg0.conf; systemctl enable --now wg-quick@wg0' | tail -n 3
fremd="$(in_ zweit 'sha256sum /etc/wireguard/wg0.conf')"

echo "== Hauptserver einrichten"
docker exec -e SERNUVIO_SETUP_ADMIN_PASSWORD="$kw" haupt bash -c "cd $p && bash ./install.sh --yes --webserver=nginx --server-name=haupt.sernuvio.test --mysql-local --admin-email=admin@sernuvio.test --admin-name=Test --without-dns --without-mail --without-webmail --without-analytics --without-usage-report" > /tmp/haupt.log 2>&1 \
    && ok "install.sh auf dem Hauptserver" || { nein "install.sh auf dem Hauptserver" "$(cat /tmp/haupt.log)"; exit 1; }

# Aufgerufen wird das Panel von einem dritten Rechner im selben Netz, also durch die Firewall hindurch
curl() { docker exec browser curl "$@"; }
k=/root/cookies; url="https://$h:8443"
seite() { curl -ks --connect-timeout 10 --max-time 60 -b "$k" -c "$k" "$url$1"; }
form() { # Seite mit dem Formular, Ziel, Felder …
    local csrf a f; csrf="$(seite "$1" | grep -o 'name="_token" value="[^"]*"' | head -n 1 | cut -d'"' -f4)"; local ziel="$2"; shift 2
    a=(--data-urlencode "_token=$csrf"); for f in "$@"; do a+=(--data-urlencode "$f"); done
    curl -ks --connect-timeout 10 --max-time 300 -L -b "$k" -c "$k" "${a[@]}" "$url$ziel"
}
meldung() { sed -n 's/.*class="alert[^>]*>//p' <<<"$1" | sed 's/<[^>]*>//g'; }
form /login /login email=admin@sernuvio.test "password=$kw" >/dev/null
a="$(seite /)"; case "$a" in *'href="/servers"'*) ok "Angemeldet" ;; *)
    nein "Angemeldet" "$(meldung "$a")"
    curl -ksv --max-time 10 "$url/login" 2>&1 | grep '^[*<]' | head -n 30
    in_ haupt 'ufw status verbose; iptables -vnL | grep -v " 0     0 \|^$" | head -n 60; curl -ks --max-time 10 -o /dev/null -w "von innen %{http_code}\n" https://127.0.0.1:8443/login; journalctl -k -n 10 --no-pager'
    grep -i 'firewall\|open:\|ufw' /tmp/haupt.log; exit 1 ;; esac

echo "== Code anlegen"
a="$(form /servers/add /servers/add "name=Zweiter" "endpoint=$h")"
code="$(grep -o -- '--join=[A-Za-z0-9_-]*' <<<"$a" | head -n 1 | cut -d= -f2)"
[ -n "$code" ] && ok "Befehl mit Code" || { nein "kein Code" "$(meldung "$a"; docker exec haupt journalctl -n 30 --no-pager)"; exit 1; }
hat "der Code nennt Adresse und Port" "$url" "$(php -r 'echo json_decode(base64_decode(strtr($argv[1], "-_", "+/")), true)["u"];' "$code")"
hat "privates Netz auf dem Hauptserver" '10.213.78.1' "$(in_ haupt 'ip -4 addr show wg-sernuvio')"
[ "$(in_ haupt 'ufw status' | grep -c '51872/udp')" -gt 0 ] && ok "Firewall lässt das VPN herein" || nein "Firewall" "$(in_ haupt 'ufw status verbose')"

echo "== Neuer Server: installieren und aufnehmen in einem Schritt"
docker exec -e SERNUVIO_LANG=de zweit bash -c "cd $p && bash ./install.sh --webserver=nginx --join=$code" > /tmp/zweit.log 2>&1 < /dev/null & lauf=$!
warte 1200 'seite /servers/add | grep -q "/confirm\"" || ! kill -0 $lauf'
s="$(seite /servers/add)"; j="$(grep -o '/servers/add/[a-f0-9]*/confirm' <<<"$s" | head -n 1)"
[ -n "$j" ] && ok "hat sich gemeldet" || { nein "hat sich nicht gemeldet" "$(cat /tmp/zweit.log)"; exit 1; }
worte="$(grep -oE '[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}' /tmp/zweit.log | head -n 1)"
[ -n "$worte" ] && hat "auf beiden Seiten derselbe Code" "$worte" "$s" || nein "kein Vergleichscode im Terminal" "$(tail -n 20 /tmp/zweit.log)"
hat "falsches Kennwort nimmt nichts auf" 'alert-danger' "$(form /servers/add "$j" "public_ip=$z" current_password=falsch)"
fehlt "vor der Bestätigung kein Platz im VPN" '[Peer]' "$(in_ haupt 'cat /etc/wireguard/wg-sernuvio.conf')"
a="$(form /servers/add "$j" "public_ip=$z" "current_password=$kw")"; fehlt "bestätigt" 'alert-danger' "$a"
wait $lauf && ok "Aufnahme auf dem neuen Server fertig" || nein "Aufnahme" "$(tail -n 40 /tmp/zweit.log; meldung "$(seite /servers/add)"; in_ zweit 'wg show; ufw status; systemctl --failed --no-pager'; in_ haupt 'wg show')"
echo "::group::Protokoll des neuen Servers"; cat /tmp/zweit.log; echo "::endgroup::"
nr="$(seite /servers | grep -o '/servers/[0-9]*/connection' | head -n 1 | cut -d/ -f3)"; [ -n "$nr" ] || { nein "steht nicht in der Serverliste"; exit 1; }
geprueft() { seite "/servers/$nr/connection"; }
alles_gut() { ! geprueft | grep -q 'text-danger-emphasis flex-shrink-0\|sernuvio-cluster --repair'; }
v="$(geprueft)"; alles_gut && ok "alle vier Schritte der Prüfung" || nein "Verbindung" "$(sed 's/<[^>]*>//g' <<<"$v" | grep -v '^ *$' | tail -n 50)"
[ "$fremd" = "$(in_ zweit 'sha256sum /etc/wireguard/wg0.conf')" ] && hat "eigenes VPN läuft unverändert" wg0 "$(in_ zweit 'wg show interfaces')" || nein "eigenes VPN verändert"
hat "am neuen Server meldet sich niemand mehr direkt an" "$url" "$(in_ zweit 'curl -ksL https://127.0.0.1:8443/login')"
in_ haupt 'test "$(stat -c %a /etc/wireguard/wg-sernuvio.key)" = 600' && ok "Schlüssel nur für root" || nein "Rechte des Schlüssels"

echo "== Webseite auf dem neuen Server"
form /users /users name=Kunde email=kunde@sernuvio.test "password=Kunde-$kw" "password_confirm=Kunde-$kw" "password_confirmation=Kunde-$kw" role=user >/dev/null
u="$(docker exec haupt runuser -u sernuvio -- php -r '$d=new PDO("sqlite:/opt/sernuvio/storage/sernuvio.sqlite"); echo $d->query("SELECT id FROM users WHERE email=\"kunde@sernuvio.test\"")->fetchColumn();')"
a="$(form "/users/$u" "/users/$u/hosting-server" "hosting_server_id=$nr")"; fehlt "Kunde zugewiesen" alert-danger "$a"
plan="$(docker exec haupt runuser -u sernuvio -- php -r '$d=new PDO("sqlite:/opt/sernuvio/storage/sernuvio.sqlite"); echo $d->query("SELECT MIN(id) FROM plans")->fetchColumn();')"
form "/users/$u" "/users/$u/plan" "plan_id=$plan" >/dev/null
a="$(form /websites /websites name=Fern domain=fern.test "owner_id=$u" starter=empty isolation=1)"
warte 30 "curl -s --resolve fern.test:80:$z http://fern.test/ | grep -q fern.test" && ok "Webseite läuft auf dem neuen Server" || nein "Webseite" "$(meldung "$a"; in_ zweit 'ls -la /etc/nginx/sites-enabled; journalctl -n 30 --no-pager')"
hat "Entfernen gesperrt, solange er benutzt wird" '1 Webseiten' "$(geprueft)"

echo "== Stören und reparieren"
in_ haupt 'systemctl stop wg-quick@wg-sernuvio'
hat "Ausfall wird erkannt" 'sernuvio-cluster --repair' "$(geprueft)"
form "/servers/$nr/connection" "/servers/$nr/connection" action=repair >/dev/null
# Der andere Server bemerkt erst nach gut zwei Minuten, dass seine alte Verbindung nicht mehr gilt
warte 200 alles_gut && ok "Reparieren im Panel" || nein "Reparieren im Panel" "$(in_ haupt 'wg show; journalctl -u wg-quick@wg-sernuvio -n 20 --no-pager')"
# Der Hauptserver ist umgezogen: Die alte Adresse führt ins Leere
in_ zweit 'sernuvio-cluster --repair=192.0.2.99' >/dev/null
v="$(in_ zweit "sernuvio-cluster --repair=$h")"
warte 60 alles_gut && ok "neue Adresse des Hauptservers" || nein "neue Adresse" "$v"
in_ zweit 'systemctl reboot' >/dev/null; sleep 5; docker start zweit >/dev/null 2>&1
warte 120 alles_gut && ok "übersteht einen Neustart" || nein "nach dem Neustart" "$(in_ zweit 'systemctl --failed --no-pager; wg show')"

echo "== Entfernen"
site="$(docker exec haupt runuser -u sernuvio -- php -r '$d=new PDO("sqlite:/opt/sernuvio/storage/sernuvio.sqlite"); echo $d->query("SELECT id FROM websites WHERE domain=\"fern.test\"")->fetchColumn();')"
a="$(form "/websites/$site" "/websites/$site/delete" confirm=fern.test)"
form "/users/$u" "/users/$u/hosting-server" hosting_server_id=0 >/dev/null
hat "falscher Name entfernt nichts" alert-danger "$(form "/servers/$nr/connection" "/servers/$nr/remove" confirm=x "current_password=$kw")"
b="$(form "/servers/$nr/connection" "/servers/$nr/remove" confirm=Zweiter "current_password=$kw")"
hat "entfernt" 'gehört nicht mehr zum Verbund' "$b"; [ -n "$(grep 'gehört nicht mehr' <<<"$b")" ] || meldung "$a"
fehlt "Hauptserver hat ihn aus dem VPN genommen" '[Peer]' "$(in_ haupt 'cat /etc/wireguard/wg-sernuvio.conf')"
warte 30 "! docker exec zweit ip link show wg-sernuvio" && ok "VPN auf dem anderen Server weg" || nein "VPN noch da" "$(in_ zweit 'wg show; journalctl -n 20 --no-pager')"
# Das Netz geht als Erstes, die Dateien ein paar Sekunden später
warte 60 "! docker exec zweit ls /etc/sernuvio | grep -q cluster"
fehlt "keine Reste der Anmeldung" cluster "$(in_ zweit 'ls /etc/sernuvio')"
fehlt "keine Reste in der Firewall" sernuvio-cluster "$(in_ zweit 'ufw status numbered')"
hat "sein eigenes Panel ist wieder da" 'name="password"' "$(in_ zweit 'curl -ksL https://127.0.0.1:8443/login')"
hat "eigenes VPN bis zuletzt da" wg0 "$(in_ zweit 'wg show interfaces')"

echo; echo "$gut in Ordnung, $schlecht Fehler"
[ $schlecht = 0 ]
