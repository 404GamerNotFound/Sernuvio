#!/usr/bin/env bash
# Von Sernuvio: eigener DNS-Server (PowerDNS) und Mail (Postfix, Dovecot, OpenDKIM).
# Wird von install.sh gesourct und läuft standardmäßig mit (abschaltbar mit
# --without-dns und --without-mail). Die Hilfsfunktionen ok, hinweis, fehler,
# schritt und pakete_installieren kommen aus install.sh.
#
# Grundsätze:
#  - Jeder Lauf ist wiederholbar. Schlüssel, Datenbank und Postfächer bleiben erhalten.
#  - Eine fremde, schon laufende Einrichtung (BIND auf Port 53, ein anderer Mailserver)
#    wird nicht überschrieben. Der Schritt wird dann mit Begründung übersprungen.
#  - Nach jedem Dienst wird geprüft, ob er läuft. Startet er nicht, steht die
#    Fehlermeldung aus dem Journal direkt in der Ausgabe.
#  - Geprüft für Ubuntu 24.04 (PowerDNS 4.8, Dovecot 2.3) und Debian 13
#    (PowerDNS 4.9, Dovecot 2.4).

DNS_KEY=/etc/sernuvio/powerdns.key
DNS_DB=/var/lib/powerdns/pdns.sqlite3
DNS_INFO=/etc/sernuvio/dns.json
PDNS_CONF=/etc/powerdns/pdns.conf
PDNS_DIR=/etc/powerdns/pdns.d
PDNS_ABGELEGT=/etc/powerdns/pdns.d.sernuvio-abgelegt

# Letzte Zeilen aus dem Journal eines Dienstes, eingerückt
md_journal() {
    journalctl -u "$1" -n "${2:-12}" --no-pager -o cat 2>/dev/null | sed 's/^/        /' >&2
}

# Wartet bis zu $2 Sekunden, bis der Dienst aktiv ist
md_warte_aktiv() {
    local dienst="$1" sekunden="${2:-10}" i
    for ((i = 0; i < sekunden; i++)); do
        systemctl is-active --quiet "$dienst" && return 0
        sleep 1
    done
    return 1
}

# Startet einen Dienst neu und meldet das Ergebnis mit Journal bei Fehler
md_dienst_starten() {
    local dienst="$1" name="$2"
    systemctl enable "$dienst" >/dev/null 2>&1 || true
    systemctl restart "$dienst" >/dev/null 2>&1 || true
    if md_warte_aktiv "$dienst" 8; then
        ok "$name is running" "$name läuft"
        return 0
    fi
    fehler "$name does not start. Last messages:" "$name startet nicht. Letzte Meldungen:"
    md_journal "$dienst"
    return 1
}

# Wer außer PowerDNS lauscht auf Port 53? Ausgabe: "adresse prozess" je Zeile
md_port53_belegt() {
    ss -H -lntup 'sport = :53' 2>/dev/null \
        | awk '{ proc = $NF; sub(/^users:\(\("/, "", proc); sub(/".*/, "", proc); print $5, proc }' \
        | grep -v ' pdns_server$' \
        | sort -u || true
}

# Nutzbare Adressen (scope global) des Servers, eine je Zeile. Ohne Docker-Bridges und ohne
# Adressen, die noch nicht fertig sind (tentative) oder nicht nutzbar (dadfailed).
md_globale_adressen() {
    ip -o addr show scope global 2>/dev/null \
        | grep -v -E ' (tentative|dadfailed)( |$)' \
        | awk '$2 !~ /^(docker[0-9]*|br-[0-9a-f]+|veth.*|virbr[0-9]*|lxcbr[0-9]*|cni[0-9]*|flannel.*|cali.*)$/ {print $4}' \
        | cut -d/ -f1 | grep -v '^$' || true
}

# Davon die öffentlichen: ohne RFC 1918, CGNAT, Link-Local und IPv6-ULA (fc00::/7).
# Hat der Server keine öffentliche Adresse (hinter NAT), gelten alle nutzbaren.
md_dns_adressen() {
    local alle oeffentlich
    alle="$(md_globale_adressen)"
    oeffentlich="$(printf '%s\n' "$alle" | grep -v -E \
        '^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.|[fF][cCdD][0-9a-fA-F]{0,2}:|[fF][eE]80:)' \
        | grep -v '^$' || true)"
    if [ -n "$oeffentlich" ]; then
        printf '%s\n' "$oeffentlich"
    else
        printf '%s\n' "$alle" | grep -v '^$' || true
    fi
}

md_erste_adresse() {
    local familie="$1"
    if [ "$familie" = 4 ]; then
        md_dns_adressen | grep -E '^[0-9]+(\.[0-9]+){3}$' | head -n1 || true
    else
        md_dns_adressen | grep ':' | head -n1 || true
    fi
}

md_hostname() {
    local name=""
    command -v postconf >/dev/null 2>&1 && name="$(postconf -h myhostname 2>/dev/null)"
    [ -n "$name" ] || name="$(hostname -f 2>/dev/null)"
    [ -n "$name" ] || name="$(hostname 2>/dev/null)"
    printf '%s' "$name" | tr 'A-Z' 'a-z'
}

# Werte für DNS-Vorlagen und neue Zonen. Liest die Anwendung, die Konfiguration kann sie überschreiben.
md_dns_info_schreiben() {
    local v4 v6 host
    v4="$(md_erste_adresse 4)"
    v6="$(md_erste_adresse 6)"
    host="$(md_hostname)"
    printf '%s' "$v4" | grep -qE '^[0-9]+(\.[0-9]+){3}$' || v4=""
    printf '%s' "$v6" | grep -qE '^[0-9a-fA-F:]+$' || v6=""
    printf '%s' "$host" | grep -qE '^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z0-9-]+$' || host=""

    mkdir -p /etc/sernuvio
    cat > "$DNS_INFO" <<JSON
{"ipv4":"$v4","ipv6":"$v6","mail_host":"$host","nameservers":[$( [ -n "$host" ] && printf '"%s"' "$host" )]}
JSON
    if [ -n "${PANELUSER:-}" ] && id "$PANELUSER" >/dev/null 2>&1; then
        chown root:"$(id -gn "$PANELUSER")" "$DNS_INFO"
    fi
    chmod 0640 "$DNS_INFO"
    ok "Defaults for DNS templates: IPv4 ${v4:-–}, IPv6 ${v6:-–}, mail name ${host:-–}" "Vorgaben für DNS-Vorlagen: IPv4 ${v4:-–}, IPv6 ${v6:-–}, Mailname ${host:-–}"
    if [ -z "$host" ]; then
        hinweis "No full host name (hostname -f). MX and NS of the templates stay empty." "Kein vollständiger Hostname (hostname -f). MX und NS der Vorlagen bleiben leer."
    fi
    return 0
}

# --------------------------------------------------------------------------
# DNS
# --------------------------------------------------------------------------

dns_einrichten() {
    schritt "DNS server (PowerDNS)" "DNS-Server (PowerDNS)"

    if [ "$PM" != apt ]; then
        hinweis "PowerDNS is only set up on Debian/Ubuntu. Skipped." "PowerDNS wird nur auf Debian/Ubuntu eingerichtet. Übersprungen."
        return 0
    fi

    # Eine fremde DNS-Software auf allen Adressen: nicht anfassen
    local belegt fremd
    belegt="$(md_port53_belegt)"
    fremd="$(printf '%s\n' "$belegt" | awk '$1 ~ /^(0\.0\.0\.0|\*|\[::\]):53$/ {print $2}' | sort -u | tr '\n' ' ')"
    if [ -n "${fremd// /}" ]; then
        hinweis "Another DNS service uses port 53 (${fremd% }). PowerDNS is not set up." "Port 53 belegt ein anderer DNS-Dienst (${fremd% }). PowerDNS wird nicht eingerichtet."
        return 0
    fi

    # Ohne Empfehlungen: sonst kommt das Bind-Backend mit, und dessen Datei bricht den Start ab
    DEBIAN_FRONTEND=noninteractive apt-get update -qq >/dev/null 2>&1 || true
    if ! DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends \
            pdns-server pdns-backend-sqlite3 sqlite3 openssl curl >/dev/null; then
        fehler "PowerDNS could not be installed." "PowerDNS ließ sich nicht installieren."
        return 1
    fi
    if dpkg -s pdns-backend-bind >/dev/null 2>&1; then
        DEBIAN_FRONTEND=noninteractive apt-get -y -qq purge pdns-backend-bind >/dev/null 2>&1 || true
    fi
    systemctl stop pdns >/dev/null 2>&1 || true

    # Eigene Hauptdatei. Das Original bleibt einmalig gesichert. Andere Dateien in pdns.d
    # (Paketvorgaben, alte Backends) kommen beiseite: nur Sernuvio bestimmt das Backend.
    mkdir -p "$PDNS_DIR" /etc/sernuvio
    if [ -f "$PDNS_CONF" ] && [ ! -f "$PDNS_CONF.sernuvio-orig" ] && ! grep -q '^# Von Sernuvio' "$PDNS_CONF"; then
        cp -p "$PDNS_CONF" "$PDNS_CONF.sernuvio-orig"
    fi
    cat > "$PDNS_CONF" <<'CONF'
# Von Sernuvio geschrieben. Das Original liegt in pdns.conf.sernuvio-orig.
# Einstellungen stehen in pdns.d/sernuvio.conf.
include-dir=/etc/powerdns/pdns.d
CONF
    local datei
    for datei in "$PDNS_DIR"/*; do
        [ -e "$datei" ] || continue
        # sernuvio-secondary.conf: Dieser Server ist zugleich zweiter Nameserver eines anderen (dns-secondary.sh)
        case "$(basename "$datei")" in sernuvio.conf|sernuvio-secondary.conf) continue ;; esac
        mkdir -p "$PDNS_ABGELEGT"
        mv "$datei" "$PDNS_ABGELEGT/" && hinweis "Put aside: $datei (in $PDNS_ABGELEGT)" "Beiseitegelegt: $datei (in $PDNS_ABGELEGT)"
    done

    # Datenbank: Schema aus dem Paket, nur wenn die Tabellen fehlen
    mkdir -p /var/lib/powerdns
    if ! sqlite3 "$DNS_DB" 'SELECT 1 FROM domains LIMIT 1' >/dev/null 2>&1; then
        local schema
        schema="$(dpkg -L pdns-backend-sqlite3 2>/dev/null | grep -E '/schema\.sqlite3\.sql(\.gz)?$' | head -n1 || true)"
        if [ -z "$schema" ] || [ ! -f "$schema" ]; then
            fehler "The schema of the PowerDNS backend is missing (pdns-backend-sqlite3)." "Das Schema des PowerDNS-Backends fehlt (pdns-backend-sqlite3)."
            return 1
        fi
        case "$schema" in
            *.gz) zcat "$schema" | sqlite3 "$DNS_DB" ;;
            *)    sqlite3 "$DNS_DB" < "$schema" ;;
        esac || { fehler "The schema could not be imported." "Das Schema ließ sich nicht einspielen."; return 1; }
        ok "Database created: $DNS_DB" "Datenbank angelegt: $DNS_DB"
    fi
    # SQLite schreibt ein Journal neben die Datei: der Ordner muss pdns gehören
    if id pdns >/dev/null 2>&1; then
        chown pdns:pdns /var/lib/powerdns "$DNS_DB"
    fi
    chmod 0750 /var/lib/powerdns
    chmod 0640 "$DNS_DB"

    # API-Schlüssel bleibt bei jedem weiteren Lauf erhalten
    if [ ! -s "$DNS_KEY" ]; then
        openssl rand -hex 32 > "$DNS_KEY"
    fi
    local key
    key="$(tr -d '\n' < "$DNS_KEY")"
    if [ -n "${PANELUSER:-}" ] && id "$PANELUSER" >/dev/null 2>&1; then
        chown root:"$(id -gn "$PANELUSER")" "$DNS_KEY"
    fi
    chmod 0640 "$DNS_KEY"

    # Adressen immer ausdrücklich: die Vorgabe von PowerDNS (0.0.0.0 und ::) bricht auf
    # Servern ohne IPv6 ab und kollidiert mit systemd-resolved auf 127.0.0.53.
    local lokal="" a
    for a in $(md_dns_adressen); do
        lokal="${lokal:+$lokal, }$a"
    done
    if ! printf '%s\n' "$belegt" | grep -q '^127\.0\.0\.1:53 '; then
        lokal="${lokal:+$lokal, }127.0.0.1"
    fi
    if [ -s /proc/net/if_inet6 ] && ! printf '%s\n' "$belegt" | grep -q '^\[::1\]:53 '; then
        lokal="${lokal:+$lokal, }::1"
    fi
    if [ -z "$lokal" ]; then
        fehler "No free address found for port 53." "Keine freie Adresse für Port 53 gefunden."
        return 1
    fi
    ok "PowerDNS listens on: $lokal" "PowerDNS lauscht auf: $lokal"
    if [ -n "$belegt" ]; then
        hinweis "Port 53 is also used by: $(printf '%s\n' "$belegt" | awk '{print $2}' | sort -u | tr '\n' ' ')" "Port 53 nutzt außerdem: $(printf '%s\n' "$belegt" | awk '{print $2}' | sort -u | tr '\n' ' ')"
    fi
    hinweis "If an IP address of this server changes, run install.sh again." "Ändert sich eine IP-Adresse des Servers, install.sh noch einmal ausführen."

    {
        echo "# Von Sernuvio geschrieben (install.sh). Wird bei jedem Lauf neu geschrieben."
        echo "launch=gsqlite3"
        echo "gsqlite3-database=$DNS_DB"
        echo "gsqlite3-dnssec=yes"
        # Gibt Zonen an weitere Nameserver ab; wer sie holen darf, steht an jeder Zone
        echo "primary=yes"
        echo "local-address=$lokal"
        # Eine Adresse, die (noch) nicht bindbar ist, überspringen statt abzubrechen
        echo "local-address-nonexist-fail=no"
        echo "api=yes"
        echo "api-key=$key"
        echo "webserver=yes"
        echo "webserver-address=127.0.0.1"
        echo "webserver-port=8081"
        echo "webserver-allow-from=127.0.0.1,::1"
    } > "$PDNS_DIR/sernuvio.conf"
    # PowerDNS läuft als pdns und muss lesen; der Schlüssel steht darin, also keine Rechte für alle
    if id pdns >/dev/null 2>&1; then
        chown root:pdns "$PDNS_DIR/sernuvio.conf"
        chmod 0640 "$PDNS_DIR/sernuvio.conf"
    fi

    md_dienst_starten pdns "PowerDNS" || return 1
    dns_pruefen "$key"
}

# Antwortet die API? Separat aufrufbar, damit ein Lauf ohne Änderung nur prüft.
dns_pruefen() {
    local key="${1:-$(tr -d '\n' < "$DNS_KEY" 2>/dev/null)}" i
    for ((i = 0; i < 10; i++)); do
        if curl -fsS -m 3 -H "X-API-Key: $key" http://127.0.0.1:8081/api/v1/servers/localhost >/dev/null 2>&1; then
            ok "The PowerDNS API answers on 127.0.0.1:8081" "PowerDNS-API antwortet auf 127.0.0.1:8081"
            return 0
        fi
        sleep 1
    done
    fehler "PowerDNS is running, but the API does not answer. Last messages:" "PowerDNS läuft, aber die API antwortet nicht. Letzte Meldungen:"
    md_journal pdns
    return 1
}

# --------------------------------------------------------------------------
# Mail
# --------------------------------------------------------------------------

# Läuft schon ein anderer Mailserver, der öffentlich auf Port 25 lauscht?
md_fremder_mailserver() {
    local prozess
    prozess="$(ss -H -ltnp 'sport = :25' 2>/dev/null \
        | grep -v -E ' (127\.[0-9.]+|\[::1\]):25 ' \
        | grep -o -E 'users:\(\("[^"]+"' | sed 's/users:(("//; s/"$//' | sort -u | tr '\n' ' ' || true)"
    case "$prozess" in
        ''|*master*) return 1 ;;   # nichts, oder Postfix selbst (Prozess "master")
    esac
    printf '%s' "${prozess% }"
    return 0
}

# Hat Postfix schon virtuelle Domains, die nicht von Sernuvio kommen?
md_fremde_postfix_einrichtung() {
    command -v postconf >/dev/null 2>&1 || return 1
    local wert
    wert="$(postconf -h virtual_mailbox_domains 2>/dev/null)"
    [ -n "$wert" ] && ! printf '%s' "$wert" | grep -q 'sernuvio_virtual_domains'
}

md_dovecot_version() {
    dovecot --version 2>/dev/null | grep -oE '^[0-9]+\.[0-9]+' | head -n1 || true
}

mail_einrichten() {
    schritt "Mail (Postfix, Dovecot, OpenDKIM)"

    if [ "$PM" != apt ]; then
        hinweis "Mail is only set up on Debian/Ubuntu. Skipped." "Mail wird nur auf Debian/Ubuntu eingerichtet. Übersprungen."
        return 0
    fi

    local fremd
    if fremd="$(md_fremder_mailserver)"; then
        hinweis "Another mail server is already running on port 25 ($fremd). Mail is not set up." "Auf Port 25 läuft schon ein anderer Mailserver ($fremd). Mail wird nicht eingerichtet."
        return 0
    fi
    if md_fremde_postfix_einrichtung; then
        hinweis "Postfix already has virtual domains of its own. Sernuvio does not overwrite them; mail skipped." "Postfix hat schon eigene virtuelle Domains. Sernuvio überschreibt sie nicht; Mail übersprungen."
        return 0
    fi

    # Debconf fragt sonst nach dem Mailnamen
    export DEBIAN_FRONTEND=noninteractive
    if [ ! -f /etc/postfix/main.cf ]; then
        echo "postfix postfix/main_mailer_type select Internet Site" | debconf-set-selections
        echo "postfix postfix/mailname string $(md_hostname)" | debconf-set-selections
    fi
    pakete_installieren postfix dovecot-core dovecot-imapd dovecot-pop3d dovecot-lmtpd dovecot-sieve opendkim opendkim-tools ssl-cert rspamd redis-server
    if ! command -v postconf >/dev/null 2>&1 || ! command -v dovecot >/dev/null 2>&1; then
        fehler "Postfix or Dovecot are missing after the installation." "Postfix oder Dovecot fehlen nach der Installation."
        return 1
    fi

    # Konto für alle virtuellen Postfächer
    getent group vmail >/dev/null || groupadd -g 5000 vmail
    getent passwd vmail >/dev/null || useradd -r -u 5000 -g vmail -d /var/vmail -s /usr/sbin/nologin vmail 2>/dev/null || true
    mkdir -p /var/vmail
    chown vmail:vmail /var/vmail
    chmod 0750 /var/vmail

    local alles_gut=0
    mail_rspamd || alles_gut=1
    mail_postfix
    mail_dovecot || return 1
    mail_quota || alles_gut=1
    mail_sieve || alles_gut=1
    mail_junk_lernen || alles_gut=1
    mail_opendkim || alles_gut=1
    mail_tls || alles_gut=1
    # Zählt je Postfach die Empfänger. In Postfix eingetragen wird er von sernuvio-mail.
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-mail-policy" /usr/local/sbin/sernuvio-mail-policy
    # Mails von Webseiten: gehen darüber statt über das echte sendmail, damit die Grenze auch für sie gilt
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-sendmail" /usr/local/bin/sernuvio-sendmail
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-mail-guard" /usr/local/sbin/sernuvio-mail-guard

    # Erste Übergabe: legt alle Dateien an, ohne bestehende Postfächer zu verlieren.
    # Das übernimmt die Anwendung selbst; hier nur, wenn noch keine Map existiert.
    if [ -x /usr/local/sbin/sernuvio-mail ] && [ ! -s /etc/postfix/sernuvio_virtual_domains.db ] \
            && [ ! -s /etc/postfix/sernuvio_virtual_domains ]; then
        echo '{"domains":[],"accounts":[],"aliases":[]}' | /usr/local/sbin/sernuvio-mail >/dev/null \
            && ok "The helper sernuvio-mail has written the initial state" "Helfer sernuvio-mail hat den Ausgangszustand geschrieben" \
            || fehler "sernuvio-mail could not write the initial state" "sernuvio-mail konnte den Ausgangszustand nicht schreiben"
    fi
    # Die Maps müssen als .db da sein, sonst verweigert Postfix die Annahme
    local m
    for m in sernuvio_virtual_domains sernuvio_virtual_alias_domains sernuvio_virtual_mailboxes sernuvio_virtual_aliases; do
        [ -f "/etc/postfix/$m.db" ] || postmap "/etc/postfix/$m" 2>/dev/null || true
    done

    postfix check 2>/run/sernuvio-postfix-check || { fehler "postfix check reports errors:" "postfix check meldet Fehler:"; sed 's/^/        /' /run/sernuvio-postfix-check >&2; alles_gut=1; }
    rm -f /run/sernuvio-postfix-check
    md_dienst_starten opendkim "OpenDKIM" || alles_gut=1
    if command -v rspamd >/dev/null 2>&1; then
        md_dienst_starten rspamd "Rspamd" || alles_gut=1
    fi
    md_dienst_starten dovecot "Dovecot" || alles_gut=1
    md_dienst_starten postfix "Postfix" || alles_gut=1

    hinweis "Mail needs ports 25, 587 and 993 in the firewall and a PTR record at your provider" "Mail braucht die Ports 25, 587 und 993 in der Firewall und einen PTR-Eintrag beim Anbieter"
    hinweis "(reverse lookup of the server IP to $(md_hostname))." "(Rückwärtsauflösung der Server-IP auf $(md_hostname))."
    return "$alles_gut"
}

# Echtes TLS-Zertifikat für Postfix und Dovecot. sernuvio-mail-tls sucht unter
# /etc/letsencrypt/live eines, das den Mailnamen abdeckt (auch Wildcard), und
# läuft als certbot-Hook nach jeder Ausstellung und Erneuerung erneut.
mail_tls() {
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-mail-tls" /usr/local/sbin/sernuvio-mail-tls
    if command -v certbot >/dev/null 2>&1 || [ -d /etc/letsencrypt ]; then
        mkdir -p /etc/letsencrypt/renewal-hooks/deploy
        ln -sfn /usr/local/sbin/sernuvio-mail-tls /etc/letsencrypt/renewal-hooks/deploy/sernuvio-mail-tls
    fi
    local ausgabe
    ausgabe="$(/usr/local/sbin/sernuvio-mail-tls 2>&1)" || true
    if printf '%s' "$ausgabe" | grep -qE '^Mail (nutzt|uses)'; then
        ok "$ausgabe"
    else
        hinweis "Mail TLS: still self-signed. As soon as there is a Let's Encrypt certificate for $(md_hostname)" "Mail-TLS: noch selbst ausgestellt. Sobald es ein Let's-Encrypt-Zertifikat für $(md_hostname) gibt"
        hinweis "(e.g. a website with this name and SSL), the certbot hook switches Postfix and Dovecot over." "(z. B. eine Webseite mit diesem Namen und SSL), stellt der certbot-Hook Postfix und Dovecot um."
    fi
    return 0
}

mail_postfix() {
    local datei
    for datei in /etc/postfix/sernuvio_virtual_domains /etc/postfix/sernuvio_virtual_alias_domains /etc/postfix/sernuvio_virtual_mailboxes /etc/postfix/sernuvio_virtual_aliases; do
        [ -f "$datei" ] || : > "$datei"
    done
    # local: relativ zum Queue-Verzeichnis, gilt mit und ohne chroot
    postconf -e \
        'virtual_mailbox_domains = hash:/etc/postfix/sernuvio_virtual_domains' \
        'virtual_alias_domains = hash:/etc/postfix/sernuvio_virtual_alias_domains' \
        'virtual_mailbox_maps = hash:/etc/postfix/sernuvio_virtual_mailboxes' \
        'virtual_alias_maps = hash:/etc/postfix/sernuvio_virtual_aliases' \
        'virtual_transport = lmtp:unix:private/dovecot-lmtp' \
        'smtpd_sasl_type = dovecot' \
        'smtpd_sasl_path = private/auth' \
        'smtpd_sasl_auth_enable = yes' \
        'smtpd_tls_auth_only = yes' \
        'non_smtpd_milters = local:opendkim/opendkim.sock' \
        'milter_protocol = 6' \
        'milter_default_action = accept'
    # Eingehende Mail: erst DKIM, dann Rspamd. Fällt ein Milter aus, wird trotzdem angenommen.
    if command -v rspamd >/dev/null 2>&1; then
        postconf -e 'smtpd_milters = local:opendkim/opendkim.sock, inet:127.0.0.1:11332'
    else
        postconf -e 'smtpd_milters = local:opendkim/opendkim.sock'
    fi

    if [ ! -s /proc/net/if_inet6 ]; then
        postconf -e 'inet_protocols = ipv4'
    fi

    # Ohne Zertifikat in main.cf nimmt Postfix das snakeoil-Paar aus ssl-cert
    if [ -z "$(postconf -h smtpd_tls_cert_file 2>/dev/null)" ] && [ -f /etc/ssl/certs/ssl-cert-snakeoil.pem ]; then
        postconf -e 'smtpd_tls_cert_file = /etc/ssl/certs/ssl-cert-snakeoil.pem' \
                    'smtpd_tls_key_file = /etc/ssl/private/ssl-cert-snakeoil.key' \
                    'smtpd_tls_security_level = may'
    fi

    # Einreichung über 587: nur verschlüsselt und nur angemeldet
    postconf -M 'submission/inet=submission inet n - y - - smtpd' >/dev/null 2>&1
    postconf -P 'submission/inet/syslog_name=postfix/submission' >/dev/null 2>&1
    postconf -P 'submission/inet/smtpd_tls_security_level=encrypt' >/dev/null 2>&1
    postconf -P 'submission/inet/smtpd_sasl_auth_enable=yes' >/dev/null 2>&1
    postconf -P 'submission/inet/smtpd_client_restrictions=permit_sasl_authenticated,reject' >/dev/null 2>&1
    ok "Postfix: virtual domains and alias domains, submission on 587, milter for DKIM and spam" "Postfix: virtuelle Domains und Alias-Domains, Einreichung über 587, Milter für DKIM und Spam"
}

mail_rspamd() {
    if ! command -v rspamd >/dev/null 2>&1; then
        hinweis "Rspamd is missing, the spam filter stays off." "Rspamd fehlt, Spamfilter bleibt aus."
        return 0
    fi
    mkdir -p /etc/rspamd/local.d
    # Milter-Proxy nur lokal; Postfix spricht ihn über 127.0.0.1:11332 an
    cat > /etc/rspamd/local.d/worker-proxy.inc <<'RSP'
# Von Sernuvio geschrieben
bind_socket = "127.0.0.1:11332";
milter = yes;
timeout = 120s;
upstream "local" {
  default = yes;
  self_scan = yes;
}
RSP
    # Redis für Greylisting, Bayes-Lernen und Ratenbegrenzung. Nur lokal; der
    # Port 6379 bleibt in der Firewall ohnehin zu.
    local redis=0
    if command -v redis-server >/dev/null 2>&1; then
        systemctl enable --now redis-server >/dev/null 2>&1 || true
        # Mit Kennwort, sobald redis-secure.sh eines gesetzt hat
        if md_warte_aktiv redis-server 10 \
            && REDISCLI_AUTH="$(cat /etc/sernuvio/redis.pass 2>/dev/null)" redis-cli --no-auth-warning -h 127.0.0.1 ping 2>/dev/null | grep -q PONG; then
            redis=1
        fi
    fi
    if [ "$redis" -eq 1 ]; then
        cat > /etc/rspamd/local.d/redis.conf <<'RSP'
# Von Sernuvio geschrieben: Redis nur auf der Loopback-Adresse; das Kennwort
# ergänzt deploy/redis-secure.sh
servers = "127.0.0.1:6379";
RSP
        # Redis mit Kennwort: sonst könnte jede Webseite auf diesem Server die
        # Lerndaten lesen und löschen. Setzt auch das Kennwort in redis.conf oben.
        # shellcheck source=deploy/redis-secure.sh
        . "$PROJEKT/deploy/redis-secure.sh"
        redis_absichern || hinweis "For now Redis stays without a password (see above)." "Redis bleibt vorerst ohne Kennwort (siehe oben)."
        # Bayes lernt von selbst aus eindeutigen Fällen (sehr hohe oder sehr niedrige Punktzahl)
        cat > /etc/rspamd/local.d/classifier-bayes.conf <<'RSP'
# Von Sernuvio geschrieben
backend = "redis";
autolearn = true;
RSP
        # Schwellen: ab 15 ablehnen, ab 6 markieren (landet per Sieve in Junk), ab 4 Greylisting:
        # der Absender muss es nach ein paar Minuten erneut versuchen, was Spam-Schleudern selten tun.
        cat > /etc/rspamd/local.d/actions.conf <<'RSP'
# Von Sernuvio geschrieben
reject = 15;
add_header = 6;
greylist = 4;
RSP
    else
        rm -f /etc/rspamd/local.d/redis.conf /etc/rspamd/local.d/classifier-bayes.conf
        hinweis "Redis is not running: Rspamd without greylisting and Bayes learning." "Redis läuft nicht: Rspamd ohne Greylisting und ohne Bayes-Lernen."
        cat > /etc/rspamd/local.d/actions.conf <<'RSP'
# Von Sernuvio geschrieben
reject = 15;
add_header = 6;
greylist = null;
RSP
    fi
    cat > /etc/rspamd/local.d/milter_headers.conf <<'RSP'
# Von Sernuvio geschrieben: Spam-Kennzeichen für Sieve und Mailprogramme
use = ["x-spamd-bar", "x-spam-level", "x-spam-status", "authentication-results"];
skip_authenticated = true;
RSP
    # Die Liste der Domains ohne Spamfilter schreibt der Helfer sernuvio-mail
    [ -f /etc/rspamd/local.d/settings.conf ] || echo '# Von Sernuvio geschrieben (sernuvio-mail)' > /etc/rspamd/local.d/settings.conf

    if ! rspamadm configtest >/run/sernuvio-rspamd-test 2>&1; then
        fehler "Invalid Rspamd configuration:" "Rspamd-Konfiguration ungültig:"
        tail -n 8 /run/sernuvio-rspamd-test | sed 's/^/        /' >&2
        rm -f /run/sernuvio-rspamd-test
        return 1
    fi
    rm -f /run/sernuvio-rspamd-test
    if [ "$redis" -eq 1 ]; then
        ok "Rspamd: milter on 127.0.0.1:11332, reject at 15, junk at 6, greylisting at 4 points (Redis)" "Rspamd: Milter auf 127.0.0.1:11332, ablehnen ab 15, Junk ab 6, Greylisting ab 4 Punkten (Redis)"
    else
        ok "Rspamd: milter on 127.0.0.1:11332, reject at 15, junk at 6 points" "Rspamd: Milter auf 127.0.0.1:11332, ablehnen ab 15, Junk ab 6 Punkten"
    fi
}

# Kontingente je Postfach (Dovecot 2.3). Die Grenze steht als userdb-Feld in sernuvio-users,
# der Zähler ist "count". Der Policy-Dienst lässt Postfix eine Mail für ein volles Postfach schon
# beim Empfang ablehnen (wenn der Absender die Größe ankündigt), statt sie später zurückzuschicken.
# Die Datei heißt 89-…, damit mail_plugins vor den protocol-Blöcken der Sieve-Datei steht.
mail_quota() {
    local version datei=/etc/dovecot/conf.d/89-sernuvio-quota.conf
    version="$(md_dovecot_version)"
    if [ -n "$version" ] && [ "$version" != "2.3" ]; then
        rm -f "$datei"
        hinweis "Quotas per mailbox only work with Dovecot 2.3 so far (this is ${version}). Mailboxes have no limit." "Kontingente je Postfach gibt es bisher nur mit Dovecot 2.3 (hier ${version}). Postfächer laufen ohne Grenze."
        return 0
    fi
    cat > "$datei" <<'DOV'
# Von Sernuvio geschrieben: Kontingente je Postfach
mail_plugins = $mail_plugins quota
protocol imap {
  mail_plugins = $mail_plugins imap_quota
}
plugin {
  quota = count:Postfach
  quota_vsizes = yes
  quota_grace = 10%%
  quota_status_success = DUNNO
  quota_status_nouser = DUNNO
  quota_status_overquota = "552 5.2.2 Mailbox is full"
}
service quota-status {
  executable = quota-status -p postfix
  inet_listener {
    address = 127.0.0.1
    port = 12340
  }
  client_limit = 1
}
DOV
    local fehlertext
    fehlertext="$(doveconf -n 2>&1 >/dev/null || true)"
    if printf '%s' "$fehlertext" | grep -qiE 'error|fatal'; then
        fehler "Invalid quota configuration, quotas stay off:" "Kontingent-Konfiguration ungültig, Kontingente bleiben aus:"
        printf '%s\n' "$fehlertext" | sed 's/^/        /' >&2
        rm -f "$datei"
        return 1
    fi
    local regeln
    regeln="$(postconf -h smtpd_recipient_restrictions 2>/dev/null || true)"
    if ! printf '%s' "$regeln" | grep -q '127.0.0.1:12340'; then
        postconf -e "smtpd_recipient_restrictions = ${regeln:+$regeln, }check_policy_service inet:127.0.0.1:12340"
    fi
    ok "Quotas: counter count, rejected on receipt through 127.0.0.1:12340" "Kontingente: Zähler count, Ablehnung schon beim Empfang über 127.0.0.1:12340"
}

# Sieve für Dovecot: Spam in den Ordner Junk und die Abwesenheitsnotizen je Postfach.
# Eigene Datei: ist sie ungültig, wird nur sie entfernt und Mail läuft ohne Sieve weiter.
mail_sieve() {
    local version datei=/etc/dovecot/conf.d/91-sernuvio-sieve.conf
    version="$(md_dovecot_version)"
    if ! dpkg -s dovecot-sieve >/dev/null 2>&1; then
        hinweis "dovecot-sieve is missing: no junk folder and no vacation reply." "dovecot-sieve fehlt: kein Junk-Ordner und keine Abwesenheitsnotiz."
        return 0
    fi

    mkdir -p /etc/dovecot/sieve /var/vmail/sieve
    chown vmail:vmail /var/vmail/sieve
    chmod 0750 /var/vmail/sieve
    cat > /etc/dovecot/sieve/sernuvio-spam.sieve <<'SIEVE'
# Von Sernuvio geschrieben: von Rspamd markierte Mail in den Ordner Junk.
# "stop": Spam bekommt auch keine Abwesenheitsnotiz.
require ["fileinto", "mailbox"];
if anyof (header :contains "X-Spam" "Yes", header :contains "X-Spam-Status" "Yes") {
  fileinto :create "Junk";
  stop;
}
SIEVE

    if [ "$version" = "2.3" ] || [ -z "$version" ]; then
        cat > "$datei" <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.3)
protocol lmtp {
  mail_plugins = $mail_plugins sieve
}
# Skripte außerhalb der Maildirs: im Maildir hielte Dovecot .dovecot.sieve für einen Ordner
plugin {
  sieve = file:/var/vmail/sieve/%d/%n/scripts;active=/var/vmail/sieve/%d/%n/active.sieve
  sieve_before = /etc/dovecot/sieve/sernuvio-spam.sieve
  # Abwesenheitsnotiz aus dem Panel, vor den eigenen Filtern aus dem Webmail. Fehlt die Datei, geht es ohne weiter
  sieve_before2 = file:/var/vmail/sieve/%d/%n/sernuvio-vacation.sieve
}
DOV
    else
        cat > "$datei" <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.4)
protocol lmtp {
  mail_plugins {
    sieve = yes
  }
}
# Skripte außerhalb der Maildirs: im Maildir hielte Dovecot .dovecot.sieve für einen Ordner
sieve_script personal {
  driver = file
  path = /var/vmail/sieve/%{user | domain}/%{user | username}/scripts
  active_path = /var/vmail/sieve/%{user | domain}/%{user | username}/active.sieve
}
sieve_script sernuvio_spam {
  type = before
  driver = file
  path = /etc/dovecot/sieve/sernuvio-spam.sieve
}
sieve_script sernuvio_vacation {
  type = before
  driver = file
  path = /var/vmail/sieve/%{user | domain}/%{user | username}/sernuvio-vacation.sieve
}
DOV
    fi

    local fehlertext
    fehlertext="$(doveconf -n 2>&1 >/dev/null || true)"
    if printf '%s' "$fehlertext" | grep -qiE 'error|fatal'; then
        fehler "Invalid Sieve configuration for Dovecot ${version:-?}, Sieve stays off:" "Sieve-Konfiguration für Dovecot ${version:-?} ungültig, Sieve bleibt aus:"
        printf '%s\n' "$fehlertext" | sed 's/^/        /' >&2
        rm -f "$datei"
        return 1
    fi

    # Das Skript läuft als vmail und darf nicht schreiben: also vorher übersetzen
    if command -v sievec >/dev/null 2>&1 && ! sievec /etc/dovecot/sieve/sernuvio-spam.sieve 2>/run/sernuvio-sievec; then
        fehler "The spam script cannot be compiled:" "Das Spam-Skript lässt sich nicht übersetzen:"
        sed 's/^/        /' /run/sernuvio-sievec >&2
        rm -f /run/sernuvio-sievec
        return 1
    fi
    rm -f /run/sernuvio-sievec
    ok "Sieve: spam goes to Junk, vacation replies per mailbox" "Sieve: Spam nach Junk, Abwesenheitsnotizen je Postfach"
}

# Junk-Lernen: wer eine Mail in den Ordner Junk verschiebt, bringt rspamd bei,
# dass sie Spam ist; wer sie aus Junk herausholt (nicht in den Papierkorb),
# dass sie keiner ist. IMAPSieve ruft dafür rspamc über die Pipe-Erweiterung.
# rspamc spricht mit dem Controller auf 127.0.0.1:11334, der lokal ohne Kennwort
# lernen lässt. Eigene Datei: ist sie ungültig, wird nur sie entfernt.
mail_junk_lernen() {
    local version datei=/etc/dovecot/conf.d/92-sernuvio-junk-learn.conf bin=/etc/dovecot/sieve/bin
    version="$(md_dovecot_version)"
    if ! dpkg -s dovecot-sieve >/dev/null 2>&1 || ! command -v rspamc >/dev/null 2>&1; then
        rm -f "$datei"
        hinweis "Junk learning skipped (dovecot-sieve or rspamc is missing)." "Junk-Lernen übersprungen (dovecot-sieve oder rspamc fehlt)."
        return 0
    fi

    mkdir -p /etc/dovecot/sieve "$bin"
    # Die Skripte laufen als vmail (der IMAP-Prozess): lesen ja, schreiben nein
    cat > "$bin/sernuvio-learn-spam.sh" <<'SH'
#!/bin/sh
# Von Sernuvio geschrieben: in Junk verschoben → Spam lernen
exec /usr/bin/rspamc -h 127.0.0.1:11334 learn_spam >/dev/null 2>&1
SH
    cat > "$bin/sernuvio-learn-ham.sh" <<'SH'
#!/bin/sh
# Von Sernuvio geschrieben: aus Junk herausgeholt → kein Spam lernen
exec /usr/bin/rspamc -h 127.0.0.1:11334 learn_ham >/dev/null 2>&1
SH
    sed -i "s#/usr/bin/rspamc#$(command -v rspamc)#" "$bin/sernuvio-learn-spam.sh" "$bin/sernuvio-learn-ham.sh"
    chown root:root "$bin" "$bin"/sernuvio-learn-*.sh
    chmod 0755 "$bin" "$bin"/sernuvio-learn-*.sh

    cat > /etc/dovecot/sieve/sernuvio-learn-spam.sieve <<'SIEVE'
# Von Sernuvio geschrieben: Mail wurde in Junk verschoben oder kopiert
require ["vnd.dovecot.pipe", "copy", "imapsieve"];
pipe :copy "sernuvio-learn-spam.sh";
SIEVE
    cat > /etc/dovecot/sieve/sernuvio-learn-ham.sieve <<'SIEVE'
# Von Sernuvio geschrieben: Mail wurde aus Junk geholt. In den Papierkorb ist
# Löschen, nicht „kein Spam“; Verschieben innerhalb von Junk zählt nicht.
require ["vnd.dovecot.pipe", "copy", "imapsieve", "environment", "variables"];
if environment :matches "imap.mailbox" "*" {
  set "ziel" "${1}";
}
if anyof (string :is "${ziel}" "Trash", string :is "${ziel}" "Papierkorb", string :is "${ziel}" "Deleted Messages", string :is "${ziel}" "Junk") {
  stop;
}
pipe :copy "sernuvio-learn-ham.sh";
SIEVE

    if [ "$version" = "2.3" ] || [ -z "$version" ]; then
        cat > "$datei" <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.3): Junk-Lernen über IMAPSieve
protocol imap {
  mail_plugins = $mail_plugins imap_sieve
}
plugin {
  sieve_plugins = sieve_imapsieve sieve_extprograms
  sieve_global_extensions = +vnd.dovecot.pipe +vnd.dovecot.environment
  sieve_pipe_bin_dir = /etc/dovecot/sieve/bin

  # Von anderswo nach Junk
  imapsieve_mailbox1_name = Junk
  imapsieve_mailbox1_causes = COPY APPEND
  imapsieve_mailbox1_before = file:/etc/dovecot/sieve/sernuvio-learn-spam.sieve

  # Aus Junk heraus
  imapsieve_mailbox2_name = *
  imapsieve_mailbox2_from = Junk
  imapsieve_mailbox2_causes = COPY
  imapsieve_mailbox2_before = file:/etc/dovecot/sieve/sernuvio-learn-ham.sieve
}
DOV
    else
        cat > "$datei" <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.4): Junk-Lernen über IMAPSieve
protocol imap {
  mail_plugins {
    imap_sieve = yes
  }
}
sieve_plugins {
  sieve_imapsieve = yes
  sieve_extprograms = yes
}
sieve_global_extensions {
  vnd.dovecot.pipe = yes
  vnd.dovecot.environment = yes
}
sieve_pipe_bin_dir = /etc/dovecot/sieve/bin
namespace inbox {
  # Von anderswo nach Junk
  mailbox Junk {
    sieve_script sernuvio_learn_spam {
      type = before
      cause = copy append
      path = /etc/dovecot/sieve/sernuvio-learn-spam.sieve
    }
  }
}
# Aus Junk heraus
imapsieve_from Junk {
  sieve_script sernuvio_learn_ham {
    type = before
    cause = copy
    path = /etc/dovecot/sieve/sernuvio-learn-ham.sieve
  }
}
DOV
    fi

    local fehlertext
    fehlertext="$(doveconf -n 2>&1 >/dev/null || true)"
    if printf '%s' "$fehlertext" | grep -qiE 'error|fatal'; then
        fehler "Junk learning is invalid for Dovecot ${version:-?}, it stays off:" "Junk-Lernen für Dovecot ${version:-?} ungültig, bleibt aus:"
        printf '%s\n' "$fehlertext" | sed 's/^/        /' >&2
        rm -f "$datei"
        return 1
    fi

    # Die Skripte laufen als vmail und dürfen nicht schreiben: also vorher übersetzen. sievec fragt einen laufenden
    # Dovecot nach den Einstellungen, der muss die neuen deshalb schon kennen.
    local skript
    if systemctl is-active --quiet dovecot 2>/dev/null; then
        systemctl reload dovecot >/dev/null 2>&1 || true
        sleep 1
    fi
    for skript in sernuvio-learn-spam sernuvio-learn-ham; do
        if command -v sievec >/dev/null 2>&1 \
            && ! sievec -x '+vnd.dovecot.pipe +vnd.dovecot.environment' "/etc/dovecot/sieve/$skript.sieve" 2>/run/sernuvio-sievec; then
            fehler "The script $skript cannot be compiled, junk learning stays off:" "Das Skript $skript lässt sich nicht übersetzen, Junk-Lernen bleibt aus:"
            sed 's/^/        /' /run/sernuvio-sievec >&2
            rm -f /run/sernuvio-sievec "$datei"
            return 1
        fi
    done
    rm -f /run/sernuvio-sievec
    ok "Junk learning: moving mail to Junk teaches spam, moving it out teaches no spam (rspamd)" "Junk-Lernen: in Junk verschieben lernt Spam, herausholen lernt kein Spam (rspamd)"
}

mail_dovecot() {
    local version
    version="$(md_dovecot_version)"

    if [ "$version" = "2.3" ] || [ -z "$version" ]; then
        cat > /etc/dovecot/conf.d/90-sernuvio.conf <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.3)
mail_location = maildir:/var/vmail/%d/%n
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
DOV
        # userdb ebenfalls aus der Datei: nur so kommt das Kontingent je Postfach an
        # (Feld userdb_quota_rule). uid, gid und home bleiben fest.
        cat > /etc/dovecot/conf.d/auth-sernuvio.conf.ext <<'DOV'
# Von Sernuvio geschrieben: Konten aus /etc/dovecot/sernuvio-users
passdb {
  driver = passwd-file
  args = /etc/dovecot/sernuvio-users
}
userdb {
  driver = passwd-file
  args = /etc/dovecot/sernuvio-users
  default_fields = uid=vmail gid=vmail home=/var/vmail/%d/%n
}
DOV
        # Ältere Zeilen (nur Benutzer und Passwort) findet diese userdb nicht: auf sieben Felder ergänzen
        if [ -f /etc/dovecot/sernuvio-users ]; then
            sed -i -E 's#^([^:]+:\{[A-Z0-9-]+\}[^:]*)$#\1::::::#' /etc/dovecot/sernuvio-users
        fi
    else
        # Dovecot 2.4 (Debian 13): neue Schreibweise für Postfächer, Passdb und Variablen
        cat > /etc/dovecot/conf.d/90-sernuvio.conf <<'DOV'
# Von Sernuvio geschrieben (Dovecot 2.4)
mail_driver = maildir
# Nicht im Maildir: Dovecot legt dort Ordner an, die sonst als Mailordner erschienen
mail_home = /var/vmail/sieve/%{user | domain}/%{user | username}
mail_path = /var/vmail/%{user | domain}/%{user | username}
# Debian legt den Posteingang sonst nach /var/mail und kürzt bei der Zustellung die Domain weg. Leer lassen hilft nicht: Dann heißt er .INBOX
mail_inbox_path = /var/vmail/%{user | domain}/%{user | username}
# Sonst übersieht Dovecot, was andere ablegen: übernommene Mails, zurückgespielte Sicherungen
maildir_very_dirty_syncs = no
protocol lmtp {
  auth_username_format = %{user | lower}
}
service auth {
  unix_listener /var/spool/postfix/private/auth {
    mode = 0660
    user = postfix
    group = postfix
  }
}
service lmtp {
  unix_listener /var/spool/postfix/private/dovecot-lmtp {
    mode = 0600
    user = postfix
    group = postfix
  }
}
DOV
        cat > /etc/dovecot/conf.d/auth-sernuvio.conf.ext <<'DOV'
# Von Sernuvio geschrieben: Konten aus /etc/dovecot/sernuvio-users
passdb passwd-file {
  passwd_file_path = /etc/dovecot/sernuvio-users
}
userdb static {
  fields {
    uid = vmail
    gid = vmail
    home = /var/vmail/sieve/%{user | domain}/%{user | username}
  }
}
DOV
    fi

    # Ohne IPv6 scheitert die Vorgabe "listen = *, ::" beim Start
    if [ ! -s /proc/net/if_inet6 ]; then
        printf '%s\n' '# Server ohne IPv6' 'listen = *' >> /etc/dovecot/conf.d/90-sernuvio.conf
    fi

    if [ -f /etc/dovecot/conf.d/10-auth.conf ]; then
        sed -i 's|^!include auth-system.conf.ext|#!include auth-system.conf.ext|' /etc/dovecot/conf.d/10-auth.conf
        grep -q '^!include auth-sernuvio.conf.ext' /etc/dovecot/conf.d/10-auth.conf \
            || echo '!include auth-sernuvio.conf.ext' >> /etc/dovecot/conf.d/10-auth.conf
    fi
    touch /etc/dovecot/sernuvio-users
    chown root:dovecot /etc/dovecot/sernuvio-users 2>/dev/null || true
    chmod 0640 /etc/dovecot/sernuvio-users

    # Konfiguration prüfen, bevor der Dienst neu startet
    local fehlertext
    if ! fehlertext="$(doveconf -n 2>&1 >/dev/null)" || [ -n "$fehlertext" ]; then
        if printf '%s' "$fehlertext" | grep -qiE 'error|fatal'; then
            fehler "Invalid Dovecot configuration (version ${version:-?}):" "Dovecot-Konfiguration ungültig (Version ${version:-?}):"
            printf '%s\n' "$fehlertext" | sed 's/^/        /' >&2
            return 1
        fi
    fi
    ok "Dovecot ${version:-?}: mailboxes in /var/vmail, login through Sernuvio" "Dovecot ${version:-?}: Postfächer unter /var/vmail, Anmeldung über Sernuvio"
}

mail_opendkim() {
    mkdir -p /etc/opendkim/keys /var/spool/postfix/opendkim
    if id opendkim >/dev/null 2>&1; then
        chown opendkim:opendkim /var/spool/postfix/opendkim
        chmod 0750 /var/spool/postfix/opendkim
        # Postfix muss den Socket erreichen
        id -nG postfix 2>/dev/null | grep -qw opendkim || usermod -aG opendkim postfix || true
    fi
    touch /etc/opendkim/sernuvio_keytable /etc/opendkim/sernuvio_signingtable

    if [ -f /etc/opendkim.conf ]; then
        sed -i -e 's|^\(Socket\s\)|#\1|' -e 's|^\(KeyTable\s\)|#\1|' \
               -e 's|^\(SigningTable\s\)|#\1|' -e 's|^\(UMask\s\)|#\1|' /etc/opendkim.conf
        if ! grep -q '^# Sernuvio' /etc/opendkim.conf; then
            cat >> /etc/opendkim.conf <<'DKIM'

# Sernuvio
KeyTable /etc/opendkim/sernuvio_keytable
SigningTable refile:/etc/opendkim/sernuvio_signingtable
Socket local:/var/spool/postfix/opendkim/opendkim.sock
UMask 007
DKIM
        elif ! grep -q '^UMask 007' /etc/opendkim.conf; then
            echo 'UMask 007' >> /etc/opendkim.conf
        fi
    fi

    # Debian/Ubuntu geben den Socket auf der Kommandozeile mit (/etc/default/opendkim),
    # und der überschreibt die Konfigurationsdatei. Deshalb auch dort setzen.
    if [ -f /etc/default/opendkim ]; then
        if grep -q '^SOCKET=' /etc/default/opendkim; then
            sed -i 's|^SOCKET=.*|SOCKET=local:/var/spool/postfix/opendkim/opendkim.sock|' /etc/default/opendkim
        else
            echo 'SOCKET=local:/var/spool/postfix/opendkim/opendkim.sock' >> /etc/default/opendkim
        fi
        local gen
        for gen in /lib/opendkim/opendkim.service.generate /usr/lib/opendkim/opendkim.service.generate; do
            if [ -x "$gen" ]; then
                "$gen" >/dev/null 2>&1 || true
                break
            fi
        done
        systemctl daemon-reload >/dev/null 2>&1 || true
    fi

    if command -v opendkim >/dev/null 2>&1 && ! opendkim -n >/dev/null 2>&1; then
        fehler "Invalid OpenDKIM configuration:" "OpenDKIM-Konfiguration ungültig:"
        opendkim -n 2>&1 | sed 's/^/        /' >&2
        return 1
    fi
    ok "OpenDKIM: socket inside the Postfix chroot, tables from Sernuvio" "OpenDKIM: Socket im Postfix-Käfig, Tabellen aus Sernuvio"
}

# --------------------------------------------------------------------------
# Webmail (Roundcube) unter /webmail/ auf der Adresse der Oberfläche
# --------------------------------------------------------------------------

# Feste Version mit Prüfsumme von roundcube.net/download. Für ein Update beide Werte ändern.
RC_VERSION=1.7.7
RC_SHA256=cc9358a27cda7b3e62c4b6758897bc0f132fe58420d02b2e842be7e10a1dd3fb
RC_URL="https://github.com/roundcube/roundcubemail/releases/download/$RC_VERSION/roundcubemail-$RC_VERSION-complete.tar.gz"
RC_DIR=/opt/sernuvio-webmail
RC_DATA=/var/lib/sernuvio-webmail
RC_CONF=/etc/sernuvio/webmail
RC_USER=sernuvio-webmail
RC_SOCKET=/run/php/sernuvio-webmail.sock

# Filterregeln im Webmail: ManageSieve, nur auf 127.0.0.1. Von außen braucht es niemand, und jeder offene
# Port mit Anmeldung ist einer mehr zum Durchprobieren.
webmail_filter() {
    local version datei=/etc/dovecot/conf.d/93-sernuvio-managesieve.conf neu=0
    version="$(md_dovecot_version)"
    if ! grep -q 'sernuvio-vacation.sieve' /etc/dovecot/conf.d/91-sernuvio-sieve.conf 2>/dev/null; then
        return 1
    fi
    if ! dpkg -s dovecot-managesieved >/dev/null 2>&1; then
        neu=1
        # Zuerst die Einstellung: Das Paket startet Dovecot neu und lauschte sonst kurz auf allen Adressen
        rm -f "$datei"
    fi
    local adresse=address
    [ "$version" = "2.3" ] || [ -z "$version" ] || adresse=listen
    # Ältere Fassung: Port 2000 schließen und seine Freigabe in der Firewall zurücknehmen
    sieve_port_schliessen || true
    cat > "$datei" <<DOV
# Von Sernuvio geschrieben: Filterregeln für das Webmail
service managesieve-login {
  inet_listener sieve {
    $adresse = 127.0.0.1
    port = 4190
  }
  # Debian 13 öffnet ihn sonst auf allen Adressen
  inet_listener sieve_deprecated {
    port = 0
  }
}
DOV
    [ "$neu" -eq 0 ] || pakete_installieren dovecot-managesieved
    local fehlertext
    fehlertext="$(doveconf -n 2>&1 >/dev/null || true)"
    if ! dpkg -s dovecot-managesieved >/dev/null 2>&1 || printf '%s' "$fehlertext" | grep -qiE 'error|fatal'; then
        hinweis "Filter rules in webmail stay off (dovecot-managesieved)." "Filterregeln im Webmail bleiben aus (dovecot-managesieved)."
        printf '%s\n' "$fehlertext" | sed 's/^/        /' >&2
        rm -f "$datei"
        [ "$neu" -eq 0 ] || DEBIAN_FRONTEND=noninteractive apt-get remove -y dovecot-managesieved >/dev/null 2>&1 || true
        return 1
    fi
    systemctl restart dovecot >/dev/null 2>&1 || true
    ok "Filter rules in webmail (ManageSieve on 127.0.0.1)" "Filterregeln im Webmail (ManageSieve auf 127.0.0.1)"
}

webmail_einrichten() {
    schritt "Webmail (Roundcube $RC_VERSION)"

    if [ "$PM" != apt ]; then
        hinweis "Webmail is only set up on Debian/Ubuntu. Skipped." "Webmail wird nur auf Debian/Ubuntu eingerichtet. Übersprungen."
        return 0
    fi
    if ! command -v dovecot >/dev/null 2>&1; then
        hinweis "No webmail without mail. Skipped." "Ohne Mail kein Webmail. Übersprungen."
        return 0
    fi
    local v="${PHPVER:-}"
    if [ -z "$v" ]; then
        v="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    fi
    if [ -z "$v" ]; then
        fehler "Unknown PHP version, webmail skipped." "PHP-Version unbekannt, Webmail übersprungen."
        return 1
    fi
    pakete_installieren "php$v-fpm" "php$v-intl" "php$v-mbstring" "php$v-xml" "php$v-sqlite3" "php$v-zip" "php$v-gd" "php$v-curl" sqlite3 curl

    getent passwd "$RC_USER" >/dev/null || useradd -r -M -d "$RC_DATA" -s /usr/sbin/nologin "$RC_USER" 2>/dev/null || true

    # Programm: root-eigen, je Version ein eigener Ordner, "current" zeigt auf die aktive
    local release="$RC_DIR/releases/$RC_VERSION"
    if [ ! -f "$release/index.php" ]; then
        local tmp
        tmp="$(mktemp -d)"
        if ! curl -fsSL --max-time 300 -o "$tmp/rc.tar.gz" "$RC_URL"; then
            fehler "Roundcube could not be downloaded: $RC_URL" "Roundcube ließ sich nicht herunterladen: $RC_URL"
            rm -rf "$tmp"
            return 1
        fi
        if [ "$(sha256sum "$tmp/rc.tar.gz" | cut -d' ' -f1)" != "$RC_SHA256" ]; then
            fehler "The checksum of Roundcube does not match. Stopped, nothing installed." "Prüfsumme von Roundcube stimmt nicht. Abbruch, nichts installiert."
            rm -rf "$tmp"
            return 1
        fi
        mkdir -p "$RC_DIR/releases"
        tar -xzf "$tmp/rc.tar.gz" -C "$tmp" --no-same-owner
        rm -rf "$release"
        mv "$tmp/roundcubemail-$RC_VERSION" "$release"
        rm -rf "$tmp"
        chown -R root:root "$release"
        chmod -R u=rwX,go=rX "$release"
        # Der Installer von Roundcube bleibt außen vor: nicht über den Webserver erreichbar
        rm -rf "$release/installer"
        ok "Roundcube $RC_VERSION downloaded and checked (SHA-256)" "Roundcube $RC_VERSION heruntergeladen und geprüft (SHA-256)"
    fi

    # Daten außerhalb des Programmordners: Datenbank, temporäre Dateien, Protokolle
    mkdir -p "$RC_DATA/db" "$RC_DATA/temp" "$RC_DATA/logs" "$RC_CONF"
    chown -R "$RC_USER:$RC_USER" "$RC_DATA"
    chmod 0750 "$RC_DATA" "$RC_DATA/db" "$RC_DATA/temp" "$RC_DATA/logs"

    # Konfiguration: einmal geschrieben, der Schlüssel bleibt bei weiteren Läufen erhalten
    if [ ! -f "$RC_CONF/config.inc.php" ]; then
        local des
        des="$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 24)"
        cat > "$RC_CONF/config.inc.php" <<RCCONF
<?php
// Von Sernuvio geschrieben (install.sh). Eigene Ergänzungen sind möglich, die Datei wird nicht überschrieben.
\$config = [];
\$config['db_dsnw'] = 'sqlite:///$RC_DATA/db/roundcube.sqlite?mode=0640';
// Dovecot und Postfix auf demselben Server. Lokal gilt die Verbindung als sicher.
\$config['imap_host'] = 'localhost:143';
\$config['smtp_host'] = 'tls://localhost:587';
\$config['smtp_user'] = '%u';
\$config['smtp_pass'] = '%p';
\$config['smtp_conn_options'] = ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]];
\$config['des_key'] = '$des';
\$config['product_name'] = 'Webmail';
\$config['support_url'] = '';
\$config['skin'] = 'elastic';
\$config['plugins'] = ['archive', 'zipdownload', 'markasjunk'];
\$config['junk_mbox'] = 'Junk';
\$config['create_default_folders'] = true;
\$config['temp_dir'] = '$RC_DATA/temp/';
\$config['log_dir'] = '$RC_DATA/logs/';
\$config['enable_installer'] = false;
\$config['session_lifetime'] = 30;
\$config['ip_check'] = true;
\$config['login_rate_limit'] = 3;
RCCONF
        ok "Configuration written: $RC_CONF/config.inc.php" "Konfiguration geschrieben: $RC_CONF/config.inc.php"
    fi
    # Kennwort und Filter im Webmail. Eigene Datei, bei jedem Lauf neu: config.inc.php gehört dem Betreiber
    local plugins="'password'"
    if webmail_filter; then
        plugins="'password', 'managesieve'"
    fi
    install -o root -g root -m 0644 "$PROJEKT/deploy/roundcube-password.php" "$release/plugins/password/drivers/sernuvio.php"
    php "$PROJEKT/deploy/roundcube-skin.php" "$release" || hinweis "Webmail keeps its own colours (roundcube-skin.php)." "Das Webmail behält seine eigenen Farben (roundcube-skin.php)."
    cat > "$RC_CONF/sernuvio.inc.php" <<RCEXTRA
<?php
// Von Sernuvio geschrieben (install.sh), wird bei jedem Lauf ersetzt.
\$config['plugins'] = array_values(array_unique(array_merge((array) (\$config['plugins'] ?? []), [$plugins])));
\$config['password_driver'] = 'sernuvio';
\$config['password_confirm_current'] = true;
\$config['password_minimum_length'] = 12;
\$config['managesieve_host'] = 'localhost:4190';
\$config['managesieve_default'] = '';
\$config['managesieve_vacation'] = 1;
RCEXTRA
    if ! grep -q 'sernuvio.inc.php' "$RC_CONF/config.inc.php"; then
        printf '\n// Kennwort und Filterregeln\nif (is_file(%s)) {\n    include %s;\n}\n' "'$RC_CONF/sernuvio.inc.php'" "'$RC_CONF/sernuvio.inc.php'" >> "$RC_CONF/config.inc.php"
    fi
    chown root:"$RC_USER" "$RC_CONF/sernuvio.inc.php"
    chmod 0640 "$RC_CONF/sernuvio.inc.php"
    chown root:"$RC_USER" "$RC_CONF/config.inc.php"
    chmod 0640 "$RC_CONF/config.inc.php"
    ln -sfn "$RC_CONF/config.inc.php" "$release/config/config.inc.php"

    # Datenbank anlegen oder auf den Stand der Version bringen
    if [ ! -s "$RC_DATA/db/roundcube.sqlite" ]; then
        sqlite3 "$RC_DATA/db/roundcube.sqlite" < "$release/SQL/sqlite.initial.sql" \
            || { fehler "The Roundcube database could not be created." "Roundcube-Datenbank ließ sich nicht anlegen."; return 1; }
        chown "$RC_USER:$RC_USER" "$RC_DATA/db/roundcube.sqlite"
        chmod 0640 "$RC_DATA/db/roundcube.sqlite"
    else
        su -s /bin/sh "$RC_USER" -c "php '$release/bin/updatedb.sh' --package=roundcube --dir='$release/SQL'" >/dev/null 2>&1 \
            || hinweis "Roundcube database: the update reported an error (bin/updatedb.sh)." "Roundcube-Datenbank: Aktualisierung meldete einen Fehler (bin/updatedb.sh)."
    fi
    ln -sfn "$release" "$RC_DIR/current"

    # Eigener PHP-FPM-Pool, eigener Benutzer, eng gefasstes open_basedir
    local pool="/etc/php/$v/fpm/pool.d/sernuvio-webmail.conf" web="${WEBUSER:-www-data}"
    cat > "$pool" <<POOL
; Von Sernuvio geschrieben: Webmail (Roundcube)
[sernuvio-webmail]
user = $RC_USER
group = $RC_USER
listen = $RC_SOCKET
listen.owner = $web
listen.group = $web
listen.mode = 0660
pm = ondemand
pm.max_children = 10
pm.process_idle_timeout = 60s
php_admin_value[open_basedir] = $RC_DIR/:$RC_CONF/:$RC_DATA/:/tmp/:/usr/share/php/:/dev/urandom
php_admin_value[upload_max_filesize] = 25M
php_admin_value[post_max_size] = 30M
php_admin_value[memory_limit] = 256M
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $RC_DATA/logs/php-error.log
php_admin_value[session.save_path] = $RC_DATA/temp
POOL
    if ! "php-fpm$v" -t >/dev/null 2>&1; then
        fehler "PHP-FPM rejects the webmail pool:" "PHP-FPM lehnt den Webmail-Pool ab:"
        "php-fpm$v" -t 2>&1 | tail -n 5 | sed 's/^/        /' >&2
        rm -f "$pool"
        return 1
    fi
    systemctl reload "php$v-fpm" >/dev/null 2>&1 || systemctl restart "php$v-fpm" >/dev/null 2>&1 || true
    ok "PHP-FPM pool sernuvio-webmail ($RC_SOCKET)" "PHP-FPM-Pool sernuvio-webmail ($RC_SOCKET)"

    webmail_vhost || return 1
    ok "Webmail available under /webmail/ on the address of the panel" "Webmail erreichbar unter /webmail/ auf der Adresse der Oberfläche"
}

# Bindet /webmail/ in den vHost der Oberfläche ein: eine eigene Datei, im vHost nur eine
# Zeile. Lehnt der Webserver die Konfiguration ab, wird der vHost zurückgesetzt.
webmail_vhost() {
    local vhost=""
    if command -v nginx >/dev/null 2>&1 && { [ -f /etc/nginx/sites-available/sernuvio.conf ] || [ -f /etc/nginx/conf.d/sernuvio.conf ]; }; then
        vhost=/etc/nginx/sites-available/sernuvio.conf
        [ -f "$vhost" ] || vhost=/etc/nginx/conf.d/sernuvio.conf
        mkdir -p /etc/nginx/snippets
        cat > /etc/nginx/snippets/sernuvio-webmail.conf <<NGX
# Von Sernuvio geschrieben: Webmail (Roundcube) unter /webmail/
# Roundcube ab 1.7 liefert nur public_html aus: index.php, dazu static.php für Skins
# und Skripte (über PATH_INFO). Konfiguration und Bibliotheken liegen außerhalb.
location = /webmail { return 301 /webmail/; }
location ^~ /webmail/ {
    alias $RC_DIR/current/public_html/;
    index index.php;
    client_max_body_size 30m;

    location = /webmail/favicon.ico { return 301 /webmail/static.php/skins/elastic/images/favicon.ico; }
    location ~ ^/webmail/((?:index|static)\\.php)(/.*)?\$ {
        fastcgi_split_path_info ^/webmail/((?:index|static)\\.php)(/.*)?\$;
        fastcgi_pass unix:$RC_SOCKET;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $RC_DIR/current/public_html/\$fastcgi_script_name;
        fastcgi_param SCRIPT_NAME /webmail/\$fastcgi_script_name;
        fastcgi_param PATH_INFO \$fastcgi_path_info;
        fastcgi_read_timeout 120;
    }
    # Alles andere mit .php, auch installer.php, nicht
    location ~ \\.php { return 404; }
    location ~ /\\. { deny all; }
}
NGX
        if ! grep -q 'sernuvio-webmail' "$vhost"; then
            cp -p "$vhost" "$vhost.vor-webmail"
            awk '
                /^[[:space:]]*location \/ \{/ && !getan {
                    print "    # sernuvio-webmail"
                    print "    include /etc/nginx/snippets/sernuvio-webmail.conf;"
                    print ""
                    getan = 1
                }
                { print }
            ' "$vhost" > "$vhost.neu" && mv "$vhost.neu" "$vhost"
        fi
        if nginx -t >/dev/null 2>&1; then
            systemctl reload nginx >/dev/null 2>&1 || true
            return 0
        fi
        fehler "nginx rejects the webmail include, virtual host restored:" "nginx lehnt die Webmail-Einbindung ab, vHost zurückgesetzt:"
        nginx -t 2>&1 | tail -n 4 | sed 's/^/        /' >&2
        [ -f "$vhost.vor-webmail" ] && mv "$vhost.vor-webmail" "$vhost"
        return 1
    fi

    if command -v apachectl >/dev/null 2>&1 && { [ -f /etc/apache2/sites-available/sernuvio.conf ] || [ -f /etc/httpd/conf.d/sernuvio.conf ]; }; then
        vhost=/etc/apache2/sites-available/sernuvio.conf
        [ -f "$vhost" ] || vhost=/etc/httpd/conf.d/sernuvio.conf
        cat > "$RC_CONF/apache.conf" <<APA
# Von Sernuvio geschrieben: Webmail (Roundcube) unter /webmail/, nur public_html
Alias /webmail $RC_DIR/current/public_html
<Directory $RC_DIR/current/public_html>
    Require all granted
    AllowOverride None
    Options -Indexes +FollowSymLinks
    DirectoryIndex index.php
    AcceptPathInfo On
</Directory>
<LocationMatch "^/webmail/installer\\.php">
    Require all denied
</LocationMatch>
# Location wird zuletzt ausgewertet und gewinnt gegen den PHP-Handler der Oberfläche
<LocationMatch "^/webmail/(index|static)\\.php">
    SetHandler "proxy:unix:$RC_SOCKET|fcgi://localhost"
</LocationMatch>
APA
        if ! grep -q 'sernuvio-webmail' "$vhost"; then
            cp -p "$vhost" "$vhost.vor-webmail"
            awk -v conf="$RC_CONF/apache.conf" '
                /^[[:space:]]*<\/VirtualHost>/ && !getan {
                    print "    # sernuvio-webmail"
                    print "    Include " conf
                    getan = 1
                }
                { print }
            ' "$vhost" > "$vhost.neu" && mv "$vhost.neu" "$vhost"
        fi
        command -v a2enmod >/dev/null 2>&1 && { a2enmod alias proxy_fcgi >/dev/null 2>&1 || true; }
        if apachectl configtest >/dev/null 2>&1; then
            systemctl reload apache2 >/dev/null 2>&1 || systemctl reload httpd >/dev/null 2>&1 || true
            return 0
        fi
        fehler "Apache rejects the webmail include, virtual host restored:" "Apache lehnt die Webmail-Einbindung ab, vHost zurückgesetzt:"
        apachectl configtest 2>&1 | tail -n 4 | sed 's/^/        /' >&2
        [ -f "$vhost.vor-webmail" ] && mv "$vhost.vor-webmail" "$vhost"
        return 1
    fi

    hinweis "No virtual host of the panel found (--no-panel?). Webmail is installed but not linked." "Kein vHost der Oberfläche gefunden (--no-panel?). Webmail ist installiert, aber nicht eingebunden."
    return 0
}
