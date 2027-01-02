#!/usr/bin/env bash
# Spielt Sernuvio auf einem frischen Server mit den echten Programmen durch. NUR auf einem Wegwerfserver:
# Es richtet alles ein und ändert das ganze System. Zwei Server, damit die Wiederherstellung wirklich umzieht:
#   sudo SERNUVIO_REAL_TEST=wegwerfserver bash tests/real.sh erster  /mnt/uebergabe
#   sudo SERNUVIO_REAL_TEST=wegwerfserver bash tests/real.sh zweiter /mnt/uebergabe    (Ordner vom ersten)
#   Mit SERNUVIO_REAL_WEB=apache statt nginx.
#   sudo SERNUVIO_REAL_TEST=wegwerfserver bash tests/real.sh update  <ordner>   (darin alt/ = vorletzte Version, alt.run und neu.run = Updatepakete)
# .github/workflows/real.yml macht das auf Maschinen von GitHub.
set -u
[ "${SERNUVIO_REAL_TEST:-}" = wegwerfserver ] && [ "$(id -u)" = 0 ] || { echo "Nur auf einem Wegwerfserver, siehe Kopf der Datei."; exit 1; }
rolle="${1:-}"; ueber="${2:-}"
case "$rolle" in erster|zweiter|update) ;; *) echo "erster, zweiter oder update"; exit 1 ;; esac
[ -n "$ueber" ] || { echo "Ordner für die Übergabe fehlt"; exit 1; }
hier="$(cd "$(dirname "$0")/.." && pwd)"; p=/opt/sernuvio
quelle="$hier"; [ "$rolle" = update ] && quelle="$ueber/alt"
gut=0; schlecht=0
# nginx oder apache
web="${SERNUVIO_REAL_WEB:-nginx}"; webtest() { if [ "$web" = apache ]; then apache2ctl configtest; else nginx -t; fi; }
ok() { gut=$((gut+1)); echo "ok      $1"; }
nein() { schlecht=$((schlecht+1)); echo "FEHLER  $1"; [ -z "${2:-}" ] || printf '%s\n' "$2" | tail -n 25 | sed 's/^/        /'; }
gleich() { if [ "$2" = "$3" ]; then ok "$1"; else nein "$1" "erwartet: $2
bekommen: $3"; fi; }
hat() { case "$3" in *"$2"*) ok "$1" ;; *) nein "$1" "fehlt: $2
in: $(sed 's/<[^>]*>//g' <<<"$3" | grep -v '^ *$\|[{}]' | head -n 12)" ;; esac; }
panel() { (cd "$p" && runuser -u sernuvio -- env SERNUVIO_REAL_TEST=wegwerfserver php tests/real.php "$@" 2>&1); }
seite() { curl -sS --max-time 45 --resolve "$1:80:127.0.0.1" "http://$1${2:-/}" 2>&1; }
warte() { local i; for ((i = 0; i < $1; i++)); do eval "$2" >/dev/null 2>&1 && return 0; sleep 1; done; return 1; }
kw="$(openssl rand -hex 12)"
ohne=--without-webmail; [ "$rolle" != erster ] || ohne=--without-usage-report
# Die alte Version, von der aus aktualisiert wird, kennt neue Schalter nicht
pg=--with-postgres; [ "$rolle" != update ] || pg=

# Manche Maschinen von GitHub belegen Port 443 mit einem eigenen Dienst (127.0.0.2). Der Webserver nimmt dann keine neue Konfiguration an
belegt="$(ss -Hltnp '( sport = :80 or sport = :443 )')"
[ -z "$belegt" ] || { echo "Diese Prüfmaschine ist ungeeignet, Port 80 oder 443 ist schon belegt. Lauf wiederholen (gh run rerun --failed)."; echo "$belegt"; exit 1; }

echo "== Einrichten"
mkdir -p "$p"; cp -a "$quelle/." "$p/"; chown -R root:root "$p"; cd "$p" || exit 1
(composer dump-autoload --quiet || true) 2>/dev/null
SERNUVIO_SETUP_ADMIN_PASSWORD="$kw" bash ./install.sh --yes --webserver="$web" --server-name=server.sernuvio.test --mysql-local --with-ftp \
    --admin-email=admin@sernuvio.test --admin-name=Test --without-analytics $pg $ohne --without-usage-report --without-hardening > /var/log/install-test.log 2>&1
code=$?
[ $code = 0 ] && ok "install.sh" || nein "install.sh ($code)" "$(cat /var/log/install-test.log)"
echo "::group::Protokoll von install.sh"; cat /var/log/install-test.log; echo "::endgroup::"
# Ohne fertige Einrichtung wäre alles Weitere nur Folgefehler
[ $code = 0 ] || exit 1
[ "$rolle" = update ] || ! grep -q '✗' /var/log/install-test.log && ok "Installer ohne Fehlermeldung" || nein "Installer meldet Fehler" "$(grep -A6 '✗' /var/log/install-test.log)"
webtest >/dev/null 2>&1 && ok "$web nimmt die Konfiguration an" || nein "$web" "$(webtest 2>&1)"

k="$(mktemp)"
form() { # Pfad, Felder …
    local pfad="$1" csrf; shift
    csrf="$(curl -ks -b "$k" -c "$k" "https://127.0.0.1:8443${von:-/websites}" | grep -o 'name="_token" value="[^"]*"' | head -n 1 | cut -d'"' -f4)"
    local f a=(--data-urlencode "_token=$csrf"); for f in "$@"; do a+=(--data-urlencode "$f"); done
    curl -ks -b "$k" -c "$k" -o /dev/null -w '%{http_code} %{redirect_url}' "${a[@]}" "https://127.0.0.1:8443$pfad"
}
meldung() { curl -ks -b "$k" -c "$k" "https://127.0.0.1:8443$1" | sed -n 's/.*class="alert[^>]*>//p' | sed 's/<[^>]*>//g' | head -n 5; }
anlegen() {
    form /websites "name=$1" "domain=$1" starter=empty isolation=1 > /dev/null
    gleich "$1 angelegt und getrennt" ja "$(panel isoliert "$1")"
    [ "$(panel isoliert "$1")" = ja ] || { meldung "/websites/$(panel site "$1" id)"; journalctl -n 40 --no-pager | grep -v 'systemd\|pam_unix'; }
    gleich "$1 aktiv" active "$(panel site "$1" status)"
    warte 10 "seite $1 | grep -q $1" || { nein "$1 wird nicht ausgeliefert" "$(ls -la "$p/storage/vhosts" /etc/nginx/sites-enabled /etc/apache2/sites-enabled 2>&1; journalctl -t sudo -n 5 --no-pager; ps -eo pid,ppid,lstart,args | grep "[n]ginx: master"; tail -n 5 /var/log/nginx/error.log)"; panel aktiv "$1"; }
}
anmelden() { von=/login form /login email=admin@sernuvio.test "password=$1" > /dev/null; hat "Anmeldung" 302 "$(curl -ks -b "$k" -o /dev/null -w '%{http_code}' https://127.0.0.1:8443/login)"; }
inhalt() { # Domain, Datenbank
    local r u; r="$(panel site "$1" document_root)"; u="$(panel site "$1" konto)"
    runuser -u "$u" -- sh -c "echo 'Inhalt von $1' > '$r/index.html'; echo '<?php echo get_current_user(), \" \", posix_geteuid();' > '$r/wer.php'" || nein "$1: Inhalt schreiben"
    form "/websites/$(panel site "$1" id)/databases" "name=$2" > /dev/null
    mysql "sv_$2" -e "CREATE TABLE t (w VARCHAR(50)); INSERT INTO t VALUES ('Größe $2')" || nein "$1: Datenbank" "$(meldung /websites)"
}

if [ "$rolle" = update ]; then
    anmelden "$kw"
    alte="$(php -r 'require "vendor/autoload.php"; echo Sernuvio\Core\Version::NUMBER;')"
    form /websites name=a.test domain=a.test starter=empty > /dev/null
    warte 10 "seite a.test | grep -q a.test"
    hat "Webseite in $alte" "a.test" "$(seite a.test)"
    echo "Status: $(panel site a.test status)"; ls -la "$p/storage/vhosts" /etc/nginx/sites-enabled /etc/apache2/sites-enabled 2>&1 /etc/nginx/conf.d
    echo "== Update"
    # Erst das eigene Paket der alten Version: So kommt ein Panel in der Wirklichkeit dorthin, und nur dann gibt es deren Dateiliste
    u="$(bash "$ueber/alt.run" --migrate 2>&1)" && ok "Paket von $alte eingespielt" || nein "Paket von $alte" "$u"
    [ -n "$(find /var/lib/sernuvio-rollouts -name files -type f)" ] && ok "Dateiliste von $alte da" || nein "Dateiliste fehlt"
    # DKIM-Schlüssel, wie ihn die alte Fassung hinterließ. Erst jetzt: Der Abgleich räumt Schlüssel unbekannter Domains weg
    install -d -m 0750 /etc/opendkim/keys/a.test; install -m 0600 /dev/null /etc/opendkim/keys/a.test/sernuvio.private
    u="$(bash "$ueber/neu.run" --migrate 2>&1)"; code=$?
    dkim="$(stat -c %U /etc/opendkim/keys/a.test/sernuvio.private)"
    [ $code = 0 ] && ok "Updatepaket eingespielt" || nein "Update ($code)" "$u"
    install -d -o root "$p/tests"; cp "$hier/tests/real.php" "$p/tests/"
    gleich "Keine offene Migration" 0 "$(cd "$p" && runuser -u sernuvio -- php bin/migrate.php --status 2>&1 | grep -c '\.sql')"
    rm -f "$k"; anmelden "$kw"
    hat "Alte Webseite läuft weiter" "a.test" "$(seite a.test)"
    [ -x /usr/local/bin/sernuvio-sendmail ] && [ -x /usr/local/sbin/sernuvio-mail-guard ] && runuser -u sernuvio -- sudo -n /usr/local/sbin/sernuvio-usage | grep -q . && ok "Neue Helfer da" || nein "Neue Helfer fehlen"
    gleich "OpenDKIM darf den Schlüssel lesen" opendkim "$dkim"
    for s in / /websites "/websites/$(panel site a.test id)" /mail /mail/queue /mail/log /users /import/plesk /settings/options /settings/system; do
        gleich "Seite $s" 200 "$(curl -ks -b "$k" -o /dev/null -w '%{http_code}' "https://127.0.0.1:8443$s")"
    done
    m="$(panel mail a.test post "Kennwort-$kw")"; case "$m" in *Fatal*|*Exception*) nein "Postfach" "$m" ;; *) ok "Postfach" ;; esac
    sleep 65
    r="$(panel site a.test document_root)"; echo '<?php echo mail("post@a.test", "Nach dem Update", "x") ? "weg" : "nein";' > "$r/m.php"; chown www-data "$r/m.php"
    gleich "Webseite verschickt nach dem Update" weg "$(seite a.test /m.php)"
    warte 20 "grep -rqs 'Nach dem Update' /var/vmail/a.test/post" && ok "Mail kommt an" || nein "Mail kam nicht an" "$(journalctl -t postfix/smtpd -t postfix/cleanup -t opendkim -n 15 --no-pager)"
elif [ "$rolle" = erster ]; then
    install -d -m 0777 "$ueber"; install -d -m 0700 "$ueber/ablage"; install -d -o sernuvio -g sernuvio -m 0700 "$ueber/paket"
    anmelden "$kw"
    echo "== Webseiten"
    anlegen a.test; anlegen b.test; inhalt a.test eins; inhalt b.test zwei
    hat "a.test antwortet" 'Inhalt von a.test' "$(seite a.test)"
    ka="$(panel site a.test konto)"; ra="$(panel site a.test document_root)"; rb="$(panel site b.test document_root)"
    gleich "PHP läuft als eigenes Konto" "$(id -u "$ka")" "$(seite a.test /wer.php | awk '{print $NF}')"
    runuser -u "$ka" -- cat "$rb/index.html" >/dev/null 2>&1 && nein "a.test darf b.test lesen" || ok "a.test kommt nicht an b.test"
    runuser -u "$ka" -- cat /etc/sernuvio/secret "$p/storage/sernuvio.sqlite" >/dev/null 2>&1 && nein "a.test liest das Panel" || ok "a.test kommt nicht ans Panel"

    echo "== DNS: zweiter Nameserver und DNSSEC"
    form /dns/zones zone=zone.test >/dev/null
    hat "Zone angelegt" 'zone.test' "$(dig +short NS zone.test @127.0.0.1; dig +noall +answer SOA zone.test @127.0.0.1)"
    sek=/tmp/sek; mkdir -p $sek; SVDS_TEST_DIR=$sek bash "$hier/deploy/dns-secondary.sh" --primary=127.0.0.1 --name=ns2.zone.test && ok "dns-secondary.sh" || nein "dns-secondary.sh"
    chmod -R a+rwX $sek
    printf '%s\n' launch=gsqlite3 gsqlite3-database=$sek/pdns.sqlite3 gsqlite3-dnssec=yes local-address=127.0.0.2 socket-dir=$sek "include-dir=" > $sek/pdns.conf; cat $sek/sernuvio-secondary.conf >> $sek/pdns.conf
    (pdns_server --config-dir=$sek --daemon=no --guardian=no > $sek/log 2>&1 &)
    form /dns/secondary name=ns2.zone.test ip=127.0.0.2 >/dev/null
    warte 90 "dig +short NS zone.test @127.0.0.2 | grep -q ns2.zone.test" && ok "Zone kommt beim zweiten Nameserver an" || nein "Zone fehlt beim zweiten" "$(meldung /dns; tail -n 25 $sek/log; journalctl -u pdns -n 15 --no-pager)"
    gleich "Adresse des zweiten eingetragen" 127.0.0.2 "$(dig +short A ns2.zone.test @127.0.0.1)"
    form /dns/records zone=zone.test. type=TXT name=neu content=hallo ttl=60 >/dev/null
    warte 90 "dig +short TXT neu.zone.test @127.0.0.2 | grep -q hallo" && ok "Änderungen folgen" || nein "Änderung fehlt beim zweiten" "$(tail -n 25 $sek/log)"
    form /dns/dnssec zone=zone.test. enable=1 >/dev/null
    warte 5 "dig +dnssec A ns2.zone.test @127.0.0.1 | grep -q RRSIG" && ok "DNSSEC unterschreibt" || nein "DNSSEC" "$(meldung /dns; journalctl -u pdns -n 15 --no-pager)"
    warte 200 "dig +dnssec A ns2.zone.test @127.0.0.2 | grep -q RRSIG" && ok "auch beim zweiten" || nein "Unterschriften fehlen beim zweiten" "$(dig +dnssec SOA zone.test @127.0.0.1; dig +dnssec SOA zone.test @127.0.0.2; meldung "/dns?zone=zone.test."; tail -n 8 $sek/log; journalctl -u pdns -n 25 --no-pager; pdnsutil show-zone zone.test)"
    hat "DS für den Registrar" 'DS ' "$(curl -ks -b "$k" 'https://127.0.0.1:8443/dns?zone=zone.test.')"
    form /dns/dnssec zone=zone.test. enable=0 >/dev/null; case "$(dig +dnssec A ns2.zone.test @127.0.0.1)" in *RRSIG*) nein "DNSSEC bleibt an" "$(meldung /dns)" ;; *) ok "DNSSEC wieder aus" ;; esac
    form /dns/zones/delete zone=zone.test. >/dev/null; for i in 1 2; do SVDS_TEST_DIR=$sek bash "$hier/deploy/dns-secondary.sh" --clean; done
    gleich "Gelöschte Zone räumt der zweite ab" 0 "$(sqlite3 $sek/pdns.sqlite3 "SELECT COUNT(*) FROM domains WHERE name = 'zone.test'")"
    pkill -f "config-dir=$sek" || true; form /dns/secondary remove=ns2.zone.test >/dev/null

    echo "== Kunden über die API"
    tok="$(panel token)"
    api() { curl -ks --max-time 120 -H "Authorization: Bearer $tok" -H 'Content-Type: application/json' ${3:+-d "$3"} -X "$1" "https://127.0.0.1:8443/api/v1$2"; }
    feld() { php -r '$d=json_decode(stream_get_contents(STDIN),true); foreach(explode(".",$argv[1]) as $k){$d=$d[$k]??null;} echo is_bool($d)?($d?"ja":"nein"):(is_scalar($d)?$d:json_encode($d));' "$1"; }
    mysql_plan="$(cd "$p" && runuser -u sernuvio -- php -r '$d=new PDO("sqlite:storage/sernuvio.sqlite"); $d->exec("UPDATE plans SET site_cpu_percent=50, site_memory_mb=300, site_disk_mb=20 WHERE id=(SELECT MIN(id) FROM plans)"); echo $d->query("SELECT name FROM plans ORDER BY id LIMIT 1")->fetchColumn();')"
    kn="$(api POST /customers "{\"email\":\"kunde@sernuvio.test\",\"name\":\"Kunde\",\"password\":\"Kunde-$kw\",\"plan\":\"$mysql_plan\"}")"; ki="$(feld data.id <<<"$kn")"
    [[ "$ki" =~ ^[0-9]+$ ]] && ok "Kunde angelegt" || nein "Kunde" "$kn"
    s="$(api POST /websites "{\"customer_id\":$ki,\"domain\":\"k.test\"}")"; gleich "Webseite eingerichtet" 'active|' "$(feld data.status <<<"$s")|$(feld data.problem <<<"$s")"
    warte 10 "seite k.test | grep -q k.test"; hat "k.test antwortet" k.test "$(seite k.test)"
    s="$(api POST "/websites/$(panel site k.test id)/databases" '{"kind":"mysql","name":"shop"}')"
    gleich "Datenbank samt Zugang" 1 "$(MYSQL_PWD="$(feld data.password <<<"$s")" mysql -h 127.0.0.1 -u "$(feld data.username <<<"$s")" "$(feld data.name <<<"$s")" -Nse 'SELECT 1' 2>&1)"

    echo "== PostgreSQL"
    ai="$(panel site a.test id)"; echo "        $(form "/websites/$ai/postgres" name=pgeins) $(meldung "/websites/$ai?tab=databases")"; tail -n 12 "$p/storage/php-error.log" 2>/dev/null | cut -c1-600
    pg() { panel pg "$1" "$2"; }
    gleich "Datenbank angelegt" ok "$(pg sv_pgeins "CREATE TABLE t (w text); INSERT INTO t VALUES ('Größe pg');")"
    form "/websites/$(panel site b.test id)/postgres" name=pgzwei >/dev/null
    hat "Fremde Datenbank bleibt zu" 'permission denied' "$(panel pgfremd sv_pgeins sv_pgzwei)"
    echo "<?php try { \$d = new PDO('$(panel pgdsn sv_pgeins)'); echo \$d->query('SELECT w FROM t')->fetchColumn(); } catch (Throwable \$e) { echo \$e->getMessage(); }" > "$ra/pg.php"; chown "$ka" "$ra/pg.php"
    gleich "PHP der Webseite kommt heran" 'Größe pg' "$(seite a.test /pg.php)"
    curl -ks -b "$k" "https://127.0.0.1:8443/postgres/1/export" > /tmp/pg.sql; hat "Export" 'Größe pg' "$(cat /tmp/pg.sql)"
    cp /tmp/pg.sql /tmp/pg-einspielen.sql; chown sernuvio /tmp/pg-einspielen.sql; pg sv_pgeins 'DROP TABLE t;' >/dev/null
    gleich "Import" ok "$(panel pgimport sv_pgeins /tmp/pg-einspielen.sql)"; hat "Inhalt wieder da" 'Größe pg' "$(seite a.test /pg.php)"
    printf 'SELECT 1;\n\\! touch /tmp/pg-ausbruch\n' > /tmp/boese.sql; chown sernuvio /tmp/boese.sql; s="$(panel pgimport sv_pgeins /tmp/boese.sql)"
    [ -e /tmp/pg-ausbruch ] && nein "SQL-Datei startet Programme" "$s" || hat "SQL-Datei startet keine Programme" restrict "$s"

    echo "== Grenzen je Webseite"
    kk="$(panel site k.test konto)"; rk="$(panel site k.test document_root)"; cg="/sys/fs/cgroup/sernuvio.slice/sernuvio-$kk.slice"
    warte 90 "[ \"\$(cat $cg/cpu.max 2>/dev/null)\" = '50000 100000' ]"
    gleich "Prozessor" '50000 100000' "$(cat "$cg/cpu.max" 2>&1)"
    gleich "Arbeitsspeicher" "$((300 * 1048576))" "$(cat "$cg/memory.max" 2>&1)"
    hat "PHP läuft unter der Grenze" "sernuvio-$kk.slice" "$(cat "/proc/$(systemctl show -p MainPID --value "sernuvio-site-$kk.service")/cgroup" 2>&1)"
    echo '<?php ini_set("memory_limit", "-1"); $a = []; for ($i = 0; $i < 60; $i++) { $a[] = str_repeat("x", 10485760); } echo "belegt";' > "$rk/viel.php"; chown "$kk" "$rk/viel.php"
    case "$(seite k.test /viel.php)" in *belegt*) nein "600 MB trotz Grenze von 300 MB" ;; *) ok "Zu viel Arbeitsspeicher wird beendet" ;; esac
    warte 15 "seite k.test | grep -q k.test" && ok "danach läuft die Webseite weiter" || nein "Webseite nach dem Abbruch weg" "$(systemctl status "sernuvio-site-$kk.service" --no-pager | tail -n 15)"
    if [ -e /etc/sernuvio/disk-quota ]; then
        gleich "Bei 84 MB ist Schluss" nein "$(runuser -u "$kk" -- dd if=/dev/zero of="$rk/gross" bs=1M count=120 >/dev/null 2>&1 && echo ja || echo nein)"
        [ "$(stat -c %s "$rk/gross")" -lt 90000000 ] && ok "Speicherplatz begrenzt" || nein "Speicherplatz" "$(repquota -g / | tail -n 5)"
        gleich "auch für das Panel" nein "$(runuser -u sernuvio -- dd if=/dev/zero of="$rk/panel" bs=1M count=30 >/dev/null 2>&1 && echo ja || echo nein)"
        rm -f "$rk/gross" "$rk/panel"; findmnt --verify 2>&1 | awk '/^[^ ]/{z=$1} /\[E\]/ && z == "/"{f=1} END{exit f}' && ok "fstab in Ordnung" || nein "fstab" "$(findmnt --verify; cat /etc/fstab)"
    else
        echo "hinweis Quote nicht eingerichtet: $(grep -EA1 'Disk space per website|Speicherplatz je Webseite' /var/log/install-test.log | tail -n 1)"
    fi

    echo "== Sperren und löschen"
    gleich "gesperrt" ja "$(api POST "/customers/$ki/suspend" '{"reason":"x"}' | feld data.suspended)"
    sleep 2; case "$(curl -s -o /dev/null -w '%{http_code}' --resolve k.test:80:127.0.0.1 http://k.test/)" in 200) nein "Webseite läuft trotz Sperre" ;; *) ok "Webseite steht" ;; esac
    api POST "/customers/$ki/unsuspend" '{}' >/dev/null; sleep 2; hat "wieder da" k.test "$(seite k.test)"
    s="$(api POST "/customers/$ki/delete" '{"confirm":"kunde@sernuvio.test","purge":true}')"; gleich "gelöscht" ja "$(feld data.deleted <<<"$s")"
    { id "$kk" >/dev/null 2>&1 || [ -e "$rk" ]; } && nein "Reste der Webseite" "$s; $(ls -la "$rk" 2>&1)" || ok "Konto und Ordner weg"
    systemctl cat "sernuvio-$kk.slice" 2>/dev/null | grep -q CPUQuota && nein "Grenzen bleiben liegen" "$(systemctl cat "sernuvio-$kk.slice")" || ok "Grenzen mit weg"

    echo "== Mail"
    m="$(panel mail a.test post "Kennwort-$kw")"; case "$m" in *Fatal*|*Exception*) nein "Postfach" "$m" ;; *) ok "Postfach" ;; esac
    ss -ltn | grep -q ':25 ' && ok "Postfix läuft" || nein "Postfix" "$(journalctl -u 'postfix*' -n 20 --no-pager)"
    postfix check 2>/tmp/pc && ok "postfix check" || nein "postfix check" "$(cat /tmp/pc)"
    cat > "$ra/mail.php" <<'P'
<?php $n = (int) $_GET['n']; $o = 0; for ($i = 0; $i < $n; $i++) { $o += mail('post@a.test', 'Test ' . $_GET['t'] . $i, "Hallo\n.\nEnde", 'From: web@a.test') ? 1 : 0; } echo $o, ' angenommen';
P
    chown "$ka" "$ra/mail.php"
    gleich "Webseite verschickt" '1 angenommen' "$(seite a.test '/mail.php?n=1&t=eins')"
    warte 20 "grep -rqs 'Test eins0' /var/vmail/a.test/post" && ok "Mail liegt im Postfach" || nein "Mail kam nicht an" "$(postqueue -p; journalctl -t postfix/smtpd -t postfix/lmtp -t postfix/pipe -t dovecot -n 25 --no-pager)"
    grep -rqs '^Ende' /var/vmail/a.test/post && ok "Text nach einer Zeile mit Punkt bleibt" || nein "Text abgeschnitten"
    hat "Im Mailprotokoll" '"state":"sent"' "$(panel maillog post@a.test)"
    viele=0; for i in $(seq 1 12); do n="$(seite a.test "/mail.php?n=20&t=viele$i" | awk '{print $1}')"; [[ "$n" =~ ^[0-9]+$ ]] || n=0; viele=$((viele+n)); done
    [ "${viele:-0}" -gt 150 ] 2>/dev/null && [ "$viele" -lt 240 ] && ok "Grenze greift ($viele von 240)" || nein "Grenze für Webseiten" "$viele angenommen; $(journalctl -t sernuvio-mail-policy -n 5 --no-pager; journalctl --no-pager | grep -i "policy\|spawn" | tail -n 5); $(journalctl -t postfix/smtpd -n 10 --no-pager)"
    # Über 127.0.0.1 zählt Postfix mit. Nach außen (eine Testadresse, die niemandem gehört) muss sofort abgewiesen werden
    aussen() { runuser -u "$1" -- python3 -c "
import socket
try: socket.create_connection(('192.0.2.1', 25), 4)
except ConnectionRefusedError: print('zu')
except Exception: print('offen')"; }
    gleich "Port 25 nach außen ist für Webseiten zu" zu "$(aussen "$ka")"
    gleich "für Postfix offen" offen "$(aussen postfix)"
    hat "autoconfig für Thunderbird" '<incomingServer' "$(seite a.test /.well-known/autoconfig/mail/config-v1.1.xml)"
    hat "autodiscover für Outlook" '<Protocol>' "$(curl -sS --resolve a.test:80:127.0.0.1 -d '<x/>' http://a.test/autodiscover/autodiscover.xml 2>&1)"

    echo "== Webmail"
    w="$(mktemp)"; wm=https://127.0.0.1:8443/webmail/; neu="Neues-Kennwort-$kw"
    hole() { curl -ksL -b "$w" -c "$w" "$@" 2>&1; }
    ss -ltn | grep -q '127.0.0.1:4190 ' && ok "ManageSieve lauscht" || nein "ManageSieve" "$(journalctl -u dovecot -n 20 --no-pager; doveconf -n 2>&1 | tail -n 30)"
    ss -ltn | grep -E ':4190 ' | grep -qv '127.0.0.1:4190' && nein "ManageSieve von außen erreichbar" "$(ss -ltn)" || ok "nur auf dem Server selbst"
    ss -ltn | grep -qE ':2000 ' && nein "alter Filterport 2000 offen" "$(ss -ltnp)" || ok "alter Filterport 2000 zu"
    t="$(hole "$wm" | grep -o 'name="_token" value="[^"]*"' | head -n 1 | cut -d'"' -f4)"
    s="$(hole "$wm?_task=login" --data-urlencode "_token=$t" -d _task=login -d _action=login -d _timezone=UTC --data-urlencode _user=post@a.test --data-urlencode "_pass=Kennwort-$kw")"
    enthaelt() { case "$3" in *"$2"*) ok "$1" ;; *) nein "$1" "$(sed 's/<[^>]*>//g' <<<"$3" | grep -v '^ *$' | head -n 12; tail -n 8 /var/lib/sernuvio-webmail/logs/*)" ;; esac; }
    enthaelt "Anmeldung am Webmail" '_task=logout' "$s"
    enthaelt "Filter im Webmail" 'plugin.managesieve' "$(hole "$wm?_task=settings&_action=plugin.managesieve")"
    s="$(hole "$wm?_task=settings&_action=plugin.password")"
    enthaelt "Kennwort im Webmail" '_curpasswd' "$s"
    t="$(grep -o '"request_token":"[^"]*"' <<<"$s" | head -n 1 | cut -d'"' -f4)"
    s="$(hole "$wm?_task=settings&_action=plugin.password-save" --data-urlencode "_token=$t" --data-urlencode "_curpasswd=Kennwort-$kw" --data-urlencode "_newpasswd=$neu" --data-urlencode "_confpasswd=$neu")"
    doveadm auth test post@a.test "$neu" >/tmp/da 2>&1 && ok "Kennwort im Webmail geändert" || nein "Kennwort im Webmail ändern" "$(cat /tmp/da; grep -o 'display_message([^)]*)' <<<"$s"; tail -n 8 /var/lib/sernuvio-webmail/logs/*)"
    doveadm auth test post@a.test "Kennwort-$kw" >/dev/null 2>&1 && nein "Das alte Kennwort gilt noch" || ok "Das alte Kennwort gilt nicht mehr"
    enthaelt "Sitzung läuft weiter" '_task=logout' "$(hole "$wm?_task=mail")"
    # Eigene Filter und die Abwesenheitsnotiz aus dem Panel nebeneinander
    m="$(python3 "$p/tests/sieve.py" "$neu" 2>&1)"
    gleich "Filter gespeichert, Programme starten verboten" "OK OK OK OK NO" "$(awk '{print $1}' <<<"$m" | xargs)"
    panel mail a.test zwei "Kennwort-$kw" >/dev/null; panel abwesend post@a.test 'Ich bin im Urlaub.' >/dev/null
    echo '<?php echo mail("post@a.test", "Rechnung 7", "Hallo", "From: zwei@a.test", "-fzwei@a.test") ? "weg" : "nein";' > "$rb/brief.php"
    # Von b.test aus: a.test hat seine Grenze oben schon erreicht
    chown "$(panel site b.test konto)" "$rb/brief.php"; gleich "Mail von zwei@a.test" weg "$(seite b.test /brief.php)"
    warte 20 "grep -rqs 'Rechnung 7' /var/vmail/a.test/post/.Belege" && ok "Filter sortiert ein" || nein "Filter" "$m; $(ls -laR /var/vmail/sieve; find /var/vmail/a.test/post -maxdepth 1 -name '.*'; journalctl -t dovecot -n 20 --no-pager)"
    warte 20 "grep -rqs 'Bin weg' /var/vmail/a.test/zwei" && ok "Abwesenheitsnotiz antwortet trotz Filter" || nein "Abwesenheitsnotiz" "$(ls -laR /var/vmail/sieve; journalctl -t dovecot -n 20 --no-pager)"
    panel abwesend post@a.test '' >/dev/null
    [ -e /var/vmail/sieve/a.test/post/sernuvio-vacation.sieve ] && nein "Notiz bleibt liegen" || ok "Notiz wieder weg"
    [ -L /var/vmail/sieve/a.test/post/active.sieve ] && ok "eigene Filter bleiben" || nein "eigene Filter weg" "$(ls -laR /var/vmail/sieve)"
    [ -s /var/lib/sernuvio-webmail/logs/php-error.log ] && nein "PHP-Fehler im Webmail" "$(cat /var/lib/sernuvio-webmail/logs/php-error.log)" || ok "Webmail ohne PHP-Fehler"
    echo "$neu" > "$ueber/postfach"

    echo "== Alte Mails übernehmen"
    # Dieser Server ist zugleich der alte Anbieter: von post@a.test nach drei@b.test
    touch /etc/sernuvio/mail-fetch-private; panel mail b.test drei "Kennwort-$kw" >/dev/null
    grep -q 'server.sernuvio.test' /etc/hosts || echo '127.0.0.1 server.sernuvio.test' >> /etc/hosts
    make-ssl-cert generate-default-snakeoil --force-overwrite; cp /etc/ssl/certs/ssl-cert-snakeoil.pem /usr/local/share/ca-certificates/probe.crt; update-ca-certificates >/dev/null 2>&1; systemctl restart dovecot
    # Schlüssel aus dem Auftrag dürfen nirgends stehen bleiben
    form /mail/accounts/fetch "id=$(panel postfach drei@b.test)" server=server.sernuvio.test user=post@a.test "password=$neu" >/dev/null
    warte 60 "grep -q '\"state\": \"done\"' /var/lib/sernuvio/mail-fetch/drei@b.test.json"
    cut -c1-300 /var/lib/sernuvio/mail-fetch/drei@b.test.json; hat "Übernommen" '"state": "done"' "$(cat /var/lib/sernuvio/mail-fetch/drei@b.test.json 2>&1 | cut -c1-600; meldung /mail)"
    gleich "Alle Mails da" "$(doveadm mailbox status -u post@a.test -t messages '*' 2>&1)" "$(doveadm mailbox status -u drei@b.test -t messages '*' 2>&1)"
    hat "Ordner abonniert" Belege "$(warte 10 'doveadm mailbox list -s -u drei@b.test | grep -q Belege'; doveadm mailbox list -s -u drei@b.test 2>&1)"
    ls /run/sernuvio-fetch.* >/dev/null 2>&1 && nein "Auftrag bleibt liegen" || ok "Kennwort bleibt nirgends liegen"

    echo "== Kalender und Kontakte"
    anlegen dav.test; panel mail dav.test kal "Kennwort-$kw" >/dev/null
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 30 -subj /CN=dav.test -addext 'subjectAltName=DNS:dav.test,DNS:www.dav.test' -keyout /tmp/dav.key -out /tmp/dav.crt 2>/dev/null
    cat /tmp/dav.key /tmp/dav.crt > /tmp/dav.pem; chown sernuvio /tmp/dav.pem; z="$(panel zertifikat dav.test /tmp/dav.pem)"
    dav() { local wer="$1" pfad="$2"; shift 2; curl -ks --max-time 30 --resolve dav.test:443:127.0.0.1 -u "$wer" "$@" "https://dav.test$pfad"; }
    warte 30 "dav x:x / | grep -q dav.test" && ok "HTTPS mit eigenem Zertifikat" || nein "HTTPS für dav.test" "$z"
    warte 90 "dav x:x /.well-known/dav/ -o /dev/null -w '%{http_code}' -X PROPFIND | grep -q 401"
    ich="kal@dav.test:Kennwort-$kw"; oben=/.well-known/dav/kal@dav.test
    gleich "Falsches Kennwort abgelehnt" 401 "$(dav kal@dav.test:falsch $oben/ -X PROPFIND -o /dev/null -w '%{http_code}')"
    s="$(dav "$ich" /.well-known/caldav -L -X PROPFIND -H 'Depth: 0' -d '<propfind xmlns="DAV:"><prop><current-user-principal/></prop></propfind>')"
    hat "Geräte finden den Dienst über die Domain" "$oben/" "$(sed 's/%40/@/g; s/[<>]/ /g' <<<"$s")$(journalctl -u sernuvio-dav -n 15 --no-pager)"
    gleich "Kalender und Adressbuch sind da" 2 "$(dav "$ich" $oben/ -X PROPFIND -H 'Depth: 1' | grep -oE '<(C|CR):(calendar|addressbook) ?/>' | wc -l)"
    gleich "Termin gespeichert" 201 "$(dav "$ich" $oben/calendar/t.ics -X PUT -H 'Content-Type: text/calendar' -o /dev/null -w '%{http_code}' --data-binary $'BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:x\r\nBEGIN:VEVENT\r\nUID:t\r\nDTSTAMP:20270101T000000Z\r\nDTSTART:20270101T100000Z\r\nSUMMARY:Zahnarzt\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n')"
    hat "und wieder gelesen" Zahnarzt "$(dav "$ich" $oben/calendar/t.ics)"
    gleich "Fremde Kalender bleiben zu" 403 "$(panel mail dav.test zwei "Kennwort-$kw" >/dev/null; dav "zwei@dav.test:Kennwort-$kw" $oben/calendar/t.ics -o /dev/null -w '%{http_code}')"

    echo "== Mailingliste"
    hat "Liste angelegt" gespeichert "$(panel liste team@dav.test kal@dav.test 'kal@dav.test, zwei@dav.test')"
    echo '<?php echo mail("team@dav.test", $_GET["t"], "Hallo alle", "From: " . $_GET["von"], "-f" . $_GET["von"]) ? "weg" : "nein";' > "$rb/liste.php"; chown "$(panel site b.test konto)" "$rb/liste.php"
    gleich "Mail an die Liste" weg "$(seite b.test '/liste.php?t=AnAlle&von=zwei@dav.test')"
    warte 30 "grep -rqs AnAlle /var/vmail/dav.test/zwei && grep -rqs AnAlle /var/vmail/dav.test/kal" && ok "Beide Mitglieder haben sie" || nein "Liste verteilt nicht" "$(postqueue -p; journalctl -t postfix/pipe -t postfix/lmtp -t postfix/smtpd -n 20 --no-pager)"
    m="$(grep -rlis --exclude="dovecot*" AnAlle /var/vmail/dav.test/zwei | head -n 1)"; hat "mit der Unterschrift der Domain" 'd=dav.test' "$(grep -i -A3 '^DKIM-Signature' "$m" || { sed '/^$/q' "$m"; journalctl -t opendkim -t postfix/cleanup -t postfix/pickup -n 14 --no-pager; postconf non_smtpd_milters; } | sed 's/d=dav/D=dav/g')"
    seite b.test '/liste.php?t=Fremd&von=fremd@b.test' >/dev/null; sleep 5
    grep -rqs 'Hallo alle' /var/vmail/dav.test/kal && ! grep -rlis '^Subject: Fremd' /var/vmail/dav.test/zwei | grep -q . && ok "Fremde kommen nicht durch" || nein "Fremde schreiben an die Liste"

    echo "== HTTPS von selbst"
    warte 150 "panel site a.test auto_ssl_note | grep -q '|'"
    hat "Der Planer hat nachgesehen" "|a.test|" "$(panel site a.test auto_ssl_note)"

    echo "== FTP und SFTP"
    warte 60 "[ -s /etc/proftpd/conf.d/sernuvio.conf ]"
    f="$(panel ftp a.test dateien "Ftp-$kw")"; [[ "$f" =~ ^[0-9]+$ ]] && ok "Zugang angelegt" || nein "Zugang" "$f"
    proftpd -t >/tmp/pt 2>&1 && ok "ProFTPD nimmt die Konfiguration an" || nein "proftpd -t" "$(cat /tmp/pt)"
    command -v lftp >/dev/null || apt-get install -y -q lftp >/dev/null 2>&1
    echo hochgeladen > /tmp/hoch.txt
    l="$(timeout 60 lftp -u "dateien@a.test,Ftp-$kw" -e 'set ssl:verify-certificate no; set ftp:ssl-force true; set net:max-retries 1; put /tmp/hoch.txt; ls; bye' ftp://127.0.0.1 2>&1)"
    hat "Hochladen über FTP mit TLS" hoch.txt "$l"
    gleich "Datei gehört der Webseite" "$ka" "$(stat -c %U "$ra/hoch.txt" 2>&1)"
    timeout 20 curl -sS -u "dateien@a.test:Ftp-$kw" ftp://127.0.0.1/ >/dev/null 2>&1 && nein "FTP ohne Verschlüsselung geht" || ok "FTP ohne Verschlüsselung abgelehnt"
    l="$(timeout 60 lftp -u "dateien@a.test,Ftp-$kw" -e 'set sftp:auto-confirm yes; set net:max-retries 1; ls; cat hoch.txt; ls /etc/passwd; bye' sftp://127.0.0.1:2222 2>&1)"
    hat "SFTP" hochgeladen "$l"
    case "$l" in *root:*) nein "SFTP kommt aus dem Ordner heraus" "$l" ;; *) ok "SFTP bleibt im Ordner" ;; esac

    echo "== Hochgeladene Dateien im Dateimanager"
    printf 'vorher' | runuser -u "$ka" -- tee "$ra/seite.html" >/dev/null; chmod 0644 "$ra/seite.html"; printf 'zu' | runuser -u "$ka" -- tee "$ra/zu.html" >/dev/null; chmod 0600 "$ra/zu.html"
    u="/websites/$(panel site a.test id)/files"; hat "Editor statt fertiger Seite" "<textarea" "$(curl -ks -b "$k" "https://127.0.0.1:8443$u/edit?path=seite.html")"; form "$u/save" path=seite.html content=nachher >/dev/null
    gleich "HTML-Datei aus SFTP bearbeitet" nachher "$(cat "$ra/seite.html")"
    hat "und wird ausgeliefert" nachher "$(seite a.test /seite.html)"
    install -d -o "$ka" -g "$ka" -m 0755 "$ra/fest"; printf 'vorher' | runuser -u "$ka" -- tee "$ra/fest/x.html" >/dev/null; chmod 0755 "$ra/fest"
    form "$u/repair" path= >/dev/null; case "$(stat -c %A "$ra/fest")" in d???rw*) ok "Schreibrechte setzen" ;; *) nein "Schreibrechte setzen" "$(ls -la "$ra/fest"; meldung "$u")" ;; esac
    gleich "Private Datei bleibt zu" 600 "$(stat -c %a "$ra/zu.html")"

    echo "== Webmail im Aussehen des Panels"
    hat "Farben im Webmail" 'var(--sv-brand)' "$(curl -ks "https://127.0.0.1:8443/webmail/static.php/skins/elastic/styles/styles.min.css" | head -c 200000)"
    gleich "Farben des Themes" 200 "$(curl -ks -o /dev/null -w '%{http_code}' https://127.0.0.1:8443/webmail-theme.css)"

    echo "== Domain ändern"
    anlegen alt.test; inhalt alt.test drei; ko="$(panel site alt.test konto)"
    u="$(panel umbenennen alt.test neu.test)"
    hat "neu.test antwortet" 'Inhalt von alt.test' "$(seite neu.test)"
    gleich "Konto bleibt" "$ko" "$(panel site neu.test konto)"; [ "$(panel site neu.test id)" -gt 0 ] 2>/dev/null || nein "Umbenennen" "$u"
    gleich "PHP läuft weiter" "$(id -u "$ko")" "$(seite neu.test /wer.php | awk '{print $NF}')"

    echo "== Wohin die Ressourcen gehen"
    hat "sernuvio-usage über sudo" '"mail":{"dev"' "$(runuser -u sernuvio -- sudo -n /usr/local/sbin/sernuvio-usage 2>&1)"
    runuser -u sernuvio -- sudo -n /usr/local/sbin/sernuvio-usage /etc >/dev/null 2>&1 && nein "sernuvio-usage nimmt Argumente an" || ok "sernuvio-usage ohne Argumente"
    (cd "$p" && runuser -u sernuvio -- php bin/monitor.php --flow); hat "Stand des Platzes" '"areas"' "$(cat "$p/storage/monitor/flow-disk.json" 2>&1)"
    s="$(cd "$p" && runuser -u sernuvio -- php -r 'require "vendor/autoload.php"; Sernuvio\Core\App::init(getcwd()); Sernuvio\Core\ResourceFlow::measureLoad(); $m = (new Sernuvio\Core\MonitorManager())->metrics()->memory(); foreach (Sernuvio\Core\ResourceFlow::views(["mem_used" => $m["used"], "disk_used" => 9e10]) as $k => $v) { echo $k, ":", implode(",", array_map(fn ($g) => $g["key"] . "=" . (int) ($g["value"] / 1048576), $v["groups"])), "\n"; }' 2>&1)"
    case "$s" in *disk:*websites=*memory:*databases=*) ok "Flussbild: $(tr '\n' ' ' <<<"$s")" ;; *) nein "Flussbild" "$s" ;; esac

    echo "== Sicherung"
    panel sichern "$ueber/ablage" > "$ueber/wiederherstellung.json"
    grep -q '"password"' "$ueber/wiederherstellung.json" && ok "Ziel angelegt, Wiederherstellungsdatei da" || nein "Ziel" "$(cat "$ueber/wiederherstellung.json")"
    # Der Planer sichert von selbst, sobald ein Ziel da ist
    for _ in $(seq 1 24); do s="$(sernuvio-serverbackup --run 2>&1)"; case "$s" in *"läuft schon"*) sleep 5 ;; *) break ;; esac; done; hat "Gesichert mit restic" Gesichert "$s"
    # Nach der Sicherung: diese Webseite gibt es auf dem zweiten Server nur durch den Umzug
    echo "== Webseite packen"
    anlegen umzug.test; inhalt umzug.test vier
    hat "Paket" archive.tar.gz "$(panel packen umzug.test "$ueber/paket")"
    echo "$kw" > "$ueber/kennwort"
    echo "== Löschen"
    kb="$(panel site b.test konto)"; panel loeschen b.test > /tmp/loe
    id "$kb" >/dev/null 2>&1 && nein "Konto von b.test noch da" "$(cat /tmp/loe)" || ok "Konto weg"
    runuser -u postgres -- psql -Atc "SELECT datname FROM pg_database; SELECT rolname FROM pg_roles" | grep -q pgzwei && nein "PostgreSQL von b.test noch da" || ok "PostgreSQL weg"
    [ -e "$rb" ] && nein "Dateien von b.test noch da" "$(cat /tmp/loe)" || ok "Dateien weg"
    mysql -N -e "SHOW DATABASES LIKE 'sv\\_zwei'" | grep -q . && nein "Datenbank noch da" || ok "Datenbank weg"
else
    chown -R root:root "$ueber/ablage"; chown -R sernuvio:sernuvio "$ueber/paket"; chmod 0711 "$ueber"
    alt="$(cat "$ueber/kennwort")"
    echo "== Wiederherstellen"
    w="$(sernuvio-serverbackup --restore="$ueber/wiederherstellung.json" --yes 2>&1)"; code=$?
    [ $code = 0 ] && ok "Wiederhergestellt" || nein "Wiederherstellung ($code)" "$w"
    echo "$w" | tail -n 25
    anmelden "$alt"
    for d in a.test b.test neu.test; do
        n=$d; [ $d = neu.test ] && n=alt.test
        hat "$d antwortet" "Inhalt von $n" "$(seite $d)"
        gleich "$d: PHP als eigenes Konto" "$(id -u "$(panel site $d konto)" 2>&1)" "$(seite $d /wer.php | awk '{print $NF}')"
    done
    gleich "PostgreSQL samt Umlaut" 'Größe pg' "$(seite a.test /pg.php)"
    gleich "Datenbank samt Umlaut" 'Größe eins' "$(mysql --default-character-set=utf8mb4 -N -e 'SELECT w FROM sv_eins.t' 2>&1)"
    grep -rqs 'Test eins0' /var/vmail/a.test/post && ok "Mails sind da" || nein "Mails fehlen" "$(ls -laR /var/vmail 2>&1 | head -n 20)"
    doveadm auth test post@a.test "$(cat "$ueber/postfach")" >/tmp/da 2>&1 && ok "Postfach nimmt das alte Kennwort" || nein "Anmeldung am Postfach" "$(cat /tmp/da)"
    webtest >/dev/null 2>&1 && ok "$web nimmt die Konfiguration an" || nein "$web" "$(webtest 2>&1)"
    echo "== Umgezogene Webseite"
    anlegen umzug.test
    hat "Auspacken" '[' "$(panel auspacken umzug.test "$ueber/paket")"
    hat "umzug.test antwortet" 'Inhalt von umzug.test' "$(seite umzug.test)"
    gleich "PHP als eigenes Konto" "$(id -u "$(panel site umzug.test konto)")" "$(seite umzug.test /wer.php | awk '{print $NF}')"
    gleich "Datenbank" 'Größe vier' "$(mysql --default-character-set=utf8mb4 -N -e 'SELECT w FROM sv_vier.t' 2>&1)"
fi
if [ "$rolle" = zweiter ]; then
    echo "== Virtuelle Maschinen"
    u="$(sernuvio-vm --setup --size=10 2>&1)" && ok "Virtuelle Maschinen eingerichtet" || nein "Virtuelle Maschinen" "$u"
    hat "Helfer sieht Incus" '"responding":true' "$(runuser -u sernuvio -- env 'SERNUVIO_VM={"action":"status"}' sudo -n /usr/local/sbin/sernuvio-vm 2>&1)"
    echo "== Eigene Docker-Container"
    form /containers/setup > /dev/null
    warte 240 "curl -ks -b '$k' https://127.0.0.1:8443/containers | grep -q 'href=\"/containers/new\"'" && ok "Docker per Knopf eingerichtet" || nein "Docker einrichten" "$(meldung /containers; tail -n 20 storage/update-jobs/*.log)"
    ct() { curl -s --max-time 5 "http://127.0.0.1:$1/${2:-}"; }
    container() { form "$1" name=shop "image=$2" "ports=$3" volumes=/usr/share/nginx/html "env=GRUSS=Hallo Welt" memory=128 cpus=0.5 autostart=1 group=laden; }
    hat "Container angelegt" /containers/1 "$(von=/containers/new container /containers nginx:stable-alpine 8090:80)"
    warte 120 "ct 8090 | grep -q 'Welcome to nginx'" && ok "Container antwortet" || nein "Container antwortet nicht" "$(meldung /containers/1; cat /var/lib/sernuvio/containers/1.job; docker ps -a; docker logs svc-1 2>&1 | tail)"
    gleich "Umgebung samt Leerzeichen" 'Hallo Welt' "$(docker exec svc-1 printenv GRUSS 2>&1)"
    gleich "keine Sonderrechte, kein Ordner des Servers" 'false volume' "$(docker inspect -f '{{.HostConfig.Privileged}}{{range .Mounts}} {{.Type}}{{end}}' svc-1 2>&1)"
    docker exec svc-1 sh -c 'echo bleibt > /usr/share/nginx/html/x.txt'
    container /containers/1 nginx:stable-alpine 127.0.0.1:8091:80 > /dev/null
    warte 90 "ct 8091 x.txt | grep -q bleibt" && ok "geändert, Daten geblieben" || nein "Ändern" "$(meldung /containers/1; cat /var/lib/sernuvio/containers/1.job; docker ps -a)"
    container /containers/1 nginx:gibt-es-nicht-4711 127.0.0.1:8092:80 > /dev/null
    warte 60 "grep -q failed /var/lib/sernuvio/containers/1.job"; hat "falsches Image: alte Fassung läuft weiter" bleibt "$(ct 8091 x.txt)"
    form /containers/1/power action=stop > /dev/null; gleich "gestoppt" exited "$(docker inspect -f '{{.State.Status}}' svc-1 2>&1)"
    form /containers/1/delete confirm=shop > /dev/null; gleich "gelöscht samt Daten" '' "$(docker ps -aq --filter name=svc-; docker volume ls -q --filter name=svc1-)"
fi
echo "== Prüfung des Panels"
ps -eo rss,comm --sort=-rss | head -n 12
php bin/doctor.php || true
journalctl --since '-60 min' --no-pager 2>/dev/null | grep -iE 'PHP (Warning|Fatal|Notice|Deprecated)' | sort | uniq -c | sort -rn | head -n 10
rm -f "$k"
echo "$gut in Ordnung, $schlecht Fehler"
[ $schlecht = 0 ]
