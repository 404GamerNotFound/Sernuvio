#!/usr/bin/env bash
# Prüft deploy/sernuvio-ftp mit nachgebauten Befehlen in einem Wegwerfordner.
# Braucht kein root, kein Netz und ändert nichts am System: bash tests/ftp.sh
set -u
. "$(cd "$(dirname "$0")/.." && pwd)"/deploy/lang.sh; sprache_waehlen de; export SV_LANG; export -f txt   # geprüft werden die deutschen Meldungen
hier="$(cd "$(dirname "$0")/.." && pwd)"
r="$(mktemp -d)"; r="$(cd "$r" && pwd -P)"; trap 'rm -rf "$r"' EXIT
mkdir -p "$r"/{bin,run,proc/net} "$r"/etc/{sernuvio/panel,fail2ban/jail.d} "$r"/var/{lib/sernuvio,log/proftpd} "$r"/var/www/vhosts/{a.test/httpdocs/sub,b.test/releases/1}
ln -s "$r/var/www/vhosts/b.test/releases/1" "$r/var/www/vhosts/b.test/current"
ln -s /etc "$r/var/www/vhosts/a.test/httpdocs/raus"
echo 'document_root_base = /var/www/vhosts' > "$r/etc/sernuvio/apply.conf"; echo www-data > "$r/etc/sernuvio/web-user"
echo cert > "$r/etc/sernuvio/panel/cert.pem"; echo key > "$r/etc/sernuvio/panel/key.pem"; touch "$r/var/log/proftpd/proftpd.log"
stub() { { echo '#!/bin/bash'; echo "r='$r'; echo \"$1 \$*\" >> '$r/aufrufe'"; cat; } > "$r/bin/$1"; chmod +x "$r/bin/$1"; }
stub apt-get <<<'[ "$1" != install ] || mkdir -p "$r/etc/proftpd"'
stub ssh-keygen <<'S'
[ "$1" = -l ] && { echo '3072 SHA256:abc123 x (RSA)'; exit; }
echo privat > "${!#}"; echo oeffentlich > "${!#}.pub"
S
stub ss <<<'cat "$r/lauscht" 2>/dev/null'
stub proftpd <<<'[ ! -e "$r/falsch" ] || { echo "Fatal: unknown directive"; exit 1; }'
stub ufw <<<'echo "Status: active"'
stub fail2ban-client </dev/null
stub ftpwho </dev/null
stub pkill </dev/null
stub systemd-run <<<'exit 0'
stub systemctl <<'S'
case "$1" in is-active) [ "$3" = proftpd ] && [ -e "$r/an" ] ;; restart) touch "$r/an" ;; *) true ;; esac
S
gut=0; schlecht=0
pruefe() { if [ "$2" = "$3" ]; then gut=$((gut+1)); else schlecht=$((schlecht+1)); printf 'FEHLER %s\n  erwartet: %s\n  bekommen: %s\n' "$1" "$2" "$3"; fi; }
enthaelt() { case "$3" in *"$2"*) gut=$((gut+1));; *) schlecht=$((schlecht+1)); printf 'FEHLER %s\n  fehlt: %s\n  in: %s\n' "$1" "$2" "$3";; esac; }
ftp() { SERNUVIO_FTP_TEST="$r" php "$hier/deploy/sernuvio-ftp" "$@" 2>&1; }
auftrag() { printf '%s' "$1" | ftp; }
feld() { php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (explode(".", $argv[1]) as $k) { $d = $d[$k] ?? null; } echo is_bool($d) ? var_export($d, true) : (is_array($d) ? json_encode($d) : $d);' "$1"; }
H="\$6\$abcdefgh\$$(printf 'x%.0s' {1..86})"
konto() { printf '{"name":"%s","id":%s,"domain":"%s","root":"%s","sub":"%s","hash":"%s"}' "$1" "$2" "$3" "$4" "$5" "${6:-$H}"; }
liste() { local IFS=,; auftrag "{\"action\":\"apply\",\"accounts\":[$*]}"; }

pruefe 'ohne Einrichtung' not_installed "$(liste | feld error)"
pruefe 'Stand vorher' false "$(auftrag '{"action":"status"}' | feld installed)"
echo 'LISTEN 0 32 0.0.0.0:21 0.0.0.0:* users:(("vsftpd",pid=1,fd=3))' > "$r/lauscht"
enthaelt 'fremder FTP-Dienst bleibt' 'vsftpd' "$(ftp --setup)"
pruefe 'Grund steht im Stand' failed "$(auftrag '{"action":"status"}' | feld setup.state)"
rm "$r/lauscht"; touch "$r/falsch"
enthaelt 'abgelehnte Einstellungen' 'unknown directive' "$(ftp --setup)"
pruefe 'abgelehnte Datei ist weg' nein "$([ -e "$r/etc/proftpd/conf.d/sernuvio.conf" ] && echo ja || echo nein)"
rm "$r/falsch"
enthaelt 'eingerichtet' 'Fertig' "$(ftp --setup)"
schluessel="$(cat "$r/etc/sernuvio/ftp/host_rsa")"; ftp --setup >/dev/null
pruefe 'Host-Schlüssel nur einmal' 1 "$(grep -c 'ssh-keygen -q' "$r/aufrufe")"
c="$(cat "$r/etc/proftpd/conf.d/sernuvio.conf")"
for zeile in 'TLSRequired on' 'RootLogin off' 'DefaultRoot ~' 'AllowChrootSymlinks off' 'AuthOrder mod_auth_file.c' 'SFTPAuthMethods password' 'Port 2222' 'PassivePorts 40000 40100'; do enthaelt "Einstellung $zeile" "$zeile" "$c"; done
pruefe 'ohne IPv6 nur IPv4' '<VirtualHost 0.0.0.0>' "$(grep VirtualHost "$r/etc/proftpd/conf.d/sernuvio.conf" | head -1)"
enthaelt 'Firewall' 'ufw allow 40000:40100/tcp' "$(cat "$r/aufrufe")"
enthaelt 'Fail2ban' '[proftpd]' "$(cat "$r/etc/fail2ban/jail.d/sernuvio-ftp.conf")"
s="$(auftrag '{"action":"status"}')"
pruefe 'läuft' true "$(feld running <<< "$s")"; pruefe 'Fingerabdruck' 'SHA256:abc123' "$(feld fingerprint <<< "$s")"

A=/var/www/vhosts/a.test/httpdocs; B=/var/www/vhosts/b.test/current
a="$(liste "$(konto web@a.test 1 a.test $A '')" "$(konto nur@a.test 1 a.test $A sub)" "$(konto neu@b.test 2 b.test $B '')" "$(konto weg@a.test 1 a.test $A fehlt)" "$(konto link@a.test 1 a.test $A raus)")"
pruefe 'drei Konten' 3 "$(feld count <<< "$a")"
pruefe 'fehlender Ordner und Verknüpfung nach außen' '{"weg@a.test":"path","link@a.test":"path"}' "$(feld skipped <<< "$a")"
p="$(cat "$r/etc/proftpd/sernuvio.passwd")"
enthaelt 'ganzer Ordner' "web@a.test:$H:33:33:Sernuvio:$A:" "$p"
enthaelt 'Unterordner' ":$A/sub:" "$p"
enthaelt 'Release-Aufbau: darüber' ':/var/www/vhosts/b.test:' "$p"
pruefe 'niemand ist root' 0 "$(cut -d: -f3 <<< "$p" | grep -cx 0)"
J="svs_$(php -r 'echo substr(hash("sha256", "7:c.test"), 0, 20);')"; mkdir -p "$r/var/lib/sernuvio/site-jails/$J/site" "$r/var/lib/sernuvio/site-jails/svs_fremd/site"
enthaelt 'isolierte Webseite' "$J/site:" "$(liste "$(konto x@c.test 7 c.test "/var/lib/sernuvio/site-jails/$J/site" '')" >/dev/null; cat "$r/etc/proftpd/sernuvio.passwd")"
enthaelt 'offene Sitzung gelöschter Konten endet' 'pkill -f ^proftpd: web@a\.test - ' "$(cat "$r/aufrufe")"
for fall in "$(konto x@c.test 7 c.test /var/lib/sernuvio/site-jails/svs_fremd/site '')" "$(konto x@a.test 1 a.test /etc '')" "$(konto x@a.test 1 a.test /var/www/vhosts '')" "$(konto x@a.test 1 a.test /var/www '')"; do
    pruefe "Ordner gehört nicht dazu: $fall" 0 "$(liste "$fall" | feld count)"
done
for fall in "$(konto x@b.test 1 a.test $A '')" "$(konto 'x:y@a.test' 1 a.test $A '')" "$(konto x@a.test 1 a.test $A '../b')" "$(konto x@a.test 1 a.test '/var/www/vhosts/../../etc' '')" "$(konto x@a.test 1 a.test $A '' 'geheim')" "$(konto X@a.test 1 a.test $A '')"; do
    pruefe "abgelehnt: $fall" request "$(liste "$fall" | feld error)"
done
pruefe 'doppelter Name' request "$(liste "$(konto x@a.test 1 a.test $A '')" "$(konto x@a.test 1 a.test $A '')" | feld error)"
pruefe 'leere Liste' 0 "$(liste | feld count)"
pruefe 'unbekannt' request "$(auftrag '{"action":"shell"}' | feld error)"
echo "$gut geprüft, $schlecht Fehler."; [ "$schlecht" -eq 0 ]
