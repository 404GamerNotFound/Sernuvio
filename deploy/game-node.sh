# shellcheck shell=bash
# Spielhost mit Wings (Phase 2).
#
# Wird von install.sh geladen, wenn --with-game-node angegeben ist. Auf dem
# Spielhost läuft Docker und Wings. Wings holt seine Konfiguration aus dem Panel;
# dafür braucht es den Knoten-Befehl aus dem Panel (Admin, Knoten, Konfiguration).

GN_CONFIG_DIR=/etc/pterodactyl

gn_docker() {
    schritt "Docker on the game host" "Docker auf dem Spielhost"
    if [ "$PM" != "apt" ]; then
        abbruch "The game host is only set up on Debian/Ubuntu." "Der Spielhost wird nur auf Debian/Ubuntu eingerichtet."
    fi
    local pakete=()
    command -v docker >/dev/null 2>&1 || pakete+=(docker.io)
    command -v curl >/dev/null 2>&1 || pakete+=(curl)
    if [ "${#pakete[@]}" -gt 0 ]; then
        [ "$OHNE_PAKETE" -eq 0 ] || abbruch "Packages for Wings are missing: ${pakete[*]}" "Es fehlen Pakete für Wings: ${pakete[*]}"
        pakete_installieren "${pakete[@]}" || abbruch "The packages for Wings are missing." "Die Pakete für Wings fehlen."
    fi
    systemctl enable --now docker >/dev/null 2>&1 || abbruch "Docker does not start." "Docker startet nicht."
    docker info >/dev/null 2>&1 || abbruch "Docker does not answer on this server." "Docker antwortet auf diesem Server nicht."
    ok "Docker is running." "Docker läuft."
}

gn_wings() (
    schritt "Wings"
    if [ -x /usr/local/bin/wings ]; then
        ok "Using the existing Wings." "Vorhandenes Wings wird verwendet."
        return 0
    fi
    local arch tmp
    case "$(uname -m)" in
        x86_64) arch=amd64 ;;
        aarch64) arch=arm64 ;;
        *) abbruch "There is no Wings build for this architecture." "Für diese Architektur ist kein Wings-Build vorgesehen." ;;
    esac
    tmp="$(mktemp)"
    trap 'rm -f "$tmp"' EXIT
    curl -fsSL --proto '=https' --proto-redir '=https' --max-time 300 -o "$tmp" \
        "https://github.com/pterodactyl/wings/releases/latest/download/wings_linux_$arch" \
        || abbruch "Wings could not be downloaded." "Wings konnte nicht geladen werden."
    install -o root -g root -m 0755 "$tmp" /usr/local/bin/wings
    ok "Wings installed to /usr/local/bin/wings." "Wings nach /usr/local/bin/wings installiert."
)

gn_konfigurieren() (
    schritt "Connection to the panel" "Verbindung zum Panel"
    if [ -s "$GN_CONFIG_DIR/config.yml" ]; then
        if [ -n "${GN_TOKEN:-}" ]; then
            abbruch "Wings already has a configuration in $GN_CONFIG_DIR/config.yml." "Wings hat bereits eine Konfiguration unter $GN_CONFIG_DIR/config.yml."
        fi
        ok "Using the existing Wings configuration." "Vorhandene Wings-Konfiguration wird verwendet."
        return 0
    fi
    if [ -z "${GN_TOKEN:-}" ] && [ "${MIT_GAMECONNECT:-0}" -eq 1 ] && [ -f /etc/sernuvio/game-panel.env ]; then
        gc_knoten
        return 0
    fi
    if [ -z "${GN_TOKEN:-}" ]; then
        hinweis "Not connected yet. Create the node in the panel, then copy the command under Configuration:" "Noch nicht verbunden. Im Panel den Knoten anlegen, dann unter Konfiguration den Befehl kopieren:"
        hinweis "Run again with --with-game-node, --game-node-panel, --game-node-token-file and --game-node-id." "Erneut mit --with-game-node, --game-node-panel, --game-node-token-file und --game-node-id ausführen."
        return 0
    fi

    local tmp
    tmp="$(mktemp -d "$GN_CONFIG_DIR/.configure.XXXXXX")"
    trap 'rm -f "$tmp/config.yml"; rmdir "$tmp"' EXIT
    umask 077
    # Wings kann die HTTP-Header mitsamt Token ausgeben.
    if ! /usr/local/bin/wings configure --config-path "$tmp/config.yml" \
            --panel-url "$GN_PANEL_URL" --token "$GN_TOKEN" --node "$GN_NODE" >/dev/null 2>&1 \
        || [ ! -s "$tmp/config.yml" ]; then
        abbruch "Wings could not load the configuration. Check panel address, HTTPS, token and node ID." "Wings konnte die Konfiguration nicht laden. Prüfe Panel-Adresse, HTTPS, Token und Knoten-ID."
    fi
    chmod 0600 "$tmp/config.yml"
    mv -T "$tmp/config.yml" "$GN_CONFIG_DIR/config.yml"
    ok "Wings is connected to the panel." "Wings ist mit dem Panel verbunden."
)

gn_dienst() {
    cat > /etc/systemd/system/wings.service <<'UNIT'
[Unit]
Description=Pterodactyl Wings Daemon
After=docker.service
Requires=docker.service
PartOf=docker.service

[Service]
User=root
WorkingDirectory=/etc/pterodactyl
LimitNOFILE=4096
ExecStart=/usr/local/bin/wings
Restart=on-failure
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
UNIT
    systemctl daemon-reload
    if [ -s "$GN_CONFIG_DIR/config.yml" ]; then
        systemctl enable --now wings >/dev/null 2>&1 \
            && systemctl is-active --quiet wings \
            || abbruch "Wings does not start. Check on the server with journalctl -u wings." "Wings startet nicht. Auf dem Server mit journalctl -u wings prüfen."
        ok "Wings service started." "Wings-Dienst gestartet."
    else
        hinweis "The service starts after it has been connected." "Der Dienst wird erst nach dem Verbinden gestartet."
    fi
    gn_firewall
    hinweis "For players from outside: TCP 8080 and 2022, plus 25565 to 25665 for TCP and UDP, also in the firewall of your provider and in the router." "Für Spieler von außen: TCP 8080 und 2022, dazu 25565 bis 25665 für TCP und UDP, auch in der Firewall des Hosters und im Router."
}

# Läuft ufw schon, sind die Ports sonst zu. Bei der vollständigen Einrichtung macht das der Serverschutz.
gn_firewall() {
    local p
    command -v ufw >/dev/null 2>&1 || return 0
    case "$(ufw status 2>/dev/null || true)" in *'Status: active'*) ;; *) return 0 ;; esac
    for p in 8080/tcp 2022/tcp 25565:25665/tcp 25565:25665/udp; do
        ufw allow "$p" >/dev/null || hinweis "Could not open port $p" "Port $p ließ sich nicht freigeben"
    done
    ok "Game ports opened in the firewall." "Spielports in der Firewall freigegeben."
}

gn_zertifikat() (
    GP_HOST="$GN_HOST" gp_web_preflight sernuvio-game-node
    GP_HOST="$GN_HOST" GP_ADMIN_MAIL="$GN_EMAIL" gp_acme_certificate

    local ordner=/etc/letsencrypt/renewal-hooks/deploy hook
    install -d -m 0755 "$ordner"
    hook="$(mktemp "$ordner/.sernuvio-wings.XXXXXX")"
    trap 'rm -f -- "$hook"' EXIT
    printf '%s\n' '#!/bin/sh' \
        "[ \"\${RENEWED_LINEAGE:-}\" = '/etc/letsencrypt/live/$GN_HOST' ] || exit 0" \
        'exec systemctl try-restart wings.service' > "$hook"
    chmod 0755 "$hook"
    mv -T "$hook" "$ordner/sernuvio-wings"
    ok "Wings certificate for $GN_HOST is ready." "Wings-Zertifikat für $GN_HOST bereit."
)

gn_installieren() {
    if [ -n "$GN_HOST" ]; then
        gn_zertifikat
    fi
    gn_docker
    gn_wings
    install -d -o root -g root -m 0700 "$GN_CONFIG_DIR"
    gn_konfigurieren
    gn_dienst
}
