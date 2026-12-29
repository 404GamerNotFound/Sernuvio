#!/usr/bin/env bash
# Kalender und Kontakte zu jedem Postfach (Radicale). Eingebunden von install.sh, braucht die Mail von diesem Server.
# Der Dienst lauscht nur auf 127.0.0.1; nach außen geht er über die Webseite der Mail-Domain unter /.well-known/dav/,
# also mit deren Zertifikat. Den Weg dorthin trägt Core\MailSetup in die Webserver-Konfiguration ein.

KAL_USER=sernuvio-dav
KAL_DATA=/var/lib/sernuvio-dav

kalender_einrichten() {
    schritt "Calendar and contacts (Radicale)" "Kalender und Kontakte (Radicale)"
    if [ "$PM" != apt ]; then
        hinweis "Debian and Ubuntu only. Skipped." "Nur auf Debian und Ubuntu. Übersprungen."
        return 0
    fi
    if ! command -v doveadm >/dev/null 2>&1; then
        hinweis "Without a mail server on this server there are no mailboxes for it. Skipped." "Ohne Mailserver auf diesem Server gibt es keine Postfächer dafür. Übersprungen."
        return 0
    fi
    # Nur die Bibliothek: das Paket „radicale“ brächte einen eigenen Dienst mit
    if ! python3 -c 'import radicale' >/dev/null 2>&1; then
        DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends python3-radicale >/dev/null || true
    fi
    if ! python3 -c 'import radicale' >/dev/null 2>&1; then
        fehler "Radicale could not be installed (package python3-radicale)." "Radicale ließ sich nicht installieren (Paket python3-radicale)."
        return 1
    fi
    id "$KAL_USER" >/dev/null 2>&1 || useradd --system --user-group --home-dir "$KAL_DATA" --shell /usr/sbin/nologin "$KAL_USER"
    install -d -o "$KAL_USER" -g "$KAL_USER" -m 0700 "$KAL_DATA"
    # Nach einem Zurückspielen der Sicherung gehören die Dateien noch niemandem
    chown -R "$KAL_USER:$KAL_USER" "$KAL_DATA"
    install -d -o root -g root -m 0755 /usr/local/lib/sernuvio
    install -o root -g root -m 0644 "$PROJEKT/deploy/sernuvio_radicale.py" /usr/local/lib/sernuvio/sernuvio_radicale.py
    # Keine Geheimnisse darin; /etc/sernuvio selbst darf der Dienst nicht betreten
    rm -f /etc/sernuvio/radicale.conf
    cat > /usr/local/lib/sernuvio/radicale.conf <<CONF
# Von Sernuvio geschrieben (install.sh). Wird bei jedem Lauf neu geschrieben.
[server]
hosts = 127.0.0.1:5232
max_connections = 40
max_content_length = 20000000
[auth]
type = sernuvio_radicale
realm = Sernuvio
[rights]
type = owner_only
[storage]
filesystem_folder = $KAL_DATA/collections
[logging]
level = warning
CONF
    chmod 0644 /usr/local/lib/sernuvio/radicale.conf
    local namen=Calendar,Contacts
    case "${LANG:-}" in de*) namen=Kalender,Kontakte ;; es*) namen=Calendario,Contactos ;; fr*) namen=Calendrier,Contacts ;; esac
    cat > /etc/systemd/system/sernuvio-dav.service <<UNIT
# Von Sernuvio geschrieben (install.sh)
[Unit]
Description=Kalender und Kontakte (Sernuvio)
After=network.target dovecot.service
[Service]
User=$KAL_USER
Environment=PYTHONPATH=/usr/local/lib/sernuvio "SERNUVIO_DAV_NAMES=$namen"
ExecStart=/usr/bin/python3 -m radicale --config /usr/local/lib/sernuvio/radicale.conf
Restart=on-failure
UMask=0077
MemoryMax=512M
TasksMax=128
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=yes
PrivateTmp=yes
PrivateDevices=yes
ReadWritePaths=$KAL_DATA
InaccessiblePaths=-/var/www -/var/vmail
RestrictAddressFamilies=AF_INET AF_INET6 AF_UNIX
[Install]
WantedBy=multi-user.target
UNIT
    systemctl daemon-reload
    systemctl enable sernuvio-dav >/dev/null 2>&1 || true
    systemctl restart sernuvio-dav || true
    local i
    for ((i = 0; i < 15; i++)); do
        if curl -s -m 3 -o /dev/null http://127.0.0.1:5232/.web/; then
            : > /etc/sernuvio/calendar
            chmod 0644 /etc/sernuvio/calendar
            ok "Calendar and contacts are running. They are available on every website with HTTPS whose domain has mailboxes here." "Kalender und Kontakte laufen. Erreichbar über jede Webseite mit HTTPS, deren Domain hier Postfächer hat."
            return 0
        fi
        sleep 1
    done
    fehler "The calendar service does not start. Last messages:" "Der Kalender-Dienst startet nicht. Letzte Meldungen:"
    journalctl -u sernuvio-dav -n 15 --no-pager 2>/dev/null | sed 's/^/      /'
    return 1
}
