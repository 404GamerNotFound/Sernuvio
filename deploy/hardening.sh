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
#  - Fail2ban sperrt nur SSH. Die Anmeldung von Sernuvio hat ihre eigene
#    Drosselung; ein eigener Filter dafür wäre Pflegeaufwand ohne Gewinn.
#  - Die SSH-Ports werden vor dem Aktivieren der Firewall freigegeben. Ohne
#    das würde man sich beim ersten Aktivieren selbst aussperren.

HD_SCHUTZ_SICHERE_PORTS="3306 5432 6379 11211"

# Alle TCP-Ports, die nicht nur auf der Loopback-Adresse lauschen
hd_lauschende_ports() {
    ss -H -tln 2>/dev/null \
        | awk '{print $4}' \
        | grep -v -E '^(127\.|\[::1\]|::1)' \
        | sed -E 's/.*:([0-9]+)$/\1/' \
        | grep -E '^[0-9]+$' \
        | sort -un
}

# SSH-Ports aus der tatsächlichen Konfiguration, Standard 22 als Rückfall
hd_ssh_ports() {
    local ports
    ports="$(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' | sort -un | tr '\n' ' ')"
    printf '%s' "${ports:-22}"
}

# Spielserver: Wings braucht 8080 (API) und 2022 (SFTP), die Spieleserver
# den Portbereich aus dem Panel. Standard dort: 25565-25665.
hd_spiel_ports() {
    if [ "$MIT_GAMENODE" -eq 1 ]; then
        printf '8080/tcp 2022/tcp 25565:25665/tcp 25565:25665/udp '
    fi
}

hd_firewall_ufw() {
    local ports="$1" p
    pakete_installieren ufw

    ufw default deny incoming >/dev/null
    ufw default allow outgoing >/dev/null

    for p in $ports; do
        ufw allow "$p" >/dev/null || hinweis "Port $p ließ sich nicht freigeben"
    done

    if ufw status | grep -q '^Status: active'; then
        ok "ufw war schon aktiv, Regeln ergänzt"
    else
        ufw --force enable >/dev/null && ok "ufw aktiviert"
    fi
}

hd_firewall_firewalld() {
    local ports="$1" p
    pakete_installieren firewalld
    systemctl enable --now firewalld >/dev/null 2>&1 || { hinweis "firewalld startet nicht"; return 1; }

    for p in $ports; do
        if [[ "$p" == *:* ]]; then
            # firewalld schreibt Bereiche mit Bindestrich: 25565-25665/tcp
            firewall-cmd --permanent --add-port="${p//:/-}" >/dev/null 2>&1 \
                || hinweis "Portbereich $p ließ sich nicht freigeben"
        else
            firewall-cmd --permanent --add-port="$p" >/dev/null 2>&1 \
                || hinweis "Port $p ließ sich nicht freigeben"
        fi
    done

    firewall-cmd --reload >/dev/null 2>&1 && ok "firewalld: Regeln geladen"
}

hd_firewall() {
    local ports="" p
    local ssh_ports listen

    ssh_ports="$(hd_ssh_ports)"
    listen="$(hd_lauschende_ports)"

    # Reihenfolge: SSH zuerst, dann HTTP/HTTPS, dann was schon lauscht,
    # dann die Spielserver. Datenbanken werden übersprungen.
    for p in $ssh_ports 80 443; do
        ports="$ports $p/tcp"
    done
    for p in $listen; do
        case " $HD_SCHUTZ_SICHERE_PORTS " in *" $p "*) continue ;; esac
        ports="$ports $p/tcp"
    done
    ports="$ports $(hd_spiel_ports)"

    ports="$(printf '%s' "$ports" | tr ' ' '\n' | awk 'NF && !seen[$0]++' | tr '\n' ' ')"

    if [ "$PM" = apt ]; then
        hd_firewall_ufw "$ports"
    else
        hd_firewall_firewalld "$ports"
    fi

    hinweis "Offen: $ports"
    hinweis "Datenbanken bleiben zu. Neue Dienste muss man selbst freigeben."
}

hd_fail2ban() {
    local ssh_ports ignore
    ssh_ports="$(hd_ssh_ports)"
    ignore="127.0.0.1/8 ::1 $HD_IGNORE"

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

    systemctl enable --now fail2ban >/dev/null 2>&1
    systemctl restart fail2ban >/dev/null 2>&1

    if fail2ban-client status sshd >/dev/null 2>&1; then
        ok "Fail2ban schützt SSH (Ports: $ssh_ports)"
    else
        hinweis "Fail2ban läuft, die sshd-Jail ist noch nicht aktiv. Prüfen: fail2ban-client status"
    fi
}

hd_installieren() {
    schritt "Serverschutz einrichten"

    if [ "$PM" != apt ] && [ "$PM" != dnf ] && [ "$PM" != yum ]; then
        hinweis "Kein unterstützter Paketmanager, der Serverschutz wird übersprungen."
        return 0
    fi

    hd_fail2ban
    hd_firewall
}
