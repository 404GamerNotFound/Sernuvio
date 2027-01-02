# shellcheck shell=bash
# Serverschutz: Firewall und Fail2ban. Wird von install.sh nur mit
# --with-hardening geladen. Benutzt die Hilfsfunktionen aus install.sh
# (schritt, ok, hinweis, abbruch, pakete_installieren, PM).
#
# Entscheidungen:
#  - Die Firewall öffnet, was beim Einrichten öffentlich lauscht, plus SSH,
#    HTTP, HTTPS und die Spielserver-Ports, falls welche eingerichtet werden.
#    Dienste, die später dazukommen, muss man selbst freigeben.
#  - Datenbanken (MySQL/MariaDB, PostgreSQL, Redis, Memcached) bleiben immer
#    zu, auch wenn sie öffentlich lauschen. Sie gehören nicht ins Netz.
#  - rpcbind (Port 111) ebenso; der Dienst wird abgeschaltet, wenn ihn nichts
#    braucht (NFS und andere RPC-Dienste).
#  - Hat sernuvio-ssh --close SSH auf das VPN beschränkt, bleibt es dabei.
#  - Fail2ban sperrt SSH, FTP, Mail, Webmail und die Anmeldung der Oberfläche,
#    aber nur für Dienste, die auf dem Server tatsächlich installiert sind. Die
#    Oberfläche drosselt selbst (LoginGuard); Fail2ban sperrt die Adresse dazu
#    an der Firewall, für alle Dienste zugleich. Wer wiederholt gesperrt wird,
#    landet in der Jail recidive (eine Woche).
#  - Sicherheitsupdates des Systems laufen automatisch (unattended-upgrades bzw.
#    dnf-automatic), abschaltbar mit --without-auto-updates.
#  - SSH wird nur auf Schalter oder Nachfrage angefasst (--ssh-keys-only,
#    --ssh-vpn-only), und immer über sernuvio-ssh: Beweis durch die laufende
#    Sitzung oder Probebetrieb mit automatischer Rücknahme.
#  - Die SSH-Ports werden vor dem Aktivieren der Firewall freigegeben. Ohne
#    das würde man sich beim ersten Aktivieren selbst aussperren.

HD_SCHUTZ_SICHERE_PORTS="3306 5432 6379 11211 111"
HD_SSH=/usr/local/sbin/sernuvio-ssh
HD_SSH_VPN_MARKE=/etc/sernuvio/ssh-vpn
HD_SSH_PROBE=/etc/sernuvio/ssh-probe

# Alle TCP-Ports, die nicht nur auf der Loopback-Adresse lauschen
hd_lauschende_ports() {
    ss -H -tln 2>/dev/null \
        | awk '{print $4}' \
        | grep -v -E '^(127\.|\[::1\]|::1)' \
        | sed -E 's/.*:([0-9]+)$/\1/' \
        | grep -E '^[0-9]+$' \
        | sort -un
}

# Der Port der Oberfläche, wenn der Webserver ihn in seiner Konfiguration hat. Nur nachzusehen, was gerade lauscht, genügt nicht:
# nginx wird kurz vorher neu gestartet, und im falschen Augenblick blieb die Oberfläche eines frischen Servers von außen zu.
HD_WEB_KONF="/etc/nginx/sites-enabled /etc/nginx/conf.d /etc/apache2/sites-enabled /etc/httpd/conf.d"
hd_panel_port() {
    local port="${PANEL_PORT:-}"
    [[ "$port" =~ ^[0-9]+$ ]] || return 0
    # shellcheck disable=SC2086 # mehrere Ordner
    if grep -RqsiE "^[[:space:]]*listen[[:space:]]+([^;[:space:]]*:)?$port([[:space:];]|\$)" $HD_WEB_KONF; then echo "$port"; fi
}

# SSH-Ports aus der tatsächlichen Konfiguration, Standard 22 als Rückfall
hd_ssh_ports() {
    local ports
    # Ohne den Ordner scheitert sshd -T, und ein eigener SSH-Port bliebe zu
    install -d -m 0755 /run/sshd 2>/dev/null || true
    ports="$(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' | sort -un | tr '\n' ' ')"
    printf '%s' "${ports:-22}"
}

# Spielserver: Wings braucht 8080 (API) und 2022 (SFTP), die Spieleserver
# den Portbereich aus dem Panel. Standard dort: 25565-25665.
hd_spiel_ports() {
    # Auch bei einem späteren Lauf ohne --with-game-node: läuft Wings, bleiben seine Ports offen
    if [ "$MIT_GAMENODE" -eq 1 ] || systemctl is-active --quiet wings 2>/dev/null; then
        printf '8080/tcp 2022/tcp 25565:25665/tcp 25565:25665/udp '
    fi
}

hd_firewall_ufw() {
    local ports="$1" p
    pakete_installieren ufw

    ufw default deny incoming >/dev/null
    ufw default allow outgoing >/dev/null

    for p in $ports; do
        ufw allow "$p" >/dev/null || hinweis "Could not open port $p" "Port $p ließ sich nicht freigeben"
    done

    if ufw status | grep -q '^Status: active'; then
        ok "ufw was already active, rules added" "ufw war schon aktiv, Regeln ergänzt"
    else
        ufw --force enable >/dev/null && ok "ufw activated" "ufw aktiviert"
    fi
}

hd_firewall_firewalld() {
    local ports="$1" p
    pakete_installieren firewalld
    systemctl enable --now firewalld >/dev/null 2>&1 || { hinweis "firewalld does not start" "firewalld startet nicht"; return 1; }

    for p in $ports; do
        if [[ "$p" == *:* ]]; then
            # firewalld schreibt Bereiche mit Bindestrich: 25565-25665/tcp
            firewall-cmd --permanent --add-port="${p//:/-}" >/dev/null 2>&1 \
                || hinweis "Could not open the port range $p" "Portbereich $p ließ sich nicht freigeben"
        else
            firewall-cmd --permanent --add-port="$p" >/dev/null 2>&1 \
                || hinweis "Could not open port $p" "Port $p ließ sich nicht freigeben"
        fi
    done

    firewall-cmd --reload >/dev/null 2>&1 && ok "firewalld: rules loaded" "firewalld: Regeln geladen"
}

hd_firewall() {
    local ports="" p
    local ssh_ports listen

    local geschlossen="$HD_SCHUTZ_SICHERE_PORTS" ssh_offen

    ssh_ports="$(hd_ssh_ports)"
    ssh_offen="$ssh_ports"
    listen="$(hd_lauschende_ports; hd_panel_port)"
    # mode=sftp: der Port bleibt für das SFTP der Webseiten offen, sshd filtert
    if grep -qsx 'mode=full' "$HD_SSH_VPN_MARKE"; then
        geschlossen="$geschlossen $ssh_ports"
        ssh_offen=""
    fi

    # Reihenfolge: SSH zuerst, dann HTTP/HTTPS, dann was schon lauscht,
    # dann die Spielserver. Datenbanken werden übersprungen.
    for p in $ssh_offen 80 443; do
        ports="$ports $p/tcp"
    done
    for p in $listen; do
        case " $geschlossen " in *" $p "*) continue ;; esac
        # Der Port der Web-Einrichtung ist nur währenddessen offen; web-setup.sh schließt ihn wieder
        [ "$p" = "${SERNUVIO_SETUP_PORT:-}" ] && continue
        ports="$ports $p/tcp"
    done
    ports="$ports $(hd_spiel_ports)"
    # DNS antwortet vor allem über UDP; ss -tln sieht nur TCP
    if systemctl is-active --quiet pdns 2>/dev/null; then
        ports="$ports 53/tcp 53/udp"
    fi
    # Das private Netz zwischen den Servern, ebenfalls UDP
    ports="$ports $(wireguard_ports | tr '\n' ' ')"

    ports="$(printf '%s' "$ports" | tr ' ' '\n' | awk 'NF && !seen[$0]++' | tr '\n' ' ')"

    # Nur, solange dort noch jemand lauscht: nach einem Abbruch räumt niemand mehr auf.
    local setup=""
    if [ -n "${SERNUVIO_SETUP_PORT:-}" ] && printf '%s\n' "$listen" | grep -qx "$SERNUVIO_SETUP_PORT"; then
        setup="$SERNUVIO_SETUP_PORT"
    fi
    # Vor dem Aktivieren, sonst steht der Browser mitten in der Einrichtung vor verschlossener Tür
    if [ -n "$setup" ] && [ "$PM" = apt ]; then
        pakete_installieren ufw
        ufw allow "$setup/tcp" comment sernuvio-setup >/dev/null || true
    fi
    if [ "$PM" = apt ]; then
        hd_firewall_ufw "$ports"
    else
        hd_firewall_firewalld "$ports"
        # Ohne --permanent: beim nächsten Laden der Regeln ist der Port wieder zu
        [ -z "$setup" ] || firewall-cmd --add-port="$setup/tcp" >/dev/null 2>&1 || true
    fi

    if [ -f "$HD_SSH_VPN_MARKE" ]; then
        if ! "$HD_SSH" --reapply; then
            # Lieber offen als ausgesperrt
            for p in $ssh_ports; do ufw allow "$p/tcp" >/dev/null || true; done
            rm -f "$HD_SSH_VPN_MARKE"
            fehler "SSH could not be restricted to the VPN and is open from outside again. Check: ufw status numbered" "SSH ließ sich nicht auf das VPN beschränken und ist jetzt wieder von außen freigegeben. Prüfen: ufw status numbered"
        fi
    fi

    hinweis "Open: $ports" "Offen: $ports"
    hinweis "Databases stay closed. New services have to be opened by yourself." "Datenbanken bleiben zu. Neue Dienste muss man selbst freigeben."
}

# rpcbind verrät nach außen, welche RPC-Dienste laufen, und taugt als Verstärker
# für Angriffe auf andere. Gebraucht wird es fast nur für NFS.
hd_rpcbind_gebraucht() {
    systemctl is-active --quiet nfs-server 2>/dev/null && return 0
    grep -qsE '^[^ ]+ [^ ]+ nfs4? ' /proc/mounts && return 0
    grep -qsE '^[[:space:]]*[^#[:space:]]+[[:space:]]+[^[:space:]]+[[:space:]]+nfs4?[[:space:]]' /etc/fstab && return 0
    # Andere angemeldete RPC-Programme; 100000 ist rpcbind selbst
    rpcinfo -p 127.0.0.1 2>/dev/null | awk '$1 ~ /^[0-9]+$/ && $1 != 100000 {da = 1} END {exit !da}'
}

hd_rpcbind() {
    if ! systemctl is-active --quiet rpcbind.socket 2>/dev/null \
        && ! systemctl is-active --quiet rpcbind.service 2>/dev/null \
        && ! systemctl is-enabled --quiet rpcbind.socket 2>/dev/null \
        && ! systemctl is-enabled --quiet rpcbind.service 2>/dev/null; then
        return 0
    fi
    if hd_rpcbind_gebraucht; then
        hinweis "rpcbind stays on because NFS or another RPC service needs it. Port 111 is not opened; please check earlier rules yourself." "rpcbind bleibt an, weil NFS oder ein anderer RPC-Dienst es braucht. Port 111 wird nicht freigegeben; eine frühere Freigabe bitte selbst prüfen."
        return 0
    fi
    systemctl disable --now rpcbind.socket rpcbind.service >/dev/null 2>&1 || true
    if systemctl is-active --quiet rpcbind.socket 2>/dev/null || systemctl is-active --quiet rpcbind.service 2>/dev/null; then
        hinweis "Could not switch off rpcbind. Check: systemctl status rpcbind.socket" "rpcbind ließ sich nicht abschalten. Prüfen: systemctl status rpcbind.socket"
        return 0
    fi
    # Frühere Fassungen haben Port 111 freigegeben, wenn er beim Einrichten lauschte
    if [ "$PM" = apt ]; then
        command -v ufw >/dev/null 2>&1 && ufw delete allow 111/tcp >/dev/null 2>&1 || true
    elif command -v firewall-cmd >/dev/null 2>&1; then
        firewall-cmd --permanent --remove-port=111/tcp >/dev/null 2>&1 || true
    fi
    ok "rpcbind switched off (nothing on this server needs it)" "rpcbind abgeschaltet (nichts auf diesem Server braucht es)"
}

# Netze von WireGuard und Tailscale: ein paar Tippfehler sollen den Betreiber nicht
# über das VPN aussperren. Wer dort ist, hat sich schon mit einem Schlüssel ausgewiesen.
hd_vpn_netze() {
    local wg
    for wg in $(ip -o link show type wireguard 2>/dev/null | awk -F': ' '{sub(/@.*/, "", $2); print $2}'); do
        ip -o addr show 2>/dev/null | awk -v w="$wg" '$2 == w && $4 !~ /^fe80:/ {printf "%s ", $4}'
    done
    if ip -o link show dev tailscale0 >/dev/null 2>&1; then printf '100.64.0.0/10 fd7a:115c:a1e0::/48 '; fi
}

hd_fail2ban() {
    local ssh_ports ignore
    ssh_ports="$(hd_ssh_ports)"
    ignore="127.0.0.1/8 ::1 $(hd_vpn_netze)$HD_IGNORE"

    pakete_installieren fail2ban

    mkdir -p /etc/fail2ban/jail.d
    cat > /etc/fail2ban/jail.d/sernuvio.conf <<JAIL
# Von Sernuvio geschrieben (install.sh --with-hardening)
[DEFAULT]
bantime = 1h
findtime = 10m
maxretry = 5
ignoreip = $ignore

[sshd]
enabled = true
port = ${ssh_ports// /,}
backend = systemd
JAIL
    chmod 0644 /etc/fail2ban/jail.d/sernuvio.conf

    hd_fail2ban_dienste

    # Einstellungen aus der Oberfläche behalten, aber mit den Ausnahmen von eben
    if [ -x /usr/local/sbin/sernuvio-protect ]; then /usr/local/sbin/sernuvio-protect --refresh || true; fi

    systemctl enable --now fail2ban >/dev/null 2>&1
    systemctl restart fail2ban >/dev/null 2>&1

    # Die Jails entstehen erst einige Sekunden nach dem Start
    local versuch
    for versuch in 1 2 3 4 5 6 7 8 9 10; do
        fail2ban-client status sshd >/dev/null 2>&1 && break
        sleep 1
    done
    if fail2ban-client status sshd >/dev/null 2>&1; then
        ok "Fail2ban protects SSH (ports: $ssh_ports)" "Fail2ban schützt SSH (Ports: $ssh_ports)"
    else
        hinweis "Fail2ban is running, but the sshd jail is not active yet. Check: fail2ban-client status" "Fail2ban läuft, die sshd-Jail ist noch nicht aktiv. Prüfen: fail2ban-client status"
    fi
}

# Jails für FTP und Mail. Jeder Dienst bekommt nur dann eine Jail, wenn er
# installiert ist. Die Filter liefert Fail2ban selbst mit.
hd_fail2ban_dienste() {
    local jail=/etc/fail2ban/jail.d/sernuvio.conf

    if [ -f /etc/vsftpd.conf ]; then
        if [ -f /var/log/vsftpd.log ]; then
            cat >> "$jail" <<JAIL

[vsftpd]
enabled = true
port = ftp,ftp-data,ftps,ftps-data
logpath = /var/log/vsftpd.log
JAIL
            ok "Fail2ban protects vsftpd" "Fail2ban schützt vsftpd"
        else
            hinweis "vsftpd is set up, but /var/log/vsftpd.log is missing. The vsftpd jail is skipped." "vsftpd ist eingerichtet, aber /var/log/vsftpd.log fehlt. Die vsftpd-Jail wird übersprungen."
        fi
    fi

    if command -v pure-ftpd >/dev/null 2>&1; then
        cat >> "$jail" <<JAIL

[pure-ftpd]
enabled = true
port = ftp,ftp-data,ftps,ftps-data
backend = systemd
JAIL
        ok "Fail2ban protects Pure-FTPd" "Fail2ban schützt Pure-FTPd"
    fi

    if command -v postfix >/dev/null 2>&1; then
        cat >> "$jail" <<JAIL

[postfix]
enabled = true
port = smtp,submission,smtps
backend = systemd

[postfix-sasl]
enabled = true
port = smtp,submission,smtps,imap,imaps,pop3,pop3s
backend = systemd
JAIL
        ok "Fail2ban protects Postfix" "Fail2ban schützt Postfix"
    fi

    if command -v dovecot >/dev/null 2>&1; then
        cat >> "$jail" <<JAIL

[dovecot]
enabled = true
port = imap,imaps,pop3,pop3s,submission
backend = systemd
JAIL
        ok "Fail2ban protects Dovecot" "Fail2ban schützt Dovecot"
    fi

    hd_fail2ban_sernuvio "$jail"

    chmod 0644 "$jail"
}

# Anmeldung der Oberfläche und Webmail. Die Oberfläche schreibt jeden Fehlversuch
# als "sernuvio-panel: authentication failure; rhost=…" ins Journal (LoginGuard),
# Roundcube schreibt "Login failed for … from …" in sein errors.log.
hd_fail2ban_sernuvio() {
    local jail="$1" ports="http,https"
    [ -n "${PANEL_PORT:-}" ] && ports="$ports,$PANEL_PORT"

    cat > /etc/fail2ban/filter.d/sernuvio-panel.conf <<'FILTER'
# Von Sernuvio geschrieben: Fehlversuche an der Anmeldung der Oberfläche
[INCLUDES]
before = common.conf

[Definition]
_daemon = sernuvio-panel
failregex = ^%(__prefix_line)sauthentication failure; rhost=<HOST>\s*$
ignoreregex =
journalmatch = SYSLOG_IDENTIFIER=sernuvio-panel
FILTER
    chmod 0644 /etc/fail2ban/filter.d/sernuvio-panel.conf
    cat >> "$jail" <<JAIL

[sernuvio-panel]
enabled = true
port = $ports
filter = sernuvio-panel
backend = systemd
maxretry = 10
JAIL
    ok "Fail2ban protects the panel login" "Fail2ban schützt die Anmeldung der Oberfläche"

    local rc_log=/var/lib/sernuvio-webmail/logs/errors.log
    if [ -d /var/lib/sernuvio-webmail/logs ] && [ -f /etc/fail2ban/filter.d/roundcube-auth.conf ]; then
        # Fail2ban startet die Jail nicht, solange die Datei fehlt
        if [ ! -f "$rc_log" ]; then
            : > "$rc_log"
            chown sernuvio-webmail:sernuvio-webmail "$rc_log" 2>/dev/null || true
            chmod 0640 "$rc_log"
        fi
        cat >> "$jail" <<JAIL

[roundcube-auth]
enabled = true
port = $ports
logpath = $rc_log
backend = auto
JAIL
        ok "Fail2ban protects the webmail login" "Fail2ban schützt die Webmail-Anmeldung"
    fi

    # Wer immer wieder gesperrt wird, bleibt eine Woche draußen
    [ -f /var/log/fail2ban.log ] || : > /var/log/fail2ban.log
    cat >> "$jail" <<JAIL

[recidive]
enabled = true
logpath = /var/log/fail2ban.log
banaction = %(banaction_allports)s
bantime = 1w
findtime = 1d
maxretry = 5
JAIL
}

# Sicherheitsupdates des Systems automatisch einspielen
hd_auto_updates() {
    if [ "${HD_AUTO_UPDATES:-1}" -ne 1 ]; then
        hinweis "Automatic security updates: skipped (--without-auto-updates)" "Automatische Sicherheitsupdates: übersprungen (--without-auto-updates)"
        return 0
    fi
    if [ -e /etc/sernuvio/auto-updates-off ]; then
        hinweis "Automatic security updates are switched off in the panel and stay off." "Automatische Sicherheitsupdates sind in der Oberfläche abgeschaltet und bleiben es."
        return 0
    fi
    if [ "$PM" = apt ]; then
        pakete_installieren unattended-upgrades
        # Eigene Datei mit höherer Nummer: gewinnt gegen 20auto-upgrades, ohne sie anzufassen
        cat > /etc/apt/apt.conf.d/52sernuvio-auto-upgrades <<'APT'
// Von Sernuvio geschrieben (install.sh). Nur Sicherheitsupdates, wie in 50unattended-upgrades vorgegeben.
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
APT::Periodic::AutocleanInterval "7";
APT
        chmod 0644 /etc/apt/apt.conf.d/52sernuvio-auto-upgrades
        systemctl enable --now apt-daily.timer apt-daily-upgrade.timer >/dev/null 2>&1 || true
        ok "Security updates run automatically every day (unattended-upgrades)" "Sicherheitsupdates laufen täglich automatisch (unattended-upgrades)"
    else
        pakete_installieren dnf-automatic
        local conf=/etc/dnf/automatic.conf
        if [ -f "$conf" ]; then
            sed -i -E 's/^upgrade_type *=.*/upgrade_type = security/; s/^apply_updates *=.*/apply_updates = yes/' "$conf"
        fi
        if systemctl enable --now dnf-automatic.timer >/dev/null 2>&1; then
            ok "Security updates run automatically every day (dnf-automatic)" "Sicherheitsupdates laufen täglich automatisch (dnf-automatic)"
        else
            hinweis "Could not switch on dnf-automatic. Check: systemctl status dnf-automatic.timer" "dnf-automatic ließ sich nicht einschalten. Prüfen: systemctl status dnf-automatic.timer"
        fi
    fi
    hinweis "Roundcube is pinned to one version and does not come with system updates (see AGENTS.md)." "Roundcube ist auf eine Version festgelegt und kommt nicht über Systemupdates (siehe AGENTS.md)."
}

# Eine Frage, auf die ohne Eingabe Nein gilt. Mit --yes und ohne Terminal: Nein.
hd_frage() {
    local antwort
    [ "$JA" -eq 0 ] && { : </dev/tty; } 2>/dev/null || return 1
    printf '    %s [%s] ' "$(txt "$@")" "$(txt y/N j/N)" >/dev/tty
    read -r antwort </dev/tty || return 1
    [[ "$antwort" =~ ^[jJyY] ]]
}

# Läuft eine SSH-Änderung auf Probe, hier auf die zweite Anmeldung warten.
# Bricht jemand ab oder reißt die Verbindung, nimmt cron sie zurück.
hd_ssh_probe() {
    local antwort
    if [ "$JA" -eq 1 ] || ! { : </dev/tty; } 2>/dev/null; then
        hinweis "Do not forget: sign in again and confirm with sudo sernuvio-ssh --confirm." "Nicht vergessen: neu anmelden und mit sudo sernuvio-ssh --confirm bestätigen."
        return 0
    fi
    while [ -f "$HD_SSH_PROBE" ]; do
        printf '    %s: ' "$(txt "Signed in in the second window? Enter = check and keep, u = undo" "Im zweiten Fenster angemeldet? Enter = prüfen und behalten, z = zurücknehmen")" >/dev/tty
        read -r antwort </dev/tty || return 0
        if [[ "$antwort" =~ ^[zZuU] ]]; then
            "$HD_SSH" --undo || true
            return 0
        fi
        "$HD_SSH" --confirm && return 0
    done
    hinweis "The time is up, the previous state applies again." "Die Frist ist abgelaufen, der vorige Stand gilt wieder."
}

hd_ssh_ausfuehren() {
    local code=0
    "$HD_SSH" "$@" || code=$?
    case "$code" in
        0) ;;
        3) hd_ssh_probe ;;
        *) fehler "SSH stays as it was." "SSH bleibt, wie es war." ;;
    esac
}

# SSH nur mit Schlüssel, SSH nur über VPN. Auf Schalter oder Nachfrage; geändert
# wird über sernuvio-ssh, das vor dem Aussperren schützt.
hd_ssh() {
    local stand
    stand="$("$HD_SSH" --status)" || { hinweis "The SSH state could not be read." "Der SSH-Stand ließ sich nicht lesen."; return 1; }

    if [ -f "$HD_SSH_PROBE" ]; then
        hinweis "An SSH change is still on trial. Confirm it first (sernuvio-ssh --confirm) or undo it (--undo)." "Eine SSH-Änderung läuft noch auf Probe. Erst bestätigen (sernuvio-ssh --confirm) oder zurücknehmen (--undo)."
        return 0
    fi
    if [ "$HD_SSH_KEYS_ONLY" -eq 1 ] \
        || { [[ "$stand" == *'"keys_only":false'*'"has_key":true'*'"reads_dir":true'* ]] \
            && hd_frage "Allow SSH logins only with a key? (With protection against locking yourself out)" "SSH-Anmeldung nur noch mit Schlüssel erlauben? (Mit Absicherung gegen Aussperren)"; }; then
        hd_ssh_ausfuehren --keys-only
    fi

    if [ -f "$HD_SSH_VPN_MARKE" ]; then return 0; fi
    if [ -f "$HD_SSH_PROBE" ]; then
        [ "$HD_SSH_VPN_ONLY" -eq 0 ] || hinweis "--ssh-vpn-only skipped: confirm the running SSH change first, then sudo sernuvio-ssh --close" "--ssh-vpn-only übersprungen: erst die laufende SSH-Änderung bestätigen, dann sudo sernuvio-ssh --close"
        return 0
    fi
    if [ "$HD_SSH_VPN_ONLY" -eq 1 ]; then
        if [ "$HD_SSH_SFTP" -eq 1 ]; then hd_ssh_ausfuehren --close --include-sftp; else hd_ssh_ausfuehren --close; fi
    elif [[ "$stand" == *'"ufw":true'*'"ipv6_gap":false'*'"autostart":true'* ]] \
        && hd_frage "Allow SSH only through the VPN? SFTP of the websites still works from outside. (With protection against locking yourself out)" "SSH nur noch über das VPN erlauben? Das SFTP der Webseiten geht weiter von außen. (Mit Absicherung gegen Aussperren)"; then
        hd_ssh_ausfuehren --close
    fi
}

# ModSecurity für Webseiten, die man je Seite auf "nur protokollieren" oder
# "blockieren" stellt. Je Modus eine Regeldatei, auf die die Vorlagen von
# Sernuvio verweisen (Waf::RULES_FILE, Waf::BLOCK_RULES_FILE).
hd_waf() {
    local ordner=/etc/sernuvio/modsec
    local regeln="$ordner/sernuvio-detect.conf"
    local block="$ordner/sernuvio-block.conf"
    local pakete=(modsecurity-crs)

    if [ "$PM" != apt ]; then
        hinweis "ModSecurity is only set up on Debian/Ubuntu. The switches per website have no effect." "ModSecurity wird nur auf Debian/Ubuntu eingerichtet. Die Webseitenschalter bleiben ohne Wirkung."
        return 0
    fi

    command -v nginx >/dev/null 2>&1 && pakete+=(libnginx-mod-http-modsecurity)
    command -v apache2 >/dev/null 2>&1 && pakete+=(libapache2-mod-security2)
    pakete_installieren "${pakete[@]}"

    if [ ! -f /usr/share/modsecurity-crs/owasp-crs.load ]; then
        hinweis "The OWASP rules are missing (/usr/share/modsecurity-crs). ModSecurity stays off." "Die OWASP-Regeln fehlen (/usr/share/modsecurity-crs). ModSecurity bleibt aus."
        return 0
    fi

    mkdir -p "$ordner"
    chmod 0755 /etc/sernuvio "$ordner"
    # Die Grundeinstellung (modsecurity.conf) setzt selbst eine SecRuleEngine;
    # deshalb steht der Modus jeweils nach ihr.
    local modus datei
    for modus in DetectionOnly On; do
        datei="$regeln"
        [ "$modus" = On ] && datei="$block"
        {
            if [ "$modus" = On ]; then
                echo "# Von Sernuvio geschrieben (install.sh). Blockieren."
            else
                echo "# Von Sernuvio geschrieben (install.sh). Nur protokollieren."
            fi
            # Ohne eigene Grundeinstellung wenigstens den Anfragekörper lesen, sonst
            # bleibt POST ungeprüft. (modsecurity.conf-recommended passt nicht: sie ist
            # für ModSecurity 2 geschrieben, nginx nutzt Version 3 und lehnt sie ab.)
            if [ -f /etc/modsecurity/modsecurity.conf ]; then
                echo "Include /etc/modsecurity/modsecurity.conf"
            else
                echo "SecRequestBodyAccess On"
            fi
            echo "SecRuleEngine $modus"
            hd_waf_regeln
        } > "$datei"
        chmod 0644 "$datei"
    done

    if command -v a2enmod >/dev/null 2>&1 && [ -d /etc/apache2 ]; then
        a2enmod security2 >/dev/null 2>&1
    fi

    ok "ModSecurity set up with the OWASP rules (per website: log or block)" "ModSecurity mit OWASP-Regeln eingerichtet (je Webseite: protokollieren oder blockieren)"
}

# Die Regeln aus owasp-crs.load, aber ohne IncludeOptional: das kennt nur
# ModSecurity 2 (Apache). ModSecurity 3 (nginx) lehnt die ganze Datei ab, und
# mit ihr die Webseite. Optionale Dateien werden nur eingebunden, wenn es sie gibt.
hd_waf_regeln() {
    local art pfad
    while read -r art pfad _; do
        case "$art" in
            Include) echo "Include $pfad" ;;
            IncludeOptional) [ -f "$pfad" ] && echo "Include $pfad" ;;
        esac
    done < /usr/share/modsecurity-crs/owasp-crs.load
    return 0
}

hd_installieren() {
    schritt "Hardening the server" "Serverschutz einrichten"

    if [ "$PM" != apt ] && [ "$PM" != dnf ] && [ "$PM" != yum ]; then
        hinweis "No supported package manager, hardening is skipped." "Kein unterstützter Paketmanager, der Serverschutz wird übersprungen."
        return 0
    fi

    hd_fail2ban
    hd_waf
    hd_rpcbind
    hd_firewall
    hd_auto_updates || true
    hd_ssh || true
}
