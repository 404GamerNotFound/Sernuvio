#!/usr/bin/env bash
#
# Web-Einrichtung (bin/web-setup.php) einmal durchklicken, mit einem nachgebauten
# install.sh. Ändert nichts am System; braucht php, curl und openssl.
#
#   bash tests/web-setup.sh
#
set -uo pipefail
PROJEKT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/sernuvio-websetup.XXXXXX")"
PORT=18444
U="https://localhost:$PORT"
FEHLER=0
PID=""
trap '[ -z "$PID" ] || kill "$PID" 2>/dev/null; rm -rf -- "$T"' EXIT

mkdir -p "$T/projekt" "$T/lauf"
chmod 0700 "$T/lauf"
cp -R "$PROJEKT/src" "$PROJEKT/templates" "$PROJEKT/lang" "$PROJEKT/public" "$PROJEKT/config" "$PROJEKT/bin" "$PROJEKT/resources" "$T/projekt/"
cat > "$T/projekt/install.sh" <<'E'
#!/usr/bin/env bash
printf '%s\n' "$@" > "$SERNUVIO_SETUP_DIR/args"
env > "$SERNUVIO_SETUP_DIR/env"
printf '==> Umgebung\n    ✓ Testlinux\n==> Spieleserver\n    ✗ Zertifikat für spiele fehlt\n'
printf 'E: Meldung auf der Fehlerausgabe\n' >&2
sleep 2
printf '==> Fertig, und diese Zeile ist länger als die Meldung davor\n'
exit 0
E
openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj "/CN=localhost" -keyout "$T/lauf/key.pem" -out "$T/lauf/cert.pem" 2>/dev/null
printf 'ABCD-EFGH-JKLM-NPQR' > "$T/lauf/code"

pruefe() { # Name, erwartet, tatsächlich
    if [ "$2" = "$3" ]; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: erwartet »%s«, war »%s«\n' "$1" "$2" "$3"; FEHLER=1; fi
}
hat() { # Name, Muster, Text
    if grep -qF -- "$2" <<<"$3"; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: »%s« fehlt\n' "$1" "$2"; FEHLER=1; fi
}
c() { curl -sk -m 15 --path-as-is -H 'Accept-Language: de' -b "$T/cookies" -c "$T/cookies" "$@"; }
status() { c -o /dev/null -w '%{http_code}' "$@"; }
schritt() { # Schritt, weitere Felder; gibt Ziel der Weiterleitung oder den Status zurück
    local name="$1"; shift
    c -o "$T/seite" -w '%{http_code} %{redirect_url}' -d "_token=$TOKEN" -d "step=$name" "$@" "$U/step"
}

chmod 0755 "$T/lauf"
php "$T/projekt/bin/web-setup.php" "$T/lauf" "$PORT" >/dev/null 2>&1
pruefe "offener Arbeitsordner abgelehnt" 1 $?
chmod 0700 "$T/lauf"
php -d display_errors=1 -d error_reporting=-1 "$T/projekt/bin/web-setup.php" "$T/lauf" "$PORT" > "$T/server.log" 2>&1 &
PID=$!
for _ in 1 2 3 4 5 6 7 8 9 10; do [ "$(status "$U/")" = 200 ] && break; sleep 0.3; done

pruefe "http führt zu https" "302 $U/" "$(curl -s -m 5 -o /dev/null -w '%{http_code} %{redirect_url}' "http://localhost:$PORT/")"
hat "ohne Code nur die Code-Abfrage" 'name="code"' "$(c "$U/?step=review")"
pruefe "Protokoll ohne Code gesperrt" 403 "$(status "$U/status")"
pruefe "Start ohne Code wirkungslos" 200 "$(status -d x=1 "$U/install")"
pruefe "falscher Code" 403 "$(status -d code=AAAA "$U/code")"
for pfad in /assets/../../config/app.php /assets/vendor/../../index.php /assets/x.php /state.json /code; do
    [ "$pfad" = /code ] || pruefe "nicht ausgeliefert: $pfad" 0 "$(c "$U$pfad" | grep -cE '<\?php|"answers"')"
done
pruefe "Stylesheet" 200 "$(status "$U/assets/app.css")"
hat "Sicherheitsköpfe" "frame-ancestors 'none'" "$(c -D - -o /dev/null "$U/")"

pruefe "richtiger Code, auch klein und ohne Striche" 303 "$(status -d code=abcdefghjklmnpqr "$U/code")"
SEITE="$(c "$U/?step=review")"
hat "kein Vorgreifen auf spätere Schritte" "Dieser Server" "$SEITE"
TOKEN="$(sed -nE 's/.*name="_token" value="([0-9a-f]+)".*/\1/p' <<<"$SEITE" | head -1)"
pruefe "falsches Formularmerkmal ändert nichts" "303 $U/" "$(TOKEN=falsch; schritt check)"
pruefe "Server" "303 $U/?step=account" "$(schritt check)"
pruefe "Konto mit Fehlern" "422 " "$(schritt account -d admin_name= -d admin_email=x -d admin_password=kurz)"
hat "Fehler am Feld" "mindestens 10 Zeichen" "$(cat "$T/seite")"
pruefe "Konto" "303 $U/?step=server" "$(schritt account --data-urlencode 'admin_name=Öl "Q" $(id)' -d admin_email=test@example.test -d admin_password=geheim-1234567 -d admin_password_repeat=geheim-1234567)"
pruefe "Passwort steht nicht in der Seite" 0 "$(c "$U/?step=account" | grep -c geheim-1234567)"
pruefe "Adresse" "303 $U/?step=services" "$(schritt server -d server_name=server1.example.test -d webserver=nginx -d panel_mode=port -d panel_port=18443)"
pruefe "Dienste" "303 $U/?step=games" "$(schritt services -d database=local -d mail=1 -d webmail=1 -d hardening=1 --data-urlencode 'ignore=203.0.113.7, 10.0.0.0/8')"
if [ -x /usr/bin/apt-get ]; then
    SPIELE=(-d game_panel=1 -d game_node=1 -d game_host=spiele.example.test -d node_host=wings.example.test -d game_email=test@example.test)
    pruefe "Spieleserver prüfen bleibt im Schritt" "200 " "$(schritt games -d check=1 "${SPIELE[@]}")"
    hat "Prüfung nennt den fehlenden Eintrag" "Für spiele.example.test gibt es noch keinen A-Eintrag" "$(cat "$T/seite")"
    pruefe "Weiter ohne Eintrag abgelehnt" "422 " "$(schritt games "${SPIELE[@]}")"
fi
pruefe "Spieleserver übersprungen" "303 $U/?step=review" "$(schritt games -d skip=1)"
hat "Übersicht" "server1.example.test" "$(c "$U/")"
pruefe "Start" 303 "$(status -d "_token=$TOKEN" "$U/install")"
pruefe "zweiter Klick" 303 "$(status -d "_token=$TOKEN" "$U/install")"
sleep 1
hat "Fortschritt" "data-setup-progress" "$(c "$U/")"
hat "Protokoll" '"done":false' "$(c "$U/status?from=0")"
pruefe "Beenden während des Laufs wirkungslos" 303 "$(status -d "_token=$TOKEN" "$U/finish")"
for _ in 1 2 3 4 5 6 7 8 9 10; do grep -q '"done":true' <<<"$(c "$U/status")" && break; sleep 0.5; done
SEITE="$(c "$U/")"
hat "Ergebnis nennt das Problem" "Zertifikat für spiele fehlt" "$SEITE"
hat "Fehlerausgabe bleibt im Protokoll" "E: Meldung auf der Fehlerausgabe" "$(cat "$T/lauf/install.log")"
hat "Ergebnis nennt die Adresse" ":18443/" "$SEITE"

pruefe "Schalter" "--lang=de --yes --webserver=nginx --admin-email=test@example.test --admin-name=Öl \"Q\" \$(id) --server-name=server1.example.test --panel-port=18443 --no-import-websites --mysql-local --without-dns --without-calendar --without-analytics --without-auto-updates --without-usage-report --without-disk-quota --hardening-ignore=203.0.113.7 10.0.0.0/8" "$(tr '\n' ' ' < "$T/lauf/args" | sed 's/ $//')"
pruefe "Passwort nur in der Umgebung" "1 0" "$(grep -c '^SERNUVIO_SETUP_ADMIN_PASSWORD=geheim-1234567$' "$T/lauf/env") $(grep -c geheim "$T/lauf/args")"
hat "Ende" "Port ist wieder geschlossen" "$(c -d "_token=$TOKEN" "$U/finish")"
sleep 1.5
if kill -0 "$PID" 2>/dev/null; then pruefe "Server beendet sich" beendet laeuft; else pruefe "Server beendet sich" beendet beendet; PID=""; fi
pruefe "keine PHP-Meldungen" "" "$(grep -E 'Warning|Notice|Deprecated|Fatal' "$T/server.log" | head -3)"

# Schon eingerichteter Server: zuerst die Prüfung. Hier ohne Netz, damit es /etc nicht braucht.
mkdir -m 0700 "$T/pruefung"
cat > "$T/pruefung.php" <<'E'
<?php
[, $projekt, $ordner, $cookie, $minuten] = $argv;
spl_autoload_register(static fn (string $k) => require $projekt . '/src/' . strtr(substr($k, 9), '\\', '/') . '.php');
require $projekt . '/src/Core/helpers.php';
Sernuvio\Core\App::boot($projekt);
$server = new Sernuvio\Core\SetupServer($projekt, $ordner, 'X', ['installed' => true, 'address' => '203.0.113.10'], (int) $minuten);
echo $server->respond(['method' => 'GET', 'path' => '/', 'query' => [], 'post' => [], 'headers' => [],
    'cookies' => ['sernuvio_setup' => $cookie, 'sernuvio_lang' => 'de']])['body'];
E
seite() { php "$T/pruefung.php" "$T/projekt" "$T/pruefung" "$1" 60; }
printf '{"session":"%s","csrf":"c"}' "$(printf abc | openssl dgst -sha256 | sed 's/.* //')" > "$T/pruefung/state.json"
hat "Prüfung läuft noch" "data-setup-reload" "$(seite abc)"
printf '[{"id":"a","label":"Planer","state":"fail","detail":"<b>steht</b>","hint":""},{"id":"b","label":"PHP","state":"ok","detail":"8.4","hint":""}]' > "$T/pruefung/check.json"
SEITE="$(seite abc)"
hat "Prüfung nennt, was fehlt" "Etwas Wichtiges fehlt" "$SEITE"
hat "Angaben werden maskiert" "&lt;b&gt;steht" "$SEITE"
hat "Reparieren angeboten" "„Reparieren“ startet sofort" "$SEITE"
hat "Ergänzen als zweiter Weg" "Ergänzen oder ändern" "$SEITE"
# Ergänzen führt gleich zur Übersicht, Reparieren startet ohne Fragen
sed -e "s/'GET', 'path' => '\/'/'POST', 'path' => \$argv[6]/" -e "s/'post' => \[\]/'post' => ['_token' => 'c', 'step' => 'check']/" -e "s/\['body'\]/['headers']['Location'] ?? ''/" "$T/pruefung.php" > "$T/klick.php"
pruefe "Ergänzen öffnet die Übersicht" "/?step=review" "$(php "$T/klick.php" "$T/projekt" "$T/pruefung" abc 60 '' /step)"
php "$T/klick.php" "$T/projekt" "$T/pruefung" abc 60 '' /repair >/dev/null
for _ in 1 2 3 4 5 6 7 8 9 10; do [ -f "$T/pruefung/exit" ] && break; sleep 0.5; done
hat "Reparieren startet ohne Fragen" "--no-admin" "$(cat "$T/pruefung/args" 2>/dev/null)"
printf '{"session":"%s","csrf":"c"}' "$(printf abc | openssl dgst -sha256 | sed 's/.* //')" > "$T/pruefung/state.json"
pruefe "Prüfung ohne Code nicht zu sehen" 0 "$(seite falsch | grep -c Planer)"
: > "$T/pruefung/check.json"
hat "gescheiterte Prüfung" "Die Prüfung ist gescheitert" "$(seite abc)"

[ "$FEHLER" -eq 0 ] && echo "Web-Einrichtung: alles in Ordnung"
exit "$FEHLER"
