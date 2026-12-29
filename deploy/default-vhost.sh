# shellcheck shell=bash
# Auffang-Server für Port 443. Wird von install.sh geladen und benutzt dessen
# Hilfsfunktionen (ok, hinweis, fehler) und $WEBSERVER.
#
# Das Problem: Ruft jemand https://neue-domain.de auf und gibt es für diesen
# Namen noch keinen Server-Block auf 443 (noch kein Zertifikat, SSL aus), nimmt
# der Webserver den ersten, den er kennt, oder den mit default_server. Der
# Besucher bekam so Zertifikat und Inhalt einer fremden Webseite zu sehen.
#
# Die Lösung: ein eigener Standard-Server auf 443, der nichts ausliefert.
#  - nginx ab 1.19.4: ssl_reject_handshake, der Browser meldet einen
#    Verbindungsfehler, ohne dass irgendein Zertifikat gezeigt wird.
#  - nginx älter und Apache: das selbst ausgestellte snakeoil-Zertifikat und
#    eine leere Antwort (444) bzw. 421 "Misdirected Request".
# Port 80 bleibt, wie er ist: dort hat jede Webseite ihren eigenen Block, und
# die Standardseite des Pakets (nginx/Apache-Begrüßung) zeigt nichts Fremdes.
#
# Die Datei trägt bewusst NICHT die Verwaltungsmarke von sernuvio-apply (MARKER
# dort): sonst hielte der Helfer sie für eine verwaiste Webseite und entfernte sie.

DV_SNAKEOIL_CERT=/etc/ssl/certs/ssl-cert-snakeoil.pem
DV_SNAKEOIL_KEY=/etc/ssl/private/ssl-cert-snakeoil.key
DV_MARKE="# Von Sernuvio geschrieben (install.sh): Auffang für Namen ohne eigene Webseite"

# nginx-Version als Zahl, z. B. 1.24.0 -> 1024000
dv_nginx_version() {
    local v
    v="$(nginx -v 2>&1 | grep -oE '[0-9]+\.[0-9]+\.[0-9]+' | head -n1)"
    [ -n "$v" ] || { echo 0; return 0; }
    awk -F. '{ printf "%d\n", $1 * 1000000 + $2 * 1000 + $3 }' <<<"$v"
}

# Gibt es schon einen anderen Standard-Server auf 443? Dann nicht anfassen:
# zwei default_server auf demselben Port lässt nginx gar nicht erst starten.
dv_fremder_standard_nginx() {
    local datei="$1"
    nginx -T 2>/dev/null \
        | awk -v eigene="# configuration file $datei:" '
            /^# configuration file / { fremd = ($0 != eigene) }
            fremd && !/^[[:space:]]*#/ && /listen[^;#]*443[^;#]*default_server/ { gefunden = 1 }
            END { exit gefunden ? 0 : 1 }'
}

dv_nginx() {
    local datei=/etc/nginx/conf.d/00-sernuvio-default.conf
    if [ ! -d /etc/nginx/conf.d ]; then
        hinweis "Fallback server: /etc/nginx/conf.d is missing, skipped." "Auffang-Server: /etc/nginx/conf.d fehlt, übersprungen."
        return 0
    fi
    if dv_fremder_standard_nginx "$datei"; then
        hinweis "Fallback server: another server is already default_server on 443. Left unchanged." "Auffang-Server: ein anderer Server ist schon default_server auf 443. Unverändert gelassen."
        return 0
    fi

    local v6="" tls
    [ -s /proc/net/if_inet6 ] && v6="    listen [::]:443 ssl default_server;"
    if [ "$(dv_nginx_version)" -ge 1019004 ]; then
        tls="    # Kein Zertifikat zeigen, den Handschlag gleich abbrechen
    ssl_reject_handshake on;"
    elif [ -f "$DV_SNAKEOIL_CERT" ] && [ -f "$DV_SNAKEOIL_KEY" ]; then
        tls="    ssl_certificate $DV_SNAKEOIL_CERT;
    ssl_certificate_key $DV_SNAKEOIL_KEY;"
    else
        hinweis "Fallback server: nginx is older than 1.19.4 and there is no snakeoil certificate (package ssl-cert). Skipped." "Auffang-Server: nginx ist älter als 1.19.4 und es gibt kein snakeoil-Zertifikat (Paket ssl-cert). Übersprungen."
        return 0
    fi

    local alt=""
    [ -f "$datei" ] && alt="$(cat "$datei")"
    cat > "$datei" <<NGX
$DV_MARKE
# Ohne diesen Block nähme nginx für https://<neue-domain> den ersten Server auf 443,
# also Zertifikat und Inhalt einer anderen Webseite.
server {
    listen 443 ssl default_server;
$v6
    server_name _;
$tls
    return 444;
}
NGX
    chmod 0644 "$datei"

    if nginx -t >/dev/null 2>&1; then
        systemctl reload nginx >/dev/null 2>&1 || nginx -s reload >/dev/null 2>&1 || true
        ok "Fallback server on 443: unknown names no longer show another website" "Auffang-Server auf 443: unbekannte Namen bekommen keine fremde Webseite mehr"
        return 0
    fi
    fehler "nginx rejects the fallback server, restored:" "nginx lehnt den Auffang-Server ab, zurückgesetzt:"
    nginx -t 2>&1 | tail -n 3 | sed 's/^/        /' >&2
    if [ -n "$alt" ]; then printf '%s\n' "$alt" > "$datei"; else rm -f "$datei"; fi
    return 1
}

dv_apache() {
    local ordner datei
    if [ -d /etc/apache2/sites-enabled ]; then
        ordner=/etc/apache2/sites-enabled
    elif [ -d /etc/httpd/conf.d ]; then
        ordner=/etc/httpd/conf.d
    else
        hinweis "Fallback server: no configuration folder of Apache found, skipped." "Auffang-Server: kein Konfigurationsordner für Apache gefunden, übersprungen."
        return 0
    fi
    # Apache nimmt für unbekannte Namen den ersten VirtualHost des Ports:
    # "000-" sortiert vor jeder Domain.
    datei="$ordner/000-sernuvio-default.conf"
    if ! apachectl -M 2>/dev/null | grep -q 'ssl_module'; then
        hinweis "Fallback server: mod_ssl is not loaded, skipped." "Auffang-Server: mod_ssl ist nicht geladen, übersprungen."
        return 0
    fi
    if [ ! -f "$DV_SNAKEOIL_CERT" ] || [ ! -f "$DV_SNAKEOIL_KEY" ]; then
        hinweis "Fallback server: no snakeoil certificate (package ssl-cert), skipped." "Auffang-Server: kein snakeoil-Zertifikat (Paket ssl-cert), übersprungen."
        return 0
    fi

    local alt=""
    [ -f "$datei" ] && alt="$(cat "$datei")"
    cat > "$datei" <<APA
$DV_MARKE
# Ohne diesen Block nähme Apache für https://<neue-domain> den ersten VirtualHost auf 443,
# also Zertifikat und Inhalt einer anderen Webseite.
<VirtualHost *:443>
    ServerName sernuvio-default.invalid
    SSLEngine on
    SSLCertificateFile $DV_SNAKEOIL_CERT
    SSLCertificateKeyFile $DV_SNAKEOIL_KEY
    <Location />
        Require all denied
    </Location>
    ErrorDocument 403 "Fuer diese Adresse gibt es hier keine Webseite."
</VirtualHost>
APA
    chmod 0644 "$datei"

    if apachectl configtest >/dev/null 2>&1; then
        systemctl reload apache2 >/dev/null 2>&1 || systemctl reload httpd >/dev/null 2>&1 || true
        ok "Fallback server on 443: unknown names no longer show another website" "Auffang-Server auf 443: unbekannte Namen bekommen keine fremde Webseite mehr"
        return 0
    fi
    fehler "Apache rejects the fallback server, restored:" "Apache lehnt den Auffang-Server ab, zurückgesetzt:"
    apachectl configtest 2>&1 | tail -n 3 | sed 's/^/        /' >&2
    if [ -n "$alt" ]; then printf '%s\n' "$alt" > "$datei"; else rm -f "$datei"; fi
    return 1
}

dv_einrichten() {
    if [ "${WEBSERVER:-}" = "apache" ]; then
        command -v apachectl >/dev/null 2>&1 && dv_apache
    elif command -v nginx >/dev/null 2>&1; then
        dv_nginx
    fi
    return 0
}
