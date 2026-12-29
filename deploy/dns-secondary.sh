#!/usr/bin/env bash
# Zweiter Nameserver: kopiert alle Zonen vom Sernuvio-Server und beantwortet Anfragen, auch wenn der ausfällt.
# Läuft für sich auf jedem Debian oder Ubuntu (diese eine Datei genügt), ebenso auf einem weiteren Sernuvio-Server.
#
#   sudo bash dns-secondary.sh --primary=203.0.113.1 --name=ns2.example.com
#
# --primary: Adresse, von der aus der Sernuvio-Server hier ankommt. --name: Name dieses Servers, wie er im Panel unter
# DNS → „Weitere Nameserver“ steht. Neue Zonen kommen von selbst; gelöschte räumt ein täglicher Lauf ab (--clean).
set -euo pipefail

PRIMARY=""; NAME=""; TUN=einrichten
# Nur für den Prüflauf: eigener Ordner statt /etc und /var, ohne Dienst
TEST="${SVDS_TEST_DIR:-}"
for a in "$@"; do
    case "$a" in
        --primary=*) PRIMARY="${a#*=}" ;;
        --name=*) NAME="$(tr '[:upper:]' '[:lower:]' <<<"${a#*=}")"; NAME="${NAME%.}" ;;
        --clean) TUN=aufraeumen ;;
        *) sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
    esac
done
DB="${TEST:-/var/lib/powerdns}/pdns.sqlite3"
CONF_DIR="${TEST:-/etc/powerdns/pdns.d}"

# Läuft für sich, ohne den Rest von Sernuvio: SERNUVIO_LANG=de für deutsche Ausgaben
txt() { case "${SERNUVIO_LANG:-en}" in de*) printf '%s' "$2" ;; *) printf '%s' "$1" ;; esac; }
raus() { echo "$(txt Error Fehler): $(txt "$@")" >&2; exit 1; }
[ "$(id -u)" = 0 ] || raus "bitte mit sudo starten"

# Zonen, die der Hauptserver nicht mehr kennt. Antwortet er gar nicht, bleibt alles: Genau dafür gibt es diesen Server.
if [ "$TUN" = aufraeumen ]; then
    sqlite3 -separator ' ' "$DB" "SELECT name, master FROM domains WHERE type = 'SLAVE'" | while read -r zone von; do
        von="${von%%,*}"
        antwort="$(dig +time=3 +tries=2 +norecurse +noall +comments SOA "$zone" "@$von" 2>/dev/null)" || continue
        case "$antwort" in *'status: REFUSED'*|*'status: NXDOMAIN'*|*'status: NOTAUTH'*)
            marke="$(sqlite3 "$DB" "SELECT account FROM domains WHERE name = '$zone'")"
            # Erst beim zweiten Mal: Beim Neustart des Hauptservers lehnt er kurz alles ab
            if [ "$marke" = weg ]; then pdnsutil ${TEST:+--config-dir="$TEST"} delete-zone "$zone" >/dev/null && echo "$zone entfernt"
            else sqlite3 "$DB" "UPDATE domains SET account = 'weg' WHERE name = '$zone'"; fi ;;
        *) sqlite3 "$DB" "UPDATE domains SET account = '' WHERE name = '$zone' AND account = 'weg'" ;;
        esac
    done
    exit 0
fi

[[ "$PRIMARY" =~ ^[0-9a-fA-F.:]{3,45}$ ]] || raus "--primary=<IP-Adresse> fehlt oder ist keine Adresse"
[[ "$NAME" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || raus "--name=<full name> is missing or invalid" "--name=<voller Name> fehlt oder ist ungültig"

if [ -z "$TEST" ]; then
    command -v apt-get >/dev/null 2>&1 || raus "nur Debian und Ubuntu"
    if [ ! -f /etc/powerdns/pdns.d/sernuvio.conf ]; then
        # Kein Sernuvio-Server: PowerDNS nur für diesen Zweck
        fremd="$(ss -H -lunp 'sport = :53' | grep -vE '127\.0\.0\.[0-9]+(%lo)?:53|pdns_server' || true)"
        [ -z "$fremd" ] || raus "Port 53 ist schon belegt: $fremd"
        apt-get update -qq
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends pdns-server pdns-backend-sqlite3 sqlite3 bind9-dnsutils iproute2 >/dev/null
        systemctl stop pdns 2>/dev/null || true
        DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq pdns-backend-bind >/dev/null 2>&1 || true
        [ -f /etc/powerdns/pdns.conf.sernuvio-orig ] || cp -p /etc/powerdns/pdns.conf /etc/powerdns/pdns.conf.sernuvio-orig
        echo 'include-dir=/etc/powerdns/pdns.d' > /etc/powerdns/pdns.conf
        mkdir -p /etc/powerdns/pdns.d.sernuvio-abgelegt
        find /etc/powerdns/pdns.d -maxdepth 1 -type f ! -name 'sernuvio*' -exec mv -t /etc/powerdns/pdns.d.sernuvio-abgelegt {} +
        # Ausdrücklich, sonst stößt PowerDNS mit systemd-resolved auf 127.0.0.53 zusammen
        adressen="$(ip -o addr show scope global | awk '$2 !~ /^(docker|br-|veth|virbr)/ {sub("/.*","",$4); print $4}' | paste -sd, -)"
        [ -n "$adressen" ] || raus "no public address found" "keine öffentliche Adresse gefunden"
        printf '%s\n' "# Von Sernuvio (dns-secondary.sh)" "launch=gsqlite3" "gsqlite3-database=$DB" "gsqlite3-dnssec=yes" "local-address=$adressen" "local-address-nonexist-fail=no" \
            > /etc/powerdns/pdns.d/sernuvio-base.conf
    fi
fi
mkdir -p "$CONF_DIR" "$(dirname "$DB")"
if ! sqlite3 "$DB" 'SELECT 1 FROM domains LIMIT 1' >/dev/null 2>&1; then
    schema="$(dpkg -L pdns-backend-sqlite3 | grep -E '/schema\.sqlite3\.sql(\.gz)?$' | head -n1)"
    case "$schema" in *.gz) zcat "$schema" | sqlite3 "$DB" ;; ?*) sqlite3 "$DB" < "$schema" ;; *) raus "das Schema von PowerDNS fehlt" ;; esac
fi
# Älter: slave und superslave, seit 4.5 so
printf '%s\n' "# Von Sernuvio (dns-secondary.sh)" "secondary=yes" "autosecondary=yes" "allow-notify-from=127.0.0.0/8,::1,$PRIMARY" > "$CONF_DIR/sernuvio-secondary.conf"
sqlite3 "$DB" "DELETE FROM supermasters WHERE nameserver = '$NAME' OR ip = '$PRIMARY'; INSERT INTO supermasters (ip, nameserver, account) VALUES ('$PRIMARY', '$NAME', '');"
if id pdns >/dev/null 2>&1; then chown pdns:pdns "$(dirname "$DB")" "$DB"; fi
[ -z "$TEST" ] || exit 0

install -m 0755 "$0" /usr/local/sbin/sernuvio-dns-secondary
printf '%s\n' '#!/bin/sh' 'exec /usr/local/sbin/sernuvio-dns-secondary --clean' > /etc/cron.daily/sernuvio-dns-secondary
chmod 0755 /etc/cron.daily/sernuvio-dns-secondary
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q '^Status: active'; then ufw allow 53 >/dev/null; fi
systemctl enable pdns >/dev/null 2>&1 || true
systemctl restart pdns || { journalctl -u pdns -n 15 --no-pager; raus "PowerDNS startet nicht"; }
echo "$(txt "Done. Now add this in the panel under DNS, More name servers: $NAME with the address of this server." "Fertig. Trage jetzt im Panel unter DNS bei Weitere Nameserver ein: $NAME mit der Adresse dieses Servers.")"
echo "$(txt "The zones then arrive within a minute. Check:" "Danach kommen die Zonen innerhalb einer Minute. Prüfen:") pdnsutil list-all-zones"
