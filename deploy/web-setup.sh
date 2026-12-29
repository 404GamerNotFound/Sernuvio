# shellcheck shell=bash
# Einrichtung im Browser. Wird von install.sh mit --web geladen und benutzt dessen
# Hilfsfunktionen (schritt, ok, hinweis, abbruch, pakete_installieren, PM).
#
# Startet bin/web-setup.php als root auf einem eigenen Port. Der Server nimmt nur TLS an,
# verlangt den Code aus diesem Terminal und ruft für die eigentliche Arbeit install.sh
# mit den angeklickten Schaltern auf. Danach ist er weg und der Port wieder zu.

WS_DIR=""

# Nur, was die Seite selbst braucht. Alles andere kommt nach der Auswahl.
ws_vorbereiten() {
    schritt "Preparing the web setup" "Web-Einrichtung vorbereiten"
    local fehlend=()
    command -v php >/dev/null 2>&1 || fehlend+=(php-cli)
    command -v openssl >/dev/null 2>&1 || fehlend+=(openssl)
    command -v sudo >/dev/null 2>&1 || fehlend+=(sudo)
    if [ "$PM" != apt ] && ! { command -v php >/dev/null 2>&1 && php -r 'exit(function_exists("pcntl_fork") ? 0 : 1);'; }; then
        fehlend+=(php-process)
    fi
    if [ "${#fehlend[@]}" -gt 0 ]; then
        [ "$OHNE_PAKETE" -eq 0 ] || abbruch "The web setup needs: ${fehlend[*]}" "Für die Web-Einrichtung fehlen: ${fehlend[*]}"
        hinweis "Installing: ${fehlend[*]}" "Wird installiert: ${fehlend[*]}"
        pakete_installieren "${fehlend[@]}" || abbruch "Not installed: ${FEHLGESCHLAGENE_PAKETE[*]}" "Nicht installiert: ${FEHLGESCHLAGENE_PAKETE[*]}"
    fi
    php -r 'exit(PHP_VERSION_ID >= 80200 ? 0 : 1);' \
        || abbruch "PHP 8.2 or newer is required, this system provides $(php -r 'echo PHP_VERSION;')." "Gebraucht wird PHP 8.2 oder neuer, dieses System liefert $(php -r 'echo PHP_VERSION;')."
    if ss -H -tln 2>/dev/null | awk '{print $4}' | grep -qE ":$WEB_PORT\$"; then
        abbruch "Port $WEB_PORT is already in use. Choose another one: sudo ./install.sh --web --web-port=8445" "Port $WEB_PORT ist schon belegt. Einen anderen wählen: sudo ./install.sh --web --web-port=8445"
    fi
}

ws_adressen() {
    ip -o addr show scope global 2>/dev/null \
        | awk '$2 !~ /^(docker|br-|veth|virbr)/ && $3 == "inet" {sub(/\/.*/, "", $4); print $4}'
}

ws_dateien() {
    local basis=/run namen ip
    [ -d /run ] && [ -w /run ] || basis=/tmp
    WS_DIR="$(mktemp -d "$basis/sernuvio-setup.XXXXXXXX")"
    chmod 0700 "$WS_DIR"
    namen="DNS:localhost"
    for ip in $(ws_adressen); do namen="$namen,IP:$ip"; done
    (
        umask 077
        openssl req -x509 -newkey rsa:2048 -nodes -days 7 -subj "/CN=Sernuvio Einrichtung" \
            -addext "subjectAltName=$namen" -addext "extendedKeyUsage=serverAuth" \
            -keyout "$WS_DIR/key.pem" -out "$WS_DIR/cert.pem" >/dev/null 2>&1
        # 80 Bit, ohne Zeichen, die sich verwechseln lassen
        php -r '$z = "ABCDEFGHJKLMNPQRSTUVWXYZ23456789"; $c = "";
            for ($i = 0; $i < 16; $i++) { $c .= ($i && $i % 4 === 0 ? "-" : "") . $z[random_int(0, 31)]; } echo $c;' > "$WS_DIR/code"
    ) || abbruch "The certificate for the web setup could not be created." "Das Zertifikat für die Web-Einrichtung ließ sich nicht erzeugen."
}

# Läuft schon eine Firewall, muss der Port hinein. Nur für die Dauer der Einrichtung.
ws_port_auf() {
    if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q '^Status: active'; then
        ufw allow "$WEB_PORT/tcp" comment sernuvio-setup >/dev/null || true
    elif systemctl is-active --quiet firewalld 2>/dev/null; then
        firewall-cmd --add-port="$WEB_PORT/tcp" >/dev/null 2>&1 || true
    fi
}

ws_aufraeumen() {
    if command -v ufw >/dev/null 2>&1; then ufw delete allow "$WEB_PORT/tcp" >/dev/null 2>&1 || true; fi
    if command -v firewall-cmd >/dev/null 2>&1; then firewall-cmd --remove-port="$WEB_PORT/tcp" >/dev/null 2>&1 || true; fi
    # Enthält Passwörter; nur den selbst angelegten Ordner
    case "$WS_DIR" in */sernuvio-setup.*) rm -rf -- "$WS_DIR" ;; esac
}

ws_starten() {
    ws_vorbereiten
    ws_dateien
    ws_port_auf
    trap ws_aufraeumen EXIT

    local code ip pid bis
    code="$(cat "$WS_DIR/code")"
    # Ein geschlossenes Terminal soll die Einrichtung im Browser nicht abbrechen
    trap '' HUP
    php "$PROJEKT/bin/web-setup.php" "$WS_DIR" "$WEB_PORT" "$WEB_MINUTEN" &
    pid=$!
    trap 'kill "$pid" 2>/dev/null || true' INT TERM
    sleep 1
    kill -0 "$pid" 2>/dev/null || abbruch "The web setup did not start." "Die Web-Einrichtung ist nicht gestartet."

    printf '\n    %s%s:%s\n' "$F_FETT" "$(txt "Open in your browser" "Im Browser öffnen")" "$F_AUS"
    for ip in $(ws_adressen); do printf '      https://%s:%s/#%s\n' "$ip" "$WEB_PORT" "$code"; done
    bis="$(date -d "+$WEB_MINUTEN minutes" +%H:%M 2>/dev/null || date -v "+${WEB_MINUTEN}M" +%H:%M)"
    printf '\n    %s\n' "$(txt "Valid until $bis if the link is not used. Every click extends it by $WEB_MINUTEN minutes." \
        "Gültig bis $bis Uhr, wenn der Link nicht benutzt wird. Jeder Klick verlängert um $WEB_MINUTEN Minuten.")"
    printf '\n    %sCode:%s %s\n' "$F_FETT" "$F_AUS" "$code"
    printf '    %s: %s\n\n' "$(txt "Fingerprint of the certificate" "Fingerabdruck des Zertifikats")" \
        "$(openssl x509 -in "$WS_DIR/cert.pem" -noout -fingerprint -sha256 | cut -d= -f2)"
    hinweis "The browser warns once because the certificate is self-signed." "Der Browser warnt einmal, weil das Zertifikat selbst ausgestellt ist."
    hinweis "If the page does not answer, the firewall of your provider usually blocks port $WEB_PORT." "Antwortet die Seite nicht, sperrt meist die Firewall des Anbieters Port $WEB_PORT."
    hinweis "Cancel with Ctrl+C. An installation that is already running will finish." "Abbrechen mit Strg+C. Eine schon laufende Installation läuft dann zu Ende."

    # wait endet auch bei einem Signal; erst weiter, wenn der Server wirklich weg ist
    while kill -0 "$pid" 2>/dev/null; do wait "$pid" 2>/dev/null || true; done
    local beendet=0
    [ -f "$WS_DIR/stop" ] && beendet=1
    if [ -f "$WS_DIR/exit" ] && install -m 0600 "$WS_DIR/install.log" /var/log/sernuvio-setup.log 2>/dev/null; then
        hinweis "Log of the setup: /var/log/sernuvio-setup.log" "Protokoll der Einrichtung: /var/log/sernuvio-setup.log"
    fi
    ws_aufraeumen
    trap - EXIT
    if [ "$beendet" -eq 1 ]; then
        ok "Finished, port $WEB_PORT is closed again." "Beendet, Port $WEB_PORT ist wieder zu."
    else
        hinweis "The time is up or it was cancelled. Port $WEB_PORT is closed again. New link: sudo ./install.sh --web" "Die Zeit ist abgelaufen oder es wurde abgebrochen. Port $WEB_PORT ist wieder zu. Neuer Link: sudo ./install.sh --web"
    fi
}
