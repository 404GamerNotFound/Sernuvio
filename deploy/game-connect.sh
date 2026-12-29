# shellcheck shell=bash
# Pterodactyl ohne Handarbeit mit Sernuvio verbinden. Von install.sh geladen (--game-connect),
# nach deploy/game-panel.sh. Benutzt GP_DIR, GP_USER, GP_PHP, GP_HOST und GP_ENV von dort.
#
# deploy/pterodactyl-connect.php läuft mit den Klassen des Pterodactyl-Panels unter dessen
# Konto, bin/games-connect.php unter dem Konto der Oberfläche. Schlüssel gehen nur über
# Rohre von einem zum anderen, nie über Befehlszeile, Datei oder Protokoll.

gc_php() {
    [ -n "${GP_PHP:-}" ] || gp_php_waehlen || abbruch "PHP 8.2 or newer is missing." "PHP 8.2 oder neuer fehlt."
    ( cd "$GP_DIR" && runuser -u "$GP_USER" -- "$GP_PHP" -- "$@" < "$PROJEKT/deploy/pterodactyl-connect.php" )
}

gc_oberflaeche() { ( cd / && sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/games-connect.php" "$@" ); }

gc_verbinden() {
    schritt "Connecting the game servers with Sernuvio" "Spieleserver mit Sernuvio verbinden"
    if gc_oberflaeche --check >/dev/null 2>&1; then
        ok "Sernuvio is already connected to a game server panel." "Sernuvio ist schon mit einem Spieleserver-Panel verbunden."
        return 0
    fi
    gc_hosts "$GP_HOST" "${GN_HOST:-}"
    local daten
    daten="$(gc_php keys "$GP_ADMIN_MAIL")" || abbruch "The keys for the game server panel could not be created." "Die Schlüssel für das Spieleserver-Panel ließen sich nicht anlegen."
    printf '%s' "$daten" | gc_oberflaeche "https://$GP_HOST" \
        || abbruch "Sernuvio could not save the connection to the game server panel." "Sernuvio konnte die Verbindung zum Spieleserver-Panel nicht speichern."
    ok "Sernuvio is connected to https://$GP_HOST." "Sernuvio ist mit https://$GP_HOST verbunden."
}

# Hinter einem Router zeigen die Namen auf dessen öffentliche Adresse. Viele Router leiten
# solche Anfragen aus dem eigenen Netz nicht zurück; dann erreicht der Server sich selbst nicht.
gc_hosts() {
    local name datei="${GC_HOSTS:-/etc/hosts}"
    # Steht der Name schon dort, kommt nur noch ein später eingerichteter Spielhost dazu
    if ! grep -qE "[[:space:]]$1[[:space:]]+# sernuvio-spiele" "$datei"; then
        curl -fsS --max-time 10 --noproxy '*' "https://$1/auth/login" -o /dev/null 2>/dev/null && return 0
    fi
    curl -fsS --max-time 10 --noproxy '*' --resolve "$1:443:127.0.0.1" "https://$1/auth/login" -o /dev/null 2>/dev/null || return 0
    for name in "$@"; do
        if [ -z "$name" ] || grep -qE "^127\.0\.0\.1([[:space:]].*)?[[:space:]]$name([[:space:]]|\$)" "$datei"; then continue; fi
        printf '127.0.0.1\t%s\t# sernuvio-spiele\n' "$name" >> "$datei"
        ok "$name cannot be reached from here and is now listed in /etc/hosts." "$name ist von hier aus nicht erreichbar und steht jetzt in /etc/hosts."
    done
}

# Adresse, an der die Spieler ankommen
gc_adresse() {
    ip -o -4 route get 1.1.1.1 2>/dev/null | sed -nE 's/.* src ([0-9.]+).*/\1/p' | head -1
}

# Diesen Server als Spielhost eintragen und die Konfiguration für Wings schreiben
gc_knoten() {
    local speicher platte adresse herkunft tmp
    # Die Hälfte für Spiele: daneben laufen Datenbank, Mail und Webseiten. Im Pterodactyl-Panel änderbar.
    speicher="$(awk '/^MemTotal:/ {print int($2 / 1024 / 2)}' /proc/meminfo)"
    platte="$(df -Pm /var/lib | awk 'NR == 2 {print int($4 / 2)}')"
    adresse="$(gc_adresse)"
    [ -n "$adresse" ] || abbruch "The address of this server could not be determined." "Die Adresse dieses Servers ließ sich nicht bestimmen."
    if [ -n "${GC_HERKUNFT:-}" ]; then herkunft="$GC_HERKUNFT"; elif [ -n "$PANEL_HOST" ]; then herkunft="https://$PANEL_HOST"; else herkunft="https://$adresse:$PANEL_PORT"; fi

    gc_hosts "$GP_HOST" "$GN_HOST"

    tmp="$(mktemp "$GN_CONFIG_DIR/.config.XXXXXX")"
    chmod 0600 "$tmp"
    if ! gc_php node "$GN_HOST" "$speicher" "$platte" "$adresse" "$herkunft" > "$tmp" || [ ! -s "$tmp" ]; then
        rm -f -- "$tmp"
        abbruch "This server could not be added as a game host." "Dieser Server ließ sich nicht als Spielhost eintragen."
    fi
    mv -T "$tmp" "$GN_CONFIG_DIR/config.yml"
    ok "Game host $GN_HOST added: $speicher MB memory, $platte MB disk, ports 25565 to 25665." "Spielhost $GN_HOST eingetragen: $speicher MB Arbeitsspeicher, $platte MB Platte, Ports 25565 bis 25665."
}
