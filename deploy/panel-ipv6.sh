# shellcheck shell=bash
# Bis 0.24 fehlte in der IPv6-Zeile des vHosts der Oberfläche das "ssl": Über IPv6 lief sie im Klartext.
# Benutzt von install.sh und apply-release.sh.

# $1 vHost der Oberfläche (nginx). Rückgabe 0: geändert, 1: nichts zu tun
panel_ipv6_tls() {
    local datei="$1" port
    [ -f "$datei" ] || return 1
    port="$(sed -nE 's/^[[:space:]]*listen[[:space:]]+([0-9]+)[[:space:]]+ssl[^;]*;.*/\1/p' "$datei" | head -n1)"
    [ -n "$port" ] && grep -qE "^[[:space:]]*listen[[:space:]]+\[::\]:$port;" "$datei" || return 1
    cp -p "$datei" "$datei.vor-ipv6-tls"
    sed -E "s/^([[:space:]]*listen[[:space:]]+\[::\]:$port);/\1 ssl;/" "$datei.vor-ipv6-tls" > "$datei"
}

# Neuere nginx-Pakete (Debian 13) geben PHP den Rechnernamen ohne Port weiter. Aus https://panel:8443 wurde so https://panel,
# und Adressen, die die Oberfläche nach außen nennt (Code für neue Server, Webhook, API), führten ins Leere.
# $1 vHost der Oberfläche (nginx). Rückgabe 0: geändert, 1: nichts zu tun
panel_http_host() {
    local datei="$1"
    [ -f "$datei" ] && ! grep -q 'HTTP_HOST' "$datei" && grep -qE '^[[:space:]]*include fastcgi_params;' "$datei" || return 1
    cp -p "$datei" "$datei.vor-http-host"
    sed -E 's/^([[:space:]]*)include fastcgi_params;/&\n\1fastcgi_param HTTP_HOST $http_host;/' "$datei.vor-http-host" > "$datei"
}
