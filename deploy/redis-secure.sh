#!/usr/bin/env bash
# shellcheck shell=bash
# Redis mit Kennwort absichern.
#
# Warum: Redis lauscht nur auf 127.0.0.1, aber dorthin kann jeder Prozess auf
# dem Server, auch PHP-Code einer Kundenwebseite. Ohne Kennwort könnte der die
# Lerndaten von rspamd lesen oder löschen und — schwerer — die Sitzungen und die
# Warteschlange des Game-Panels (Pterodactyl, --session=redis --queue=redis).
#
# Was geschieht, in dieser Reihenfolge, damit kein Dienst ausfällt:
#   1. Kennwort in /etc/sernuvio/redis.pass (root, 0600). Hat Redis schon ein
#      requirepass, wird dieses übernommen statt ersetzt.
#   2. Die Nutzer bekommen es: rspamd (local.d/redis.conf, root:<rspamd> 0640)
#      und das Game-Panel (.env, REDIS_PASSWORD).
#   3. Redis verlangt es: requirepass in der Konfigurationsdatei und sofort per
#      CONFIG SET, ohne Neustart.
#   4. rspamd neu laden, Konfigurations-Cache des Game-Panels erneuern, pteroq
#      neu starten; danach wird geprüft, dass Redis ohne Kennwort ablehnt und mit
#      Kennwort antwortet.
#
# Wiederholbar: was schon stimmt, bleibt. Wird von mail-dns.sh und game-panel.sh
# geladen (Funktion redis_absichern) und lässt sich auf einem bestehenden Server
# auch allein aufrufen:
#
#     sudo bash deploy/redis-secure.sh
#
# Das Kennwort steht nie in der Ausgabe und nie auf einer Befehlszeile
# (redis-cli bekommt es über REDISCLI_AUTH).

RS_PASS_FILE="/etc/sernuvio/redis.pass"
RS_RSPAMD_CONF="/etc/rspamd/local.d/redis.conf"
RS_GP_DIR="/var/www/pterodactyl"

# Helfer aus install.sh nutzen, sonst einfache eigene
if ! declare -F ok >/dev/null 2>&1; then
    . "$(dirname "${BASH_SOURCE[0]}")/lang.sh"
    sprache_waehlen
    ok()      { printf '    ✓ %s\n' "$(txt "$@")"; }
    hinweis() { printf '    • %s\n' "$(txt "$@")"; }
    fehler()  { printf '    ✗ %s\n' "$(txt "$@")" >&2; }
    schritt() { printf '\n==> %s\n' "$(txt "$@")"; }
fi

rs_conf_datei() {
    local datei
    for datei in /etc/redis/redis.conf /etc/redis.conf /etc/redis/default.conf; do
        [ -f "$datei" ] && { printf '%s' "$datei"; return 0; }
    done
    return 1
}

rs_dienst() {
    if systemctl cat redis-server.service >/dev/null 2>&1; then printf 'redis-server'; else printf 'redis'; fi
}

# Antwortet Redis ohne Kennwort mit PONG?
rs_offen() {
    env -u REDISCLI_AUTH redis-cli -h 127.0.0.1 -p 6379 ping 2>/dev/null | grep -q '^PONG'
}

rs_mit_kennwort() {
    REDISCLI_AUTH="$1" redis-cli --no-auth-warning -h 127.0.0.1 -p 6379 "${@:2}" 2>/dev/null
}

# Einen Schlüssel in einer KEY=VALUE-Datei setzen (ersetzen oder anhängen), Rechte bleiben
rs_env_setzen() {
    local datei="$1" schluessel="$2" wert="$3" tmp
    tmp="$(mktemp "$datei.XXXXXX")" || return 1
    awk -v k="$schluessel" -v v="$wert" '
        BEGIN { gesetzt = 0 }
        $0 ~ "^" k "=" { print k "=" v; gesetzt = 1; next }
        { print }
        END { if (!gesetzt) print k "=" v }
    ' "$datei" > "$tmp" || { rm -f "$tmp"; return 1; }
    chown --reference="$datei" "$tmp" && chmod --reference="$datei" "$tmp" && mv "$tmp" "$datei"
}

redis_absichern() {
    command -v redis-server >/dev/null 2>&1 || return 0
    command -v redis-cli >/dev/null 2>&1 || { hinweis "redis-cli is missing: Redis stays without a password." "redis-cli fehlt: Redis bleibt ohne Kennwort."; return 0; }

    local conf dienst kennwort vorhanden
    conf="$(rs_conf_datei)" || { fehler "Redis configuration not found: Redis stays without a password." "Redis-Konfiguration nicht gefunden: Redis bleibt ohne Kennwort."; return 1; }
    dienst="$(rs_dienst)"
    systemctl is-active --quiet "$dienst" 2>/dev/null || systemctl start "$dienst" >/dev/null 2>&1 || true

    # 1. Kennwort: vorhandenes requirepass übernehmen, sonst die Datei, sonst neu
    vorhanden="$(sed -n 's/^[[:space:]]*requirepass[[:space:]]\{1,\}"\{0,1\}\([^"[:space:]]*\)"\{0,1\}.*$/\1/p' "$conf" | tail -n 1)"
    install -d -o root -g root -m 0755 /etc/sernuvio
    if [ -n "$vorhanden" ]; then
        kennwort="$vorhanden"
    elif [ -s "$RS_PASS_FILE" ]; then
        kennwort="$(tr -d '\n' < "$RS_PASS_FILE")"
    else
        kennwort="$(od -An -tx1 -N32 /dev/urandom | tr -d ' \n')"
    fi
    if [ -z "$kennwort" ] || ! printf '%s' "$kennwort" | grep -Eq '^[A-Za-z0-9._~+=-]{16,255}$'; then
        fehler "The existing Redis password has characters that cannot be handled here. Please adjust it by hand." "Das vorhandene Redis-Kennwort hat Zeichen, die hier nicht verarbeitet werden. Bitte von Hand anpassen."
        return 1
    fi
    ( umask 077; printf '%s\n' "$kennwort" > "$RS_PASS_FILE" )
    chown root:root "$RS_PASS_FILE"
    chmod 0600 "$RS_PASS_FILE"

    # 2a. rspamd
    local rspamd_gruppe=""
    if [ -f "$RS_RSPAMD_CONF" ]; then
        for rspamd_gruppe in _rspamd rspamd; do
            getent group "$rspamd_gruppe" >/dev/null 2>&1 && break
            rspamd_gruppe=""
        done
        local tmp
        tmp="$(mktemp "$RS_RSPAMD_CONF.XXXXXX")"
        grep -v '^[[:space:]]*password[[:space:]]*=' "$RS_RSPAMD_CONF" > "$tmp" || true
        printf 'password = "%s";\n' "$kennwort" >> "$tmp"
        # Nie für alle lesbar: ohne rspamd-Gruppe bleibt es bei root
        chown root:"${rspamd_gruppe:-root}" "$tmp"
        chmod 0640 "$tmp"
        mv "$tmp" "$RS_RSPAMD_CONF"
    fi

    # 2b. Game-Panel
    local gp_env="$RS_GP_DIR/.env"
    if [ -f "$gp_env" ]; then
        rs_env_setzen "$gp_env" REDIS_PASSWORD "$kennwort" || fehler "REDIS_PASSWORD could not be set in the game panel." "REDIS_PASSWORD im Game-Panel nicht gesetzt."
    fi

    # 3. Redis verlangt das Kennwort: dauerhaft in der Datei, sofort per CONFIG SET
    if ! grep -Eq "^[[:space:]]*requirepass[[:space:]]+\"?$kennwort\"?[[:space:]]*$" "$conf"; then
        local tmp
        tmp="$(mktemp "$conf.XXXXXX")"
        grep -Ev '^[[:space:]]*requirepass[[:space:]]' "$conf" > "$tmp" || true
        printf '\n# Von Sernuvio gesetzt (deploy/redis-secure.sh), Kennwort auch in %s\nrequirepass %s\n' \
            "$RS_PASS_FILE" "$kennwort" >> "$tmp"
        chown --reference="$conf" "$tmp" && chmod --reference="$conf" "$tmp" && mv "$tmp" "$conf"
    fi
    if rs_offen; then
        env -u REDISCLI_AUTH redis-cli -h 127.0.0.1 -p 6379 CONFIG SET requirepass "$kennwort" >/dev/null 2>&1 \
            || { systemctl restart "$dienst" >/dev/null 2>&1 || true; }
    fi

    # 4. Nutzer neu laden
    if [ -f "$RS_RSPAMD_CONF" ] && systemctl is-active --quiet rspamd 2>/dev/null; then
        systemctl reload rspamd >/dev/null 2>&1 || systemctl restart rspamd >/dev/null 2>&1 || true
        systemctl is-active --quiet rspamd 2>/dev/null || fehler "rspamd is not running after the reload: journalctl -u rspamd" "rspamd läuft nach dem Neuladen nicht: journalctl -u rspamd"
    fi
    if [ -f "$gp_env" ]; then
        local php_bin
        php_bin="$(sed -n 's/^ExecStart=\([^ ]*\) .*artisan.*/\1/p' /etc/systemd/system/pteroq.service 2>/dev/null | head -n 1)"
        [ -x "$php_bin" ] || php_bin="$(command -v php || true)"
        if [ -n "$php_bin" ] && id pterodactyl >/dev/null 2>&1; then
            ( cd "$RS_GP_DIR" && runuser -u pterodactyl -- "$php_bin" artisan config:clear >/dev/null 2>&1 ) || true
            if [ -f "$RS_GP_DIR/bootstrap/cache/config.php" ] || grep -q 'config:cache' /etc/cron.d/pterodactyl 2>/dev/null; then
                ( cd "$RS_GP_DIR" && runuser -u pterodactyl -- "$php_bin" artisan config:cache >/dev/null 2>&1 ) || true
            fi
        fi
        # Bei der ersten Einrichtung gibt es den Dienst noch nicht
        if systemctl cat pteroq.service >/dev/null 2>&1; then
            systemctl restart pteroq >/dev/null 2>&1 || true
            sleep 2
            systemctl is-active --quiet pteroq 2>/dev/null || fehler "pteroq is not running after the restart: journalctl -u pteroq" "pteroq läuft nach dem Neustart nicht: journalctl -u pteroq"
        fi
    fi

    # Prüfen
    if rs_offen; then
        fehler "Redis still answers without a password." "Redis antwortet weiterhin ohne Kennwort."
        return 1
    fi
    if ! rs_mit_kennwort "$kennwort" ping | grep -q '^PONG'; then
        fehler "Redis does not answer with the password." "Redis antwortet mit dem Kennwort nicht."
        return 1
    fi
    ok "Redis asks for a password (in $RS_PASS_FILE)$([ -f "$RS_RSPAMD_CONF" ] && printf ', rspamd')$([ -f "$gp_env" ] && printf ', game panel') adjusted." "Redis verlangt ein Kennwort (in $RS_PASS_FILE)$([ -f "$RS_RSPAMD_CONF" ] && printf ', rspamd')$([ -f "$gp_env" ] && printf ', Game-Panel') angepasst."
    return 0
}

# Allein aufgerufen: als root ausführen
if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    if [ "$(id -u)" -ne 0 ]; then
        echo "$(txt "Please run as root:" "Bitte als root ausführen:") sudo bash $0" >&2
        exit 1
    fi
    schritt "Securing Redis" "Redis absichern"
    redis_absichern
    exit $?
fi
