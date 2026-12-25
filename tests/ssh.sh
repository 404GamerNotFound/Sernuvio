#!/usr/bin/env bash
# Prüft deploy/sernuvio-ssh mit nachgebauten Systembefehlen (ufw, ss, ip, sshd …).
# Ändert nichts am System. Aufruf: bash tests/ssh.sh
# Mit --aufbau ORDNER wird nur die Umgebung angelegt (zum Ansehen der Oberfläche).
set -uo pipefail

hier="$(cd "$(dirname "$0")/.." && pwd)"
if [ "${1:-}" = --aufbau ]; then t="$2"; mkdir -p "$t"; else t="$(mktemp -d)"; trap 'rm -rf "$t"' EXIT; fi
mkdir -p "$t/bin" "$t/ssh.d"
sed -e "s#^MARKE=.*#MARKE=$t/marke#" -e "s#^PROBE=.*#PROBE=$t/probe#" -e "s#^VORHER=.*#VORHER=$t/vorher.conf#" \
    -e "s#^CRON=.*#CRON=$t/cron#" -e "s#^CRON_VPN=.*#CRON_VPN=$t/cron-vpn#" -e "s#^SSHD_ORDNER=.*#SSHD_ORDNER=$t/ssh.d#" -e "s#^SSHD_HAUPT=.*#SSHD_HAUPT=$t/sshd_config#" \
    -e "s#^HEIME=.*#HEIME=$t/home#" -e "s#^ROOT_HEIM=.*#ROOT_HEIM=$t/root#" -e "s#^KUNDEN=.*#KUNDEN=$t/kunden#" \
    -e "s#^UFW_VORGABE=.*#UFW_VORGABE=$t/ufw-vorgabe#" -e "s#^SPERRE=.*#SPERRE=$t/sperre#" -e "s#^ENTFERNT=.*#ENTFERNT=$t/entfernt#" \
    "$hier/deploy/sernuvio-ssh" > "$t/skript"
export T="$t"

nachbau() { printf '#!/usr/bin/env bash\nT="%s"\n%s\n' "$t" "$2" > "$t/bin/$1"; chmod +x "$t/bin/$1"; }
nachbau id '[ "$1" = -nG ] || { echo 0; exit; }; [ "$2" != tony ] || echo "tony sudo"'
nachbau getent 'printf "root:x:0:0::%s:/bin/bash\ntony:x:1000:1000::%s:/bin/bash\ngast:x:1001:1001::%s:/bin/sh\nsvs_x:x:1002:1002::/j:/usr/sbin/nologin\n" "$T/root" "$T/home/tony" "$T/home/gast"'
nachbau runuser 'echo "$2" >> "$T/als"; shift 3; exec "$@"'
nachbau passwd 'echo "$2 P 2026-01-01"'
command -v sha256sum >/dev/null || nachbau sha256sum 'exec shasum -a 256'
nachbau flock 'exit 0'
nachbau logger 'exit 0'
nachbau wg 'echo 51820'
nachbau journalctl 'cat "$T/journal" 2>/dev/null'
nachbau systemctl 'case "$*" in
    *is-enabled*) [ ! -f "$T/kein-autostart" ] ;;
    *is-active*cron*) [ ! -f "$T/kein-cron" ] ;;
    *reload*) echo x >> "$T/neu-geladen" ;;
esac'
nachbau sshd '[ -z "${ECHT:-}" ] || exec /usr/sbin/sshd -f "$T/sshd_config" "$@"
pw=yes; [ ! -f "$T/ssh.d/10-sernuvio.conf" ] || pw=no; [ ! -f "$T/andere-gewinnt" ] || pw=yes
[ "$1" != -t ] || exit 0
g=""; if [ -f "$T/ssh.d/11-sernuvio-vpn.conf" ]; then
    l="$(sed -n "s/.*laddr=\([^, ]*\).*/\1/p" <<<"$*")"
    grep -q "!$l\(,\|$\)" "$T/ssh.d/11-sernuvio-vpn.conf" || g="allowgroups sernuvio-sftp\n"
    [ ! -f "$T/andere-gruppe" ] || g="${g}allowgroups admins\n"
fi
[ -f "$T/kein-chroot" ] || case "$*" in *user=svs_*) g="${g}forcecommand internal-sftp -d /site\nchrootdirectory /j/%%u\n" ;; esac
printf "${g}port 22\npasswordauthentication $pw\nkbdinteractiveauthentication $pw\npermitrootlogin without-password\npubkeyauthentication yes\n"'
# Verbindungen: je Zeile "lokal gegen pid"
nachbau ss 'while read -r l g p; do printf "0 0 %s:22 %s:5000 users:((\"sshd\",pid=%s,fd=4))\n" "$l" "$g" "$p"; done < "$T/verbindungen"'
nachbau ps 'case "$2" in
    etimes=) cat "$T/alter" ;;
    args=) cat "$T/art" ;;
    *) exec /bin/ps "$@" ;;
esac'
nachbau ip 'case "$*" in
    *"type wireguard"*) [ -f "$T/kein-vpn" ] || echo "3: wg0: <POINTOPOINT,UP> mtu 1420" ;;
    *tailscale0*) exit 1 ;;
    *"-6 addr"*) [ ! -f "$T/hat-v6" ] || echo "2: eth0 inet6 2001:db8::1/64 scope global" ;;
    *"addr show"*) echo "2: eth0    inet 198.51.100.1/24 scope global"; [ -f "$T/keine-adresse" ] || echo "3: wg0    inet $(cat "$T/vpn-adresse")/24 scope global" ;;
    *"route get 10.8."*) echo "10.8.0.2 dev wg0 src 10.8.0.1" ;;
    *"route get"*) echo "x via 198.51.100.254 dev eth0 src 198.51.100.1" ;;
esac'
# ufw: eine Regel je Zeile, Darstellung wie "ufw status"
nachbau ufw 'r="$T/regeln"; touch "$r"; kaputt="$(cat "$T/ufw-kaputt" 2>/dev/null)"
[ -z "$kaputt" ] || [[ "$*" != "$kaputt"* ]] || exit 1
zeile() { local wohin="$port/$proto"; [ -z "$ziel" ] || wohin="$ziel $wohin"; [ -z "$if" ] || wohin="$wohin on $if"; printf "%-26s %-11s %s%s" "$wohin" "$tat" "Anywhere" "${k:+                   # $k}"; }
case "$1" in
    status) echo "Status: active"; echo
        if [ "${2:-}" = numbered ]; then awk "{printf \"[%2d] %s\n\", NR, \$0}" "$r"; else cat "$r"; fi; exit ;;
    --force) sed "${3}d" "$r" > "$r.n"; mv "$r.n" "$r"; exit ;;
esac
vorn=0; [ "$1" != prepend ] || { vorn=1; shift; }
tat="$(echo "$1" | tr a-z A-Z)"; shift; if=""; k=""; ziel=""; port=""; proto=tcp
while [ $# -gt 0 ]; do case "$1" in
    on) if="$2"; shift ;; to) [ "$2" = any ] || ziel="$2"; shift ;; proto) proto="$2"; shift ;; port) port="$2"; shift ;; comment) k="$2"; shift ;;
    */*) port="${1%/*}"; proto="${1#*/}" ;; esac; shift; done
z="$(zeile)"
if [ $vorn -eq 1 ]; then { echo "$z"; cat "$r"; } > "$r.n"; mv "$r.n" "$r"; else grep -qxF "$z" "$r" || echo "$z" >> "$r"; fi'

anzahl=0; schlecht=0
wahr() {
    anzahl=$((anzahl + 1))
    if ! eval "$1"; then schlecht=$((schlecht + 1)); echo "FEHLER: $2"; sed 's/^/    /' "$t/aus" "$t/regeln" 2>/dev/null; fi
}
lauf() { PATH="$t/bin:$PATH" bash "$t/skript" "$@" > "$t/aus" 2>&1; }
panel() { PATH="$t/bin:$PATH" SERNUVIO_SSH="$1" bash "$t/skript" > "$t/aus" 2>&1; }
code() { lauf "${@:2}"; [ $? -eq "$1" ]; }
grund() { grep -q "\"error\":\"$1\"" "$t/aus"; }
vpn_sitzung() { echo "10.8.0.1 10.8.0.2 $1" > "$t/verbindungen"; }
netz_sitzung() { echo "198.51.100.1 203.0.113.9 $1" > "$t/verbindungen"; }
neu() {
    rm -rf "${t:?}"/{marke,probe,vorher.conf,cron,regeln,kunden,home,root,journal,neu-geladen,ssh.d,ufw-vorgabe,cron-vpn}
    echo 10.8.0.1 > "$t/vpn-adresse"
    rm -f "$t"/{andere-gruppe,kein-chroot,keine-adresse,kein-autostart,kein-cron,kein-vpn,hat-v6,ufw-kaputt,andere-gewinnt}
    mkdir -p "$t/ssh.d" "$t/kunden" "$t/home" "$t/root/.ssh"
    echo 'ssh-ed25519 A' > "$t/root/.ssh/authorized_keys"
    echo "Include /etc/ssh/sshd_config.d/*.conf" > "$t/sshd_config"
    echo 0 > "$t/alter"; echo 'sshd: root@pts/0' > "$t/art"; : > "$t/verbindungen"
    PATH="$t/bin:$PATH" ufw allow 22/tcp
}
kunde() { mkdir -p "$t/kunden/svs_x"; echo 'ssh-ed25519 A' > "$t/kunden/svs_x/authorized_keys"; }
offen() { [ ! -f "$t/marke" ] && [ ! -f "$t/ssh.d/11-sernuvio-vpn.conf" ] && [ ! -f "$t/cron-vpn" ] && ! grep -q DENY "$t/regeln" && grep -q '^22/tcp  *ALLOW' "$t/regeln"; }
sauber() { [ ! -f "$t/probe" ] && [ ! -f "$t/cron" ]; }
zurueckdrehen() { sed "s/^$1=.*/$1=$2/" "$t/probe" > "$t/p"; mv "$t/p" "$t/probe"; }
frueher() { zurueckdrehen since $(($(date +%s) - 60)); }

neu
[ "${1:-}" != --aufbau ] || exit 0

# --- VPN: Beweis durch die eigene Sitzung
vpn_sitzung $$
wahr 'code 0 --close && sauber && [ -f "$t/marke" ]' 'Sitzung über das VPN: gilt sofort'
wahr 'sed -n 1p "$t/regeln" | grep -q "^22/tcp on wg0 *ALLOW"' 'VPN-Freigabe steht ganz oben'
wahr 'sed -n 2p "$t/regeln" | grep -q "^22/tcp  *DENY"' 'Sperre direkt danach, vor der alten Freigabe'
wahr 'grep -q "^51820/udp  *ALLOW" "$t/regeln"' 'WireGuard-Port offen'
cp "$t/regeln" "$t/alt"; wahr 'lauf --reapply && diff "$t/alt" "$t/regeln"' 'Erneut setzen ändert nichts'
: > "$t/regeln"; wahr 'lauf --reapply && [ "$(grep -c sernuvio-ssh "$t/regeln")" -eq 2 ]' 'Nach ufw reset stehen die Regeln wieder'
wahr 'lauf --open && offen' 'Öffnen legt eine Freigabe an, wenn keine mehr da ist'

# --- VPN: Probebetrieb
neu; netz_sitzung $$
wahr 'code 3 --close && [ -f "$t/marke" ] && [ -f "$t/cron" ]' 'Sitzung über das Internet: nur auf Probe'
wahr 'grep -q "^PATH=.*/usr/sbin" "$t/cron"' 'cron findet ufw und sshd'
wahr '! code 0 --confirm && [ -f "$t/probe" ]' 'Bestätigen ohne neue Sitzung geht nicht'
frueher; wahr '! code 0 --confirm' 'neue Sitzung über das Internet zählt nicht'
vpn_sitzung 777; echo 300 > "$t/alter"; wahr '! code 0 --confirm' 'alte VPN-Sitzung zählt nicht'
echo 5 > "$t/alter"; echo 'sshd: root@notty' > "$t/art"; wahr '! code 0 --confirm' 'Verbindung ohne Terminal (anderer Server) zählt nicht'
echo 'sshd-session: tony@pts/1' > "$t/art"
wahr 'lauf --status && grep -q "\"logins\":\[{\"user\":\"tony\",\"from\":\"10.8.0.2\"}\]" "$t/aus"' 'Stand nennt die neue Anmeldung'
wahr 'code 0 --confirm && sauber && [ -f "$t/marke" ]' 'neue VPN-Sitzung bestätigt'
neu; lauf --close; wahr 'lauf --tick && [ -f "$t/marke" ]' 'vor Ablauf bleibt die Probe'
zurueckdrehen until 1; wahr 'lauf --tick && offen && sauber' 'nach Ablauf nimmt cron sie zurück'
neu; lauf --close; wahr 'code 0 --undo && offen && sauber' 'von Hand zurücknehmen'
neu; vpn_sitzung $$; wahr 'panel close && [ -f "$t/probe" ]' 'Oberfläche: immer erst auf Probe'

# --- VPN: was ihm im Weg steht
abgewiesen() { neu; eval "$1"; wahr "! panel close && grund $2 && offen && sauber" "$2"; }
abgewiesen 'touch "$t/kein-cron"' no_cron
abgewiesen 'touch "$t/kein-vpn"' no_vpn
abgewiesen 'touch "$t/kein-autostart"' no_vpn
abgewiesen 'echo IPV6=no > "$t/ufw-vorgabe"; touch "$t/hat-v6"' ipv6
abgewiesen 'echo prepend > "$t/ufw-kaputt"' rules
abgewiesen 'echo "prepend allow" > "$t/ufw-kaputt"' rules
abgewiesen 'kunde; : > "$t/sshd_config"' no_include
abgewiesen 'kunde; touch "$t/andere-gruppe"' rules
abgewiesen 'kunde; touch "$t/kein-chroot"' rules
abgewiesen 'kunde; touch "$t/keine-adresse"' rules
abgewiesen 'kunde; echo "prepend allow" > "$t/ufw-kaputt"' rules

# --- VPN mit Kunden-SFTP
v="$t/ssh.d/11-sernuvio-vpn.conf"
neu; kunde; vpn_sitzung $$
wahr 'code 0 --close && grep -q "^mode=sftp" "$t/marke" && [ -f "$t/cron-vpn" ]' 'mit SFTP-Kunden: Port bleibt offen'
wahr 'grep -q "^    AllowGroups sernuvio-sftp" "$v" && grep -qF "!10.8.0.1" "$v" && [ -f "$t/neu-geladen" ]' 'sshd lässt von außen nur SFTP zu'
wahr '! grep -qE "^22/tcp +DENY" "$t/regeln" && grep -qE "^22/tcp +ALLOW" "$t/regeln" && grep -qE "^10.8.0.1 22/tcp +DENY" "$t/regeln"' 'nur die VPN-Adresse ist von außen gesperrt'
cp "$v" "$t/alt"; wahr 'lauf --reapply && diff "$v" "$t/alt"' 'Erneut setzen ändert nichts'
echo 10.8.0.7 > "$t/vpn-adresse"; wahr 'lauf --refresh && grep -qF "!10.8.0.7" "$v" && ! grep -qF "10.8.0.1" "$v"' 'neue VPN-Adresse wird übernommen'
touch "$t/keine-adresse"; wahr 'lauf --refresh && grep -qF "!10.8.0.7" "$v"' 'VPN gerade weg: Regel bleibt'
rm "$t/keine-adresse"; wahr 'code 0 --open && offen' 'öffnen räumt alles weg'
neu; kunde; wahr 'panel close && [ -f "$t/probe" ]' 'Oberfläche: auch hier auf Probe'
zurueckdrehen until 1; wahr 'lauf --tick && offen && sauber' 'nach Ablauf ist die sshd-Regel weg'
neu; kunde; vpn_sitzung $$; wahr 'code 0 --close --include-sftp && grep -q "^mode=full" "$t/marke" && [ ! -f "$v" ]' 'auf Wunsch auch SFTP zu'
wahr 'panel allow-sftp && grep -q "^mode=sftp" "$t/marke" && [ -f "$v" ] && ! grep -qE "^22/tcp +DENY" "$t/regeln"' 'später SFTP wieder erlauben'
neu; vpn_sitzung $$; lauf --close; kunde; touch "$t/kein-chroot"
wahr '! panel allow-sftp && grund rules && grep -q "^mode=full" "$t/marke" && [ ! -f "$v" ] && grep -qE "^22/tcp +DENY" "$t/regeln"' 'Umstellen scheitert: Port bleibt zu'

neu; vpn_sitzung $$; lauf --close; echo 'prepend allow' > "$t/ufw-kaputt"
wahr '! lauf --reapply && offen' 'Erneut setzen scheitert: keine Sperre bleibt'

# --- Nur mit Schlüssel
d="$t/ssh.d/10-sernuvio.conf"
neu; netz_sitzung $$; echo 'Accepted publickey for root from 203.0.113.9 port 5000 ssh2: ED25519' > "$t/journal"
wahr 'code 0 --keys-only && sauber && [ -f "$d" ] && [ -f "$t/neu-geladen" ]' 'Sitzung mit Schlüssel: gilt sofort'
wahr 'code 0 --keys-off && [ ! -f "$d" ]' 'aufheben'
neu; netz_sitzung $$; echo 'Accepted password for root from 203.0.113.9 port 5000 ssh2' > "$t/journal"
wahr 'code 3 --keys-only && [ -f "$d" ]' 'Sitzung mit Passwort: nur auf Probe'
wahr '! panel close && grund probe_running' 'nur eine Probe zugleich'
frueher; echo 5 > "$t/alter"; netz_sitzung 777; wahr 'code 0 --confirm && sauber && [ -f "$d" ]' 'neue Anmeldung bestätigt'
neu; echo '# alt' > "$d"; touch "$t/andere-gewinnt"
wahr '! panel keys-only && grund not_effective && grep -q "# alt" "$d" && sauber' 'andere Datei gewinnt: voriger Stand'
neu; lauf --keys-only; zurueckdrehen until 1; wahr 'lauf --tick && [ ! -f "$d" ] && sauber' 'nach Ablauf wieder mit Passwort'
neu; rm "$t/root/.ssh/authorized_keys"; wahr '! panel keys-only && grund no_key && [ ! -f "$d" ]' 'ohne Schlüssel abgewiesen'
wahr '! panel "status; id" && grund request' 'fremder Auftrag abgewiesen'

# --- Dieselbe Regel mit dem echten sshd, falls vorhanden
if [ -x /usr/sbin/sshd ] && command -v ssh-keygen >/dev/null; then
    neu; kunde; vpn_sitzung $$; rm -f "$t/host"; ssh-keygen -q -t ed25519 -N '' -f "$t/host"
    # Die Webseiten-Regel ohne Gruppenprüfung: die Gruppe gibt es auf dem Testrechner nicht
    sed 's/^Match Group .*/Match User svs_*/' "$hier/deploy/sshd-site-isolation.conf" > "$t/isolation"
    # Eine kopierte Include-Zeile, damit liest_ordner sie erkennt, und eine mit dem Testordner
    printf 'Include %s/isolation\nInclude /etc/ssh/gibt-es-nicht/sshd_config.d/*.conf\nInclude %s/ssh.d/*.conf\nHostKey %s/host\nAllowGroups admins\n' "$t" "$t" "$t" > "$t/sshd_config"
    export ECHT=1
    if PATH="$t/bin:$PATH" sshd -T -C user=svs_x,host=x,addr=203.0.113.1,laddr=203.0.113.2 2>/dev/null | grep -q '^chrootdirectory /'; then
        wahr 'code 0 --close && grep -q "^mode=sftp" "$t/marke"' 'echter sshd: Regel wirkt von außen, nicht über das VPN'
        wahr 'code 3 --keys-only && code 0 --open' 'echter sshd: verträgt sich mit "nur mit Schlüssel"'
    else
        echo "Hinweis: echter sshd kennt das Testkonto nicht, Prüfung übersprungen"
    fi
    unset ECHT
fi

# --- Hinterlegte Schlüssel
rm -f "$t"/k?; for n in a b c; do ssh-keygen -q -t ed25519 -N '' -C "rechner-$n" -f "$t/k$n"; done
finger() { ssh-keygen -lf "$t/k$1.pub" | awk '{print $2}'; }
anmeldung() { echo "1790000000.5 h sshd[1]: Accepted publickey for $1 from 10.8.0.2 port 1 ssh2: ED25519 $(finger "$2")" >> "$t/journal"; }
kenn() { lauf --keys; tr '{' '\n' < "$t/aus" | grep "\"user\":\"$1\"" | grep "$(finger "$2")" | sed -E 's/.*"id":"([0-9a-f]+)".*/\1/'; }
loeschbar() { lauf --keys; tr '{' '\n' < "$t/aus" | grep "\"user\":\"$1\"" | grep "$(finger "$2")" | grep -q '"removable":true'; }
schluessel_neu() {
    neu; rm -f "$t/als" "$t/entfernt"; mkdir -p "$t/home/tony/.ssh" "$t/home/gast/.ssh"
    { echo '# Kommentar bleibt'; cat "$t/ka.pub"; cat "$t/kb.pub"; } > "$t/root/.ssh/authorized_keys"
    cat "$t/kc.pub" > "$t/home/gast/.ssh/authorized_keys2"
}
schluessel_neu; lauf --keys
wahr '[ "$(grep -o "\"id\"" "$t/aus" | wc -l)" -eq 3 ] && ! grep -q svs_x "$t/aus"' 'alle Schlüssel, auch authorized_keys2, ohne SFTP-Konten'
wahr 'php -r "exit(is_array(json_decode(stream_get_contents(STDIN), true)) ? 0 : 1);" < "$t/aus"' 'gültiges JSON'
wahr '! loeschbar root a && ! loeschbar gast c' 'ohne bewährten Schlüssel ist nichts löschbar'
wahr '! panel "key-remove:root:$(kenn root a)" && grund key_last && grep -q rechner-a "$t/root/.ssh/authorized_keys"' 'und der Helfer weist es ab'
anmeldung root b
wahr 'loeschbar root a && ! loeschbar root b && loeschbar gast c' 'b hat funktioniert: a und c löschbar, b nicht'
wahr 'panel "key-remove:root:$(kenn root a)" && ! grep -q rechner-a "$t/root/.ssh/authorized_keys" && grep -q rechner-b "$t/root/.ssh/authorized_keys" && grep -q "Kommentar bleibt" "$t/root/.ssh/authorized_keys"' 'nur a ist weg'
wahr 'grep -q rechner-a "$t/entfernt"' 'Kopie zum Zurückholen'
wahr 'panel "key-remove:gast:$(kenn gast c)" && [ ! -s "$t/home/gast/.ssh/authorized_keys2" ] && grep -q gast "$t/als"' 'fremdes Konto: mit dessen Rechten geschrieben'
wahr '! panel "key-remove:root:0123456789abcdef0123456789abcdef" && grund key_gone' 'unbekannte Kennung'
wahr '! panel "key-remove:../x:0123456789abcdef0123456789abcdef" && grund request' 'ungültiges Konto'
schluessel_neu; anmeldung gast c; wahr '! loeschbar root a' 'Anmeldung eines Kontos ohne Verwaltungsrechte zählt nicht'
schluessel_neu; { cat "$t/ka.pub"; echo "command=\"/bin/true\" $(cat "$t/kb.pub")"; } > "$t/root/.ssh/authorized_keys"; anmeldung root b
wahr '! loeschbar root a' 'eingeschränkter Schlüssel (Sicherung, Verbund) zählt nicht'
schluessel_neu; cat "$t/ka.pub" > "$t/home/tony/.ssh/authorized_keys"; anmeldung tony a
wahr '! loeschbar tony a && ! loeschbar root a && loeschbar root b' 'derselbe Schlüssel an zwei Konten ist kein zweiter Zugang'

echo "$anzahl Prüfungen, $schlecht fehlgeschlagen"
[ "$schlecht" -eq 0 ]
