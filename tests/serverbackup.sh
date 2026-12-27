#!/usr/bin/env bash
# Prüft deploy/sernuvio-serverbackup: sichern, dann auf einem „neuen Server“ zurückspielen, mit nachgebautem restic.
# Braucht kein root, kein Netz und ändert nichts am System: bash tests/serverbackup.sh
set -u
hier="$(cd "$(dirname "$0")/.." && pwd)"
t="$(mktemp -d)"; t="$(cd "$t" && pwd -P)"; trap 'rm -rf "$t"' EXIT
mkdir -p "$t/ablage"
server() { # Ordner, Domain oder leer
    local r="$1"
    mkdir -p "$r"/bin "$r/etc/sernuvio" "$r"/etc/powerdns/pdns.d "$r/opt/sernuvio"/{storage/login-server,config,bin} "$r"/var/{www/vhosts,vmail,lib/sernuvio,lib/powerdns} "$r/etc/php/8.4" "$r/srv" "$r/mnt"
    ln -s "$t/ablage" "$r/mnt/backup"
    printf 'Projekt: /opt/sernuvio\nWebserver: nginx, Benutzer: www-data\nOberflaeche: sernuvio:sernuvio\n' > "$r/etc/sernuvio/installed"
    echo 'document_root_base = /var/www/vhosts' > "$r/etc/sernuvio/apply.conf"; echo www-data > "$r/etc/sernuvio/web-user"
    echo 'gsqlite3-database=/var/lib/powerdns/pdns.sqlite3' > "$r/etc/powerdns/pdns.d/sernuvio.conf"
    php -r '$d = new PDO("sqlite:$argv[1]/opt/sernuvio/storage/sernuvio.sqlite"); $d->exec("CREATE TABLE websites (id INTEGER PRIMARY KEY, domain TEXT, document_root TEXT, hosting_server_id INTEGER NULL)");
        foreach (array_slice($argv, 2) as $z) { [$dom, $root] = explode("=", $z); $d->prepare("INSERT INTO websites (domain, document_root) VALUES (?, ?)")->execute([$dom, $root]); }
        (new PDO("sqlite:$argv[1]/var/lib/powerdns/pdns.sqlite3"))->exec("CREATE TABLE domains (name TEXT)");' "$@"
    echo '<?php echo "migriert\n";' > "$r/opt/sernuvio/bin/migrate.php"
    echo '<?php echo "Datenbank shop\n"; copy($argv[1] . "/mysql/shop.sql", dirname(__DIR__) . "/eingespielt.sql"); echo "OFFEN Etwas von Hand\n";' > "$r/opt/sernuvio/bin/server-restore.php"
    stub() { { echo '#!/bin/bash'; echo "r='$r'; t='$t'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
    for b in rm; do ln -s "$(command -v "$b")" "$r/bin/$b"; done
    # -T und --no-preserve gibt es nur unter Linux
    stub cp <<'S'
ganz=0; a=(); for x in "$@"; do case "$x" in -T) ganz=1 ;; --no-preserve=*|--) ;; *) a+=("$x") ;; esac; done
if [ $ganz = 1 ] && [ -d "${a[1]}" ]; then mkdir -p "${a[2]}"; exec /bin/cp "${a[0]}" "${a[1]}/." "${a[2]}/"; fi
exec /bin/cp "${a[@]}"
S
    stub systemctl <<<'exit 1'
    stub apt-get <<<'[ "$1" != install ] || ln -sf "$r/restic" "$r/bin/restic"'
    stub systemd-run <<'S'
while [ "${1#-}" != "$1" ]; do [ "$1" != --no-block ] || { echo gestartet > "$r/lauf"; exit; }; shift; done; exec "$r/bin/$1" "${@:2}"
S
    stub ssh-keygen <<'S'
echo privat > "${!#}"; echo 'ssh-ed25519 AAAA sernuvio-sicherung' > "${!#}.pub"
S
    stub ssh-keyscan <<<'echo "$8 ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIGZha2VmYWtlZmFrZWZha2VmYWtlZmFrZWZha2VmYWtlZmFr"'
    stub mysql <<<'[ ! -e "$r/mysql-weg" ] || { echo "Access denied"; exit 1; }; printf "mysql\nsys\nshop\nkaputt\n"'
    stub mysqldump <<'S'
n="${!#}"; if [ "$n" = kaputt ]; then [ -e "$r/heil" ] || { echo "Got error" >&2; exit 2; }; fi
echo "-- Daten von $n"; echo "-- Dump completed on heute"
S
    stub restic <<'S'
[ "$1" != -o ] || { echo "$2" > "$r/sftp"; shift 2; }
p="$r$RESTIC_REPOSITORY"; case "$RESTIC_REPOSITORY" in s3:*|sftp:*) p="$t/ablage" ;; esac
befehl="$1"; shift
case "$befehl" in
    cat) [ -e "$p/config" ] && [ "$(cat "$p/config")" = "$RESTIC_PASSWORD" ] ;;
    init) [ ! -e "$p/config" ] || { echo 'Fatal: config file already exists'; exit 1; }; printf %s "$RESTIC_PASSWORD" > "$p/config" ;;
    backup) while [ "$1" != -- ]; do shift; done; shift; id="$(printf 'abcdef%02d' $(($(ls "$p" | grep -c abcdef)+1)))"
        for q in "$@"; do mkdir -p "$p/$id${q#$r}"; /bin/cp -a "$q/." "$p/$id${q#$r}/"; done; echo 'Added to the repository: 12.3 MiB (4 MiB stored)' ;;
    snapshots) [ "$(cat "$p/config" 2>/dev/null)" = "$RESTIC_PASSWORD" ] || { echo 'wrong password'; exit 1; }
        n=0; printf '['; for d in "$p"/abcdef*; do [ -d "$d" ] || continue; [ $n = 0 ] || printf ,; n=$((n+1)); printf '{"short_id":"%s","time":"2026-12-0%dT02:00:00Z"}' "$(basename "$d")" $n; done; printf ']' ;;
    restore) id="$1"; [ -e "$p/$id${5#$r}" ] || exit 0; mkdir -p "$3$5"; /bin/cp -a "$p/$id${5#$r}/." "$3$5/" ;;
    check) [ ! -e "$r/defekt" ] || { echo 'pack damaged'; exit 1; } ;;
esac
S
    mv "$r/bin/restic" "$r/restic"
}
gut=0; schlecht=0
pruefe() { if [ "$2" = "$3" ]; then gut=$((gut+1)); else schlecht=$((schlecht+1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$2" "$3"; fi; }
enthaelt() { case "$3" in *"$2"*) gut=$((gut+1));; *) schlecht=$((schlecht+1)); printf 'FEHLER %s\n  fehlt: %s\n  in: %s\n' "$1" "$2" "$3";; esac; }
hb() { SERNUVIO_SERVERBACKUP_TEST="$r" php "$hier/deploy/sernuvio-serverbackup" "$@" 2>&1; }
auftrag() { printf '%s' "$1" | hb; }
feld() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = $d[$k] ?? null; } echo is_bool($d) ? var_export($d, true) : (is_array($d) ? json_encode($d) : $d);' "$1"; }
stand() { auftrag '{"action":"status"}' | feld "$1"; }
speichern() { auftrag "{\"action\":\"save\",\"target\":$1,\"hour\":2,\"daily\":7,\"weekly\":4,\"monthly\":0,\"enabled\":true}"; }

r="$t/alt"; server "$r" a.test=/var/www/vhosts/a.test/httpdocs b.test=/srv/b c.test=/root/c
mkdir -p "$r"/var/www/vhosts/a.test/httpdocs "$r/srv/b" "$r/var/vmail/a.test/info"; echo hallo > "$r/var/www/vhosts/a.test/httpdocs/index.php"; echo b > "$r/srv/b/x"; echo mail > "$r/var/vmail/a.test/info/1"
echo altes-geheimnis > "$r/etc/sernuvio/secret"; echo '{"ipv4":"203.0.113.1"}' > "$r/etc/sernuvio/dns.json"; echo '<?php return [];' > "$r/opt/sernuvio/config/app.php"; echo k > "$r/opt/sernuvio/storage/login-server/key.pem"
pruefe 'nicht eingerichtet' false "$(stand configured)"
pruefe 'Lauf ohne Ziel' not_configured "$(auftrag '{"action":"run"}' | feld error)"
for fall in 'target_place {"type":"local","path":"/var/www/backup"}' 'target_place {"type":"local","path":"/etc/x"}' 'target_path {"type":"local","path":"/mnt/../etc"}' 'target_missing {"type":"local","path":"/mnt/fehlt"}' 'target_type {"type":"ftp"}' \
    'target_host {"type":"sftp","host":"-oProxyCommand=x","port":22,"user":"u","path":"p","hostkey":"x"}' 'target_user {"type":"sftp","host":"h.test","port":22,"user":"-x","path":"p","hostkey":"x"}' 'target_hostkey {"type":"sftp","host":"h.test","port":22,"user":"u","path":"p","hostkey":"falsch"}' \
    'target_secret {"type":"s3","endpoint":"s3.test","path":"eimer","region":"eu","key_id":"ABCD","secret":""}'; do
    pruefe "abgelehnt: $fall" "${fall%% *}" "$(speichern "${fall#* }" | feld error)"
done
pruefe 'Ziel gespeichert' true "$(speichern '{"type":"local","path":"/mnt/backup"}' | feld ok)"
kennung="$(stand recovery_id)"; pruefe 'Kennung' 16 "${#kennung}"
pruefe 'Kennwort steht nie im Stand' '' "$(auftrag '{"action":"status"}' | grep -F "$(cat "$t/ablage/config")")"
pruefe 'Start aus dem Panel' true "$(auftrag '{"action":"run"}' | feld ok)"; pruefe 'als eigene Einheit' gestartet "$(cat "$r/lauf")"

enthaelt 'eine kaputte Datenbank fällt auf' 'ohne diese Datenbanken: kaputt' "$(hb --run)"
pruefe 'Stand: fehlgeschlagen' failed "$(stand run.state)"
touch "$r/heil"
enthaelt 'gesichert' 'Gesichert.' "$(hb --run)"
s="$(auftrag '{"action":"status"}')"
pruefe 'Stand: gut' ok "$(feld run.state <<< "$s")"; pruefe 'übertragen' '12.3 MiB' "$(feld run.added <<< "$s")"; pruefe 'zwei Stände' abcdef02 "$(feld run.snapshots.0.id <<< "$s")"
enthaelt 'ungewöhnlicher Ordner gemeldet' 'c.test ausgelassen' "$(feld run.warnings <<< "$s")"
pruefe 'Klartext aufgeräumt' nein "$([ -e "$r/var/lib/sernuvio/serverbackup/stage" ] && echo ja || echo nein)"
b="$t/ablage/abcdef02"; pruefe 'Webseite' hallo "$(cat "$b/var/www/vhosts/a.test/httpdocs/index.php")"; pruefe 'Webseite woanders' b "$(cat "$b/srv/b/x")"
enthaelt 'aufräumen' 'forget --tag sernuvio --group-by tags --keep-daily 7 --prune --keep-weekly 4' "$(cat "$r/aufrufe")"
touch "$r/mysql-weg"; enthaelt 'ohne Zugang zur Datenbank keine Sicherung' 'Access denied' "$(hb --run)"; rm "$r/mysql-weg"
rm "$r/mnt/backup"; enthaelt 'Platte nicht eingehängt' 'eingehängt' "$(hb --run)"; ln -s "$t/ablage" "$r/mnt/backup"
hb --recovery > "$t/datei.json"; pruefe 'Datei enthält das Kennwort' "$(cat "$t/ablage/config")" "$(feld password < "$t/datei.json")"

r="$t/voll"; server "$r" x.test=/var/www/vhosts/x
enthaelt 'nicht auf einen benutzten Server' 'schon Webseiten' "$(hb --restore="$t/datei.json" --yes)"
r="$t/neu"; server "$r"; echo neues-geheimnis > "$r/etc/sernuvio/secret"; echo '{"ipv4":"203.0.113.9"}' > "$r/etc/sernuvio/dns.json"; echo mysql-neu > "$r/etc/sernuvio/mysql.json"
enthaelt 'keine passende Datei' 'keine Wiederherstellungsdatei' "$(hb --restore="$r/etc/sernuvio/dns.json" --yes)"
enthaelt 'unbekannter Stand' 'Diesen Stand gibt es nicht' "$(hb --restore="$t/datei.json" --snapshot=ffffffff --yes)"
enthaelt 'Rückfrage' 'Abgebrochen' "$(echo nein | hb --restore="$t/datei.json")"
pruefe 'bis dahin unverändert' neues-geheimnis "$(cat "$r/etc/sernuvio/secret")"
a="$(hb --restore="$t/datei.json" --yes)"
enthaelt 'fertig' 'Zurückgespielt' "$a"
pruefe 'Schlüssel des Panels' altes-geheimnis "$(cat "$r/etc/sernuvio/secret")"
pruefe 'Datenbankzugang des neuen Servers bleibt' mysql-neu "$(cat "$r/etc/sernuvio/mysql.json")"
pruefe 'Panel-Datenbank' 3 "$(php -r 'echo (new PDO("sqlite:$argv[1]"))->query("SELECT COUNT(*) FROM websites")->fetchColumn();' "$r/opt/sernuvio/storage/sernuvio.sqlite")"
pruefe 'voriger Stand liegt daneben' ja "$([ -e "$r/opt/sernuvio/storage/sernuvio.sqlite.vor-wiederherstellung" ] && echo ja)"
pruefe 'Dateien' hallo "$(cat "$r/ziel$r/var/www/vhosts/a.test/httpdocs/index.php" 2>/dev/null)"
enthaelt 'Datenbankabzug übergeben' '-- Daten von shop' "$(cat "$r/opt/sernuvio/eingespielt.sql")"
enthaelt 'Offenes wird gesammelt' '- Etwas von Hand' "$a"; enthaelt 'andere Adresse' '203.0.113.1' "$a"
pruefe 'Schlüssel des Anmeldedienstes' k "$(cat "$r/opt/sernuvio/storage/login-server/key.pem")"
pruefe 'sichert auf dasselbe Ziel weiter' "$kennung" "$(stand recovery_id)"

pruefe 'SSH-Schlüssel' 'ssh-ed25519 AAAA sernuvio-sicherung' "$(auftrag '{"action":"key"}' | feld public_key)"
sc="$(auftrag '{"action":"scan","host":"h.test","port":23}')"; enthaelt 'Fingerabdruck' 'SHA256:' "$(feld fingerprint <<< "$sc")"
hk="$(feld hostkey <<< "$sc")"; ziel='{"type":"sftp","host":"h.test","port":23,"user":"u1","path":"sicherung","hostkey":"'$hk'"}'
pruefe 'SFTP' true "$(speichern "$ziel" | feld ok)"
enthaelt 'Port und Schlüssel' '-p 23 -o BatchMode=yes' "$(cat "$r/sftp")"; enthaelt 'Host-Schlüssel mit Port' '[h.test]:23 ssh-ed25519' "$(cat "$r/etc/sernuvio/serverbackup-known_hosts")"
pruefe 'neues Ziel, neue Datei nötig' ja "$([ "$(stand recovery_id)" != "$kennung" ] && echo ja)"
s3() { printf '{"type":"s3","endpoint":"s3.test","path":"eimer/srv","region":"eu-1","key_id":"%s","secret":"%s"}' "$1" "${2-}"; }
ziel="$(s3 ABCD geheim-geheim)"; pruefe 'S3' true "$(speichern "$ziel" | feld ok)"
ziel="$(s3 ABCD)"; pruefe 'leeres Geheimnis behält das alte' true "$(speichern "$ziel" | feld ok)"
ziel="$(s3 ANDERE)"; pruefe 'aber nicht für eine andere Kennung' target_secret "$(speichern "$ziel" | feld error)"
pruefe 'Geheimnis steht nie im Stand' '' "$(auftrag '{"action":"status"}' | grep geheim-geheim)"
echo "$gut geprüft, $schlecht Fehler."; [ "$schlecht" -eq 0 ]
