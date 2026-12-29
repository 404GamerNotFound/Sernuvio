# shellcheck shell=bash
# Statistik: Matomo auf dem Hauptserver, unter /analytics/ auf der Adresse der Oberfläche.
# Wird von install.sh geladen (abschaltbar mit --without-analytics) und benutzt dessen
# Hilfsfunktionen (schritt, ok, hinweis, fehler, pakete_installieren) und Variablen
# (PM, PHPVER, PROJEKT, PANELUSER, PANELGRUPPE, WEBUSER, PANEL_PORT, PANEL_TLS).
#
# Entscheidungen (ausführlich in AGENTS.md, Abschnitt Statistik):
#  - Matomo läuft einmal im Verbund, auf dem Hauptserver. Knoten installieren nichts; sie
#    schicken die Zeilen ihrer Zugriffsprotokolle an diese Instanz (bin/analytics.php).
#  - Das offizielle Paket mit GPG-Prüfung gegen den fest eingetragenen Schlüssel von Matomo,
#    immer die neueste stabile Version: deploy/sernuvio-analytics-update, täglich per Cron.
#    Programm root-eigen, Konfiguration und temporäre Dateien unter /var/lib
#    (PIWIK_USER_PATH über bootstrap.php im Programmordner).
#  - Anmeldung in Matomo mit dem Sernuvio-Konto über das Plugin deploy/matomo-plugin/SernuvioLogin.
#  - Eigene Datenbank in MariaDB, eigener Benutzer, eigener PHP-FPM-Pool.
#  - Eingerichtet ohne den Assistenten im Browser (deploy/matomo-install.php).
#  - Berichte entstehen stündlich über core:archive, nicht beim Aufruf im Browser.

# Nur Ersatz, falls die neueste Version beim ersten Einrichten nicht ermittelbar ist.
# Danach hält sernuvio-analytics-update Matomo aktuell.
MA_VERSION=6.0.0
MA_DIR=/opt/sernuvio-analytics
MA_DATA=/var/lib/sernuvio-analytics
MA_USER=sernuvio-analytics
MA_SOCKET=/run/php/sernuvio-analytics.sock
MA_DB=sernuvio_matomo
MA_INFO=/etc/sernuvio/analytics.json
MA_ADMIN_FILE=/root/sernuvio-analytics-admin.txt
MA_UPDATE=/usr/local/sbin/sernuvio-analytics-update

# Ein Knoten im Verbund hat keine eigene Instanz
ma_ist_knoten() {
    [ -f /etc/sernuvio/cluster-login.json ] && grep -qE '"mode"[[:space:]]*:[[:space:]]*"target"' /etc/sernuvio/cluster-login.json
}

ma_php_version() {
    local v="${PHPVER:-}"
    [ -n "$v" ] || v="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    printf '%s' "$v"
}

# MariaDB: lokal, Datenbank und Benutzer für Matomo. Gibt das Passwort aus, wenn es neu ist.
ma_datenbank() {
    db_vorhanden || pakete_installieren mariadb-server
    if ! db_starten; then
        fehler "No root access to MariaDB/MySQL through the local socket. Statistics skipped." "Kein Zugang als root zu MariaDB/MySQL über den lokalen Socket. Statistik übersprungen."
        return 1
    fi
    local passwort
    passwort="$(openssl rand -hex 24)"
    mysql -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \`$MA_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;
CREATE USER IF NOT EXISTS '$MA_DB'@'localhost' IDENTIFIED BY '$passwort';
ALTER USER '$MA_DB'@'localhost' IDENTIFIED BY '$passwort';
GRANT ALL PRIVILEGES ON \`$MA_DB\`.* TO '$MA_DB'@'localhost';
FLUSH PRIVILEGES;
SQL
    MA_DB_PASSWORT="$passwort"
    return 0
}

analytics_einrichten() {
    schritt "Statistics (Matomo)" "Statistik (Matomo)"

    if [ "$PM" != apt ]; then
        hinweis "Statistics are only set up on Debian/Ubuntu. Skipped." "Statistik wird nur auf Debian/Ubuntu eingerichtet. Übersprungen."
        return 0
    fi
    if ma_ist_knoten; then
        hinweis "Node of a cluster: Matomo runs on the main server. This server sends its logs there." "Knoten im Verbund: Matomo läuft auf dem Hauptserver. Dieser Server schickt seine Protokolle dorthin."
        return 0
    fi
    local v
    v="$(ma_php_version)"
    if [ -z "$v" ]; then
        fehler "Unknown PHP version, statistics skipped." "PHP-Version unbekannt, Statistik übersprungen."
        return 1
    fi
    pakete_installieren "php$v-fpm" "php$v-mysql" "php$v-gd" "php$v-mbstring" "php$v-xml" "php$v-curl" "php$v-intl" "php$v-zip" gnupg curl

    getent passwd "$MA_USER" >/dev/null || useradd -r -M -d "$MA_DATA" -s /usr/sbin/nologin "$MA_USER" 2>/dev/null || true

    mkdir -p "$MA_DATA/config" "$MA_DATA/tmp"
    chown -R "$MA_USER:$MA_USER" "$MA_DATA"
    chmod 0750 "$MA_DATA" "$MA_DATA/config" "$MA_DATA/tmp"

    # Anmelde-Plugin und Aktualisierer; das Update-Skript legt sie in jede neue Version
    mkdir -p "$MA_DIR/plugins-sernuvio"
    rm -rf "$MA_DIR/plugins-sernuvio/SernuvioLogin"
    cp -R "$PROJEKT/deploy/matomo-plugin/SernuvioLogin" "$MA_DIR/plugins-sernuvio/SernuvioLogin"
    chown -R root:root "$MA_DIR/plugins-sernuvio"
    chmod -R u=rwX,go=rX "$MA_DIR/plugins-sernuvio"
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-analytics-update" "$MA_UPDATE"

    # Neueste Version holen (bzw. aktualisieren: mit Sicherung und core:update)
    "$MA_UPDATE" --php "$v" --fallback "$MA_VERSION" 2>&1 | sed 's/^[0-9-]* [0-9:]* /        /'
    if [ ! -f "$MA_DIR/current/core/Version.php" ]; then
        fehler "Matomo is not installed: $(sed -nE 's/.*"message":"([^"]*)".*/\1/p' /etc/sernuvio/analytics-update.json 2>/dev/null)" "Matomo ist nicht installiert: $(sed -nE 's/.*"message":"([^"]*)".*/\1/p' /etc/sernuvio/analytics-update.json 2>/dev/null)"
        return 1
    fi
    grep -q '"result":"error"' /etc/sernuvio/analytics-update.json 2>/dev/null \
        && hinweis "Matomo update: $(sed -nE 's/.*"message":"([^"]*)".*/\1/p' /etc/sernuvio/analytics-update.json)" "Matomo-Aktualisierung: $(sed -nE 's/.*"message":"([^"]*)".*/\1/p' /etc/sernuvio/analytics-update.json)"

    # Eigener PHP-FPM-Pool
    local pool="/etc/php/$v/fpm/pool.d/sernuvio-analytics.conf" web="${WEBUSER:-www-data}"
    cat > "$pool" <<POOL
; Von Sernuvio geschrieben: Statistik (Matomo)
[sernuvio-analytics]
user = $MA_USER
group = $MA_USER
listen = $MA_SOCKET
listen.owner = $web
listen.group = $web
listen.mode = 0660
pm = ondemand
pm.max_children = 8
pm.process_idle_timeout = 60s
php_admin_value[open_basedir] = $MA_DIR/:$MA_DATA/:/tmp/:/usr/share/php/:/dev/urandom
php_admin_value[memory_limit] = 512M
php_admin_value[max_execution_time] = 300
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $MA_DATA/tmp/php-error.log
php_admin_value[session.save_path] = $MA_DATA/tmp
POOL
    if ! "php-fpm$v" -t >/dev/null 2>&1; then
        fehler "PHP-FPM rejects the statistics pool:" "PHP-FPM lehnt den Statistik-Pool ab:"
        "php-fpm$v" -t 2>&1 | tail -n 5 | sed 's/^/        /' >&2
        rm -f "$pool"
        return 1
    fi
    systemctl reload "php$v-fpm" >/dev/null 2>&1 || systemctl restart "php$v-fpm" >/dev/null 2>&1 || true

    local panelport="${PANEL_PORT:-8443}" schema=https
    [ "${PANEL_TLS:-1}" -eq 1 ] || schema=http

    # Einrichten, nur wenn Sernuvio noch keinen Schlüssel hat
    if [ ! -s "$MA_INFO" ]; then
        if [ ! -f "$MA_DATA/config/config.ini.php" ]; then
            ma_datenbank || return 1
        fi
        local adminpass antwort
        # Der Benutzer von Matomo darf den Projektordner nicht lesen: das Skript kommt zu ihm
        install -o "$MA_USER" -g "$MA_USER" -m 0600 "$PROJEKT/deploy/matomo-install.php" "$MA_DATA/tmp/sernuvio-install.php"
        adminpass="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | head -c 20)"
        antwort="$(printf '{"matomo_dir":"%s","user_path":"%s","db":{"host":"localhost","port":3306,"user":"%s","password":"%s","name":"%s"},"admin":{"login":"admin","password":"%s","email":"root@localhost.localdomain"},"import_login":"sernuvio-import"}' \
            "$MA_DIR/current" "$MA_DATA" "$MA_DB" "${MA_DB_PASSWORT:-}" "$MA_DB" "$adminpass" \
            | su -s /bin/sh "$MA_USER" -c "php$v '$MA_DATA/tmp/sernuvio-install.php'" 2>&1 | tail -n 1)"
        rm -f "$MA_DATA/tmp/sernuvio-install.php"
        if ! printf '%s' "$antwort" | grep -q '"ok":true'; then
            fehler "Matomo could not be set up: $antwort" "Matomo ließ sich nicht einrichten: $antwort"
            return 1
        fi
        local token import
        token="$(printf '%s' "$antwort" | sed -nE 's/.*"token":"([a-f0-9]{32})".*/\1/p')"
        import="$(printf '%s' "$antwort" | sed -nE 's/.*"import_token":"([a-f0-9]{32})".*/\1/p')"
        if [ -z "$token" ] || [ -z "$import" ]; then
            fehler "Matomo returned no keys: $antwort" "Matomo hat keine Schlüssel geliefert: $antwort"
            return 1
        fi
        mkdir -p /etc/sernuvio
        printf '{"api_url":"%s://127.0.0.1:%s/analytics/","token":"%s","import_url":"%s://127.0.0.1:%s/analytics/","import_token":"%s","public_path":"/analytics/"}\n' \
            "$schema" "$panelport" "$token" "$schema" "$panelport" "$import" > "$MA_INFO"
        chown root:"${PANELGRUPPE:-$(id -gn "${PANELUSER:-www-data}")}" "$MA_INFO"
        chmod 0640 "$MA_INFO"
        if printf '%s' "$antwort" | grep -q '"installed":false'; then
            umask 077
            printf '%s\n%s: admin\n%s: %s\n' "$(txt "Matomo under /analytics/ on the address of the panel" "Matomo unter /analytics/ auf der Adresse der Oberfläche")" "$(txt User Benutzer)" "$(txt Password Passwort)" "$adminpass" > "$MA_ADMIN_FILE"
            chmod 0600 "$MA_ADMIN_FILE"
            ok "Matomo set up. Access for administrators: $MA_ADMIN_FILE" "Matomo eingerichtet. Zugang für Administratoren: $MA_ADMIN_FILE"
        else
            ok "Matomo was already set up, Sernuvio got new keys" "Matomo war schon eingerichtet, Sernuvio hat neue Schlüssel bekommen"
        fi
    fi

    # Schlüssel für die Anmeldung mit dem Sernuvio-Konto (auch bei älteren Installationen nachtragen)
    if ! grep -q '"sso_secret"' "$MA_INFO"; then
        "php$v" -r '$f = $argv[1]; $d = json_decode((string) file_get_contents($f), true);
            if (!is_array($d)) { exit(1); } $d["sso_secret"] = bin2hex(random_bytes(32));
            file_put_contents($f, json_encode($d, JSON_UNESCAPED_SLASHES) . "\n");' "$MA_INFO" \
            || hinweis "The key for signing in to Matomo could not be created." "Schlüssel für die Anmeldung in Matomo ließ sich nicht anlegen."
    fi
    local sso
    sso="$(sed -nE 's/.*"sso_secret":"([a-f0-9]{64})".*/\1/p' "$MA_INFO")"

    # Nach einem Versionswechsel die Datenbank nachziehen; Einstellungen, die Sernuvio braucht
    su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' core:update --yes --no-interaction" >/dev/null 2>&1 \
        || hinweis "Matomo: core:update reported an error." "Matomo: core:update meldete einen Fehler."
    if [ -n "$sso" ]; then
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' config:set --section=SernuvioLogin --key=secret --value=$sso" >/dev/null 2>&1 || true
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' config:set --section=SernuvioLogin --key=panel_login --value=/analytics-login" >/dev/null 2>&1 || true
        # Nach dem Abmelden zurück ins Panel statt gleich wieder angemeldet
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' config:set --section=General --key=login_logout_url --value='index.php?module=SernuvioLogin&action=loggedOut'" >/dev/null 2>&1 || true
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' plugin:activate SernuvioLogin" >/dev/null 2>&1 \
            || hinweis "Matomo: the SernuvioLogin plugin could not be activated." "Matomo: Das Plugin SernuvioLogin ließ sich nicht aktivieren."
        # Matomo merkt sich die Ereignisse der Plugins; nach neuen Plugin-Dateien leeren
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' cache:clear" >/dev/null 2>&1 || true
    fi
    local einstellung
    # Erreichbar über beliebige Namen der Oberfläche: sie kennt ihren öffentlichen Namen nicht immer
    for einstellung in enable_trusted_host_check=0 enable_browser_archiving_triggering=0 browser_archiving_disabled_enforce=1 \
            enable_auto_update=0 enable_plugins_admin=0 enable_marketplace=0; do
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' config:set --section=General --key=${einstellung%%=*} --value=${einstellung#*=}" >/dev/null 2>&1 || true
    done
    if [ "$schema" = https ]; then
        su -s /bin/sh "$MA_USER" -c "php$v '$MA_DIR/current/console' config:set --section=General --key=force_ssl --value=1" >/dev/null 2>&1 || true
    fi

    # Berichte stündlich berechnen
    cat > /etc/cron.d/sernuvio-analytics <<CRON
# Von Sernuvio geschrieben (install.sh): Berichte von Matomo berechnen
MAILTO=""
17 * * * * $MA_USER /usr/bin/php$v $MA_DIR/current/console core:archive --url=$schema://127.0.0.1:$panelport/analytics/ > $MA_DATA/tmp/archive.log 2>&1
# Täglich auf die neueste Version von Matomo (GPG-geprüft, mit Sicherung und Rückfall)
41 4 * * * root $MA_UPDATE --php $v >> /var/log/sernuvio-analytics-update.log 2>&1
CRON
    chmod 0644 /etc/cron.d/sernuvio-analytics

    analytics_vhost || return 1
    ok "Statistics available under /analytics/ on the address of the panel" "Statistik erreichbar unter /analytics/ auf der Adresse der Oberfläche"
    return 0
}

# Bindet /analytics/ in den vHost der Oberfläche ein, wie das Webmail: eine eigene Datei, im
# vHost eine Zeile. Ausgeliefert werden nur die Einstiegspunkte von Matomo und statische
# Dateien, nie Konfiguration, Code oder Bibliotheken als Datei.
analytics_vhost() {
    local vhost=""
    if command -v nginx >/dev/null 2>&1 && { [ -f /etc/nginx/sites-available/sernuvio.conf ] || [ -f /etc/nginx/conf.d/sernuvio.conf ]; }; then
        vhost=/etc/nginx/sites-available/sernuvio.conf
        [ -f "$vhost" ] || vhost=/etc/nginx/conf.d/sernuvio.conf
        mkdir -p /etc/nginx/snippets
        cat > /etc/nginx/snippets/sernuvio-analytics.conf <<NGX
# Von Sernuvio geschrieben: Statistik (Matomo) unter /analytics/
location = /analytics { return 301 /analytics/; }
location ^~ /analytics/ {
    alias $MA_DIR/current/;
    client_max_body_size 20m;
    # Positivliste: was unten nicht ausdrücklich steht, gibt es nicht (auch nicht console, LICENSE …)
    return 404;

    location = /analytics/ { return 302 /analytics/index.php; }

    # Einstiegspunkte von Matomo; matomo.php nimmt auch den Import der Knoten an
    location ~ ^/analytics/(index|matomo|piwik|js/index|plugins/HeatmapSessionRecording/configs)\\.php\$ {
        fastcgi_split_path_info ^/analytics/(.+\\.php)()\$;
        fastcgi_pass unix:$MA_SOCKET;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $MA_DIR/current/\$fastcgi_script_name;
        fastcgi_param SCRIPT_NAME /analytics/\$fastcgi_script_name;
        fastcgi_param HTTP_PROXY "";
        fastcgi_read_timeout 300;
    }
    # Alles andere mit .php, Konfiguration, Code, Bibliotheken und versteckte Dateien nicht
    location ~ \\.php { return 404; }
    location ~ ^/analytics/(config|tmp|core|lang|vendor|misc/user)(/|\$) { return 404; }
    location ~ /\\. { return 404; }
    # Statische Dateien der Oberfläche von Matomo
    location ~ \\.(css|js|gif|png|jpe?g|svg|ico|woff2?|ttf|eot|map|webp)\$ { expires 1h; }
}
NGX
        if ! grep -q 'sernuvio-analytics' "$vhost"; then
            cp -p "$vhost" "$vhost.vor-analytics"
            awk '
                /^[[:space:]]*location \/ \{/ && !getan {
                    print "    # sernuvio-analytics"
                    print "    include /etc/nginx/snippets/sernuvio-analytics.conf;"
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
        fehler "nginx rejects the statistics include, virtual host restored:" "nginx lehnt die Einbindung der Statistik ab, vHost zurückgesetzt:"
        nginx -t 2>&1 | tail -n 4 | sed 's/^/        /' >&2
        [ -f "$vhost.vor-analytics" ] && mv "$vhost.vor-analytics" "$vhost"
        return 1
    fi

    if command -v apachectl >/dev/null 2>&1 && { [ -f /etc/apache2/sites-available/sernuvio.conf ] || [ -f /etc/httpd/conf.d/sernuvio.conf ]; }; then
        vhost=/etc/apache2/sites-available/sernuvio.conf
        [ -f "$vhost" ] || vhost=/etc/httpd/conf.d/sernuvio.conf
        mkdir -p /etc/sernuvio/analytics
        cat > /etc/sernuvio/analytics/apache.conf <<APA
# Von Sernuvio geschrieben: Statistik (Matomo) unter /analytics/
Alias /analytics $MA_DIR/current
<Directory $MA_DIR/current>
    Require all granted
    AllowOverride None
    Options -Indexes +FollowSymLinks
    DirectoryIndex index.php
    <FilesMatch "\\.(ini|md|txt|json|lock|dist|log|sh|yml|yaml|xml|twig)\$">
        Require all denied
    </FilesMatch>
</Directory>
<LocationMatch "^/analytics/(config|tmp|core|lang|vendor|misc/user)(/|\$)">
    Require all denied
</LocationMatch>
<LocationMatch "^/analytics/.*\\.php\$">
    Require all denied
</LocationMatch>
<LocationMatch "^/analytics/(index|matomo|piwik|js/index)\\.php\$">
    Require all granted
    SetHandler "proxy:unix:$MA_SOCKET|fcgi://localhost"
</LocationMatch>
APA
        if ! grep -q 'sernuvio-analytics' "$vhost"; then
            cp -p "$vhost" "$vhost.vor-analytics"
            awk '
                /^[[:space:]]*<\/VirtualHost>/ && !getan {
                    print "    # sernuvio-analytics"
                    print "    Include /etc/sernuvio/analytics/apache.conf"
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
        fehler "Apache rejects the statistics include, virtual host restored:" "Apache lehnt die Einbindung der Statistik ab, vHost zurückgesetzt:"
        apachectl configtest 2>&1 | tail -n 4 | sed 's/^/        /' >&2
        [ -f "$vhost.vor-analytics" ] && mv "$vhost.vor-analytics" "$vhost"
        return 1
    fi

    hinweis "No virtual host of the panel found (--no-panel?). Matomo is installed but not linked." "Kein vHost der Oberfläche gefunden (--no-panel?). Matomo ist installiert, aber nicht eingebunden."
    return 0
}
