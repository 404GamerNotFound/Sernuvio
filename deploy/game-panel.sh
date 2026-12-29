# shellcheck shell=bash
# Pterodactyl-Panel für Spieleserver (Phase 1).
#
# Wird von install.sh geladen, wenn --with-game-panel angegeben ist. Nutzt die
# Helfer ok, hinweis, fehler, abbruch, schritt, pakete_installieren und PM aus
# install.sh. Ohne den Schalter wird nichts davon ausgeführt.
#
# Das Panel läuft als eigener Dienst mit eigener Datenbank, eigenem vHost und
# eigenem Queue-Worker. Es teilt sich nur Webserver und Redis mit Sernuvio.
# Die Zugangsdaten stehen in $GP_ENV (0600), nicht in der Installationsausgabe.

GP_DIR="/var/www/pterodactyl"
GP_ENV="/etc/sernuvio/game-panel.env"
GP_RELEASE_URL="https://github.com/pterodactyl/panel/releases/latest/download/panel.tar.gz"
GP_TIMEZONE="Europe/Berlin"
GP_USER=pterodactyl
GP_ACME=/var/lib/pterodactyl-acme

# PHP 8.2 oder neuer, das Panel verlangt es
gp_php_waehlen() {
    local v
    for v in 8.4 8.3 8.2; do
        if command -v "php$v" >/dev/null 2>&1; then
            GP_PHP="$(command -v "php$v")"
            GP_PHPV="$v"
            return 0
        fi
    done
    if command -v php >/dev/null 2>&1 \
        && php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);'; then
        GP_PHP="$(command -v php)"
        GP_PHPV="$("$GP_PHP" -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
        return 0
    fi
    return 1
}

gp_pakete() {
    if [ "$PM" != "apt" ]; then
        abbruch "The installer sets up the Pterodactyl panel on Debian/Ubuntu only." "Das Pterodactyl-Panel richtet das Installationsskript nur auf Debian/Ubuntu ein."
    fi

    local v="php$GP_PHPV" paket
    local fehlend=()
    schritt "Packages for the panel" "Pakete für das Panel"
    for paket in "$v-cli" "$v-fpm" "$v-gd" "$v-mysql" "$v-mbstring" "$v-bcmath" \
        "$v-xml" "$v-curl" "$v-zip" "$v-intl" redis-server composer tar unzip curl certbot openssl; do
        if ! dpkg-query -W -f='${Status}\n' "$paket" 2>/dev/null | grep -qx 'install ok installed'; then
            fehlend+=("$paket")
        fi
    done
    db_vorhanden || fehlend+=(mariadb-server)
    if [ "${#fehlend[@]}" -gt 0 ]; then
        [ "$OHNE_PAKETE" -eq 0 ] || abbruch "Packages for the panel are missing: ${fehlend[*]}" "Es fehlen Pakete für das Panel: ${fehlend[*]}"
        pakete_installieren "${fehlend[@]}" || abbruch "The panel packages could not be installed." "Die Panel-Pakete konnten nicht installiert werden."
    fi
    GP_COMPOSER="$(command -v composer)"
    ok "Packages for the panel are ready (PHP $GP_PHPV)." "Pakete für das Panel bereit (PHP $GP_PHPV)."
}

gp_datenbank() {
    schritt "Database of the panel" "Datenbank des Panels"
    db_starten || abbruch "The local database does not start." "Die lokale Datenbank startet nicht."
    if [ -e "$GP_ENV" ] || [ -L "$GP_ENV" ]; then
        [ ! -L "$GP_ENV" ] && [ "$(stat -c '%u:%a' "$GP_ENV")" = 0:600 ] \
            || abbruch "The credentials in $GP_ENV must belong to root with mode 0600." "Die Zugangsdaten unter $GP_ENV müssen als root mit Modus 0600 vorliegen."
        [ "$(gp_env_wert GP_HOST)" = "$GP_HOST" ] && [ "$(gp_env_wert GP_ADMIN_MAIL)" = "$GP_ADMIN_MAIL" ] \
            || abbruch "Host name or e-mail differs from the existing panel installation." "Hostname oder E-Mail weicht von der bestehenden Panel-Installation ab."
        GP_DB_PASS="$(gp_env_wert GP_DB_PASS)"
        GP_ADMIN_PASS="$(gp_env_wert GP_ADMIN_PASS)"
        [[ "$GP_DB_PASS" =~ ^[a-zA-Z0-9]+$ && "$GP_ADMIN_PASS" =~ ^[a-zA-Z0-9]+$ ]] \
            || abbruch "The existing panel credentials have an invalid format." "Das Format der bestehenden Panel-Zugangsdaten ist ungültig."
    else
        local belegt
        belegt="$(mysql -u root -NBe "SELECT (SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = 'panel') + (SELECT COUNT(*) FROM mysql.user WHERE User = 'pterodactyl' AND Host = '127.0.0.1')")" \
            || abbruch "The local database administrator is not available." "Der lokale Datenbankadministrator ist nicht verfügbar."
        [ "$belegt" = 0 ] || abbruch "The database panel or the database user pterodactyl is already in use." "Die Datenbank panel oder der Datenbankbenutzer pterodactyl ist bereits belegt."
        GP_DB_PASS="$(openssl rand -hex 24)"
        GP_ADMIN_PASS="Aa1$(openssl rand -hex 16)"
        gp_env_schreiben
    fi

    mysql -u root <<SQL || abbruch "The database for the panel could not be created." "Die Datenbank für das Panel konnte nicht angelegt werden."
CREATE DATABASE IF NOT EXISTS panel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'pterodactyl'@'127.0.0.1' IDENTIFIED BY '$GP_DB_PASS';
GRANT ALL PRIVILEGES ON panel.* TO 'pterodactyl'@'127.0.0.1';
SQL
    ok "Database panel created with user pterodactyl." "Datenbank panel mit Benutzer pterodactyl angelegt."
}

gp_env_wert() { sed -n "s/^$1='\([^']*\)'$/\1/p" "$GP_ENV"; }

gp_env_schreiben() (
    umask 077
    set -o noclobber
    printf "GP_DB_PASS='%s'\nGP_ADMIN_MAIL='%s'\nGP_ADMIN_PASS='%s'\nGP_HOST='%s'\n" \
        "$GP_DB_PASS" "$GP_ADMIN_MAIL" "$GP_ADMIN_PASS" "$GP_HOST" > "$GP_ENV"
)

gp_app_key() (
    local quelle=.env tmp key
    if [ -e .env ]; then
        [ ! -L .env ] && [ "$(stat -c '%U:%a' .env)" = "$GP_USER:600" ] \
            || abbruch "The panel file .env must be private and belong to $GP_USER." "Die Panel-Datei .env muss privat sein und $GP_USER gehören."
        if grep -Eq '^APP_KEY=.+$' .env; then return 0; fi
    else
        quelle=.env.example
    fi
    umask 077
    tmp="$(mktemp .env.XXXXXX)"
    trap 'rm -f -- "$tmp"' EXIT
    key="$(openssl rand -base64 32)"
    sed "/^APP_KEY=/d" "$quelle" > "$tmp"
    printf '\nAPP_KEY=base64:%s\n' "$key" >> "$tmp"
    chown "$GP_USER:$GP_USER" "$tmp"
    mv -T -- "$tmp" .env
)

gp_panel_holen() (
    schritt "Panel files" "Panel-Dateien"
    if [ -f "$GP_DIR/artisan" ]; then
        [ -f "$GP_DIR/vendor/autoload.php" ] || abbruch "The existing panel installation has no Composer dependencies." "Die vorhandene Panel-Installation hat keine Composer-Abhängigkeiten."
        ok "The panel is already in $GP_DIR." "Panel liegt bereits unter $GP_DIR."
        return 0
    fi

    local tmp
    tmp="$(mktemp -d /var/www/.pterodactyl.XXXXXX)"
    trap 'rm -rf -- "$tmp"' EXIT
    chmod 0711 "$tmp"
    curl -fsSL --proto '=https' --proto-redir '=https' --max-time 300 \
        -o "$tmp/panel.tar.gz" "$GP_RELEASE_URL" \
        || abbruch "The panel release could not be downloaded." "Das Panel-Release konnte nicht geladen werden."
    tar -tzf "$tmp/panel.tar.gz" | grep '^\(\./\)\?artisan$' >/dev/null \
        || abbruch "The downloaded archive contains no panel." "Das heruntergeladene Archiv enthält kein Panel."

    chmod 0644 "$tmp/panel.tar.gz"
    install -d -o "$GP_USER" -g "$GP_USER" -m 0755 "$tmp/app"
    cd "$tmp/app" || abbruch "The working folder for the panel is missing." "Der Arbeitsordner für das Panel fehlt."
    umask 022
    runuser -u "$GP_USER" -- tar -xzf "$tmp/panel.tar.gz" --no-same-owner \
        || abbruch "Unpacking the panel failed." "Entpacken des Panels fehlgeschlagen."
    gp_app_key
    runuser -u "$GP_USER" -- env COMPOSER_HOME="$tmp/app/.composer" "$GP_PHP" "$GP_COMPOSER" \
        install --no-dev --optimize-autoloader --no-interaction \
        || abbruch "The Composer dependencies of the panel could not be installed." "Die Composer-Abhängigkeiten des Panels konnten nicht installiert werden."
    rm -rf -- "$tmp/app/.composer"
    chown -hR root:root "$tmp/app"
    chown "$GP_USER:$GP_USER" .env
    chown -hR "$GP_USER:$GP_USER" storage bootstrap/cache
    cd / || exit 1
    mv -T "$tmp/app" "$GP_DIR"
    ok "Panel unpacked to $GP_DIR." "Panel nach $GP_DIR entpackt."
)

gp_artisan() { runuser -u "$GP_USER" -- "$GP_PHP" artisan "$@"; }

# Sitzungen und Warteschlange liegen in Redis: nur mit Kennwort. Es muss in der .env stehen, bevor artisan zum ersten Mal läuft:
# Oft hat es schon jemand gesetzt (rspamd bei der Mail), und dann scheitert sonst jeder Befehl mit NOAUTH.
gp_redis() {
    schritt "Redis"
    # shellcheck source=deploy/redis-secure.sh
    . "$PROJEKT/deploy/redis-secure.sh"
    redis_absichern && return 0
    if rs_offen; then
        hinweis "For now Redis stays without a password; later: sudo bash $PROJEKT/deploy/redis-secure.sh" "Redis bleibt vorerst ohne Kennwort; später: sudo bash $PROJEKT/deploy/redis-secure.sh"
        return 0
    fi
    abbruch "Redis asks for a password that is not known here. Add it as requirepass to the Redis configuration and start again." "Redis verlangt ein Kennwort, das hier nicht bekannt ist. Trage es als requirepass in die Konfiguration von Redis ein und starte erneut."
}

gp_panel_einrichten() (
    schritt "Setting up the panel" "Panel einrichten"
    cd "$GP_DIR" || abbruch "$GP_DIR is missing." "$GP_DIR fehlt."

    gp_app_key

    if [ ! -f "$GP_ENV.configured" ]; then
        gp_artisan package:discover --no-interaction >/dev/null \
            || abbruch "The PHP packages of the panel could not be initialised." "Die PHP-Pakete des Panels konnten nicht initialisiert werden."
        gp_artisan p:environment:setup --no-interaction \
            --author="$GP_ADMIN_MAIL" --url="https://$GP_HOST" --timezone="$GP_TIMEZONE" \
            --cache=redis --session=redis --queue=redis \
            || abbruch "p:environment:setup failed." "p:environment:setup ist fehlgeschlagen."

        gp_artisan p:environment:database --no-interaction \
            --host=127.0.0.1 --port=3306 --database=panel \
            --username=pterodactyl --password="$GP_DB_PASS" \
            || abbruch "p:environment:database failed." "p:environment:database ist fehlgeschlagen."
    fi

    gp_artisan migrate --seed --force --no-interaction \
        || abbruch "The database tables of the panel could not be created." "Die Datenbanktabellen des Panels konnten nicht angelegt werden."

    local admin
    admin="$(mysql -u root -NBe "SELECT COUNT(*) FROM panel.users WHERE email = '$GP_ADMIN_MAIL' AND root_admin = 1")" \
        || abbruch "The administrator account could not be checked." "Das Administratorkonto konnte nicht geprüft werden."
    if [ "$admin" = 0 ]; then
        gp_artisan p:user:make --no-interaction --admin=1 \
            --email="$GP_ADMIN_MAIL" --username=admin \
            --name-first=Panel --name-last=Admin --password="$GP_ADMIN_PASS" >/dev/null \
            || abbruch "The administrator account could not be created." "Das Administratorkonto konnte nicht angelegt werden."
    fi
    install -o root -g root -m 0600 /dev/null "$GP_ENV.configured"
    ok "Panel set up. The credentials are in $GP_ENV (root only)." "Panel eingerichtet. Zugangsdaten stehen in $GP_ENV (nur root)."
)

gp_dienste() {
    schritt "Services of the panel" "Dienste des Panels"

    cat > /etc/cron.d/pterodactyl <<CRON
* * * * * $GP_USER $GP_PHP $GP_DIR/artisan schedule:run >/dev/null 2>&1
CRON
    chmod 0644 /etc/cron.d/pterodactyl

    cat > /etc/systemd/system/pteroq.service <<UNIT
[Unit]
Description=Pterodactyl Queue Worker
After=redis-server.service mariadb.service

[Service]
User=$GP_USER
Group=$GP_USER
WorkingDirectory=$GP_DIR
Restart=always
ExecStart=$GP_PHP $GP_DIR/artisan queue:work --queue=high,standard,low --sleep=3 --tries=3
StartLimitInterval=180
StartLimitBurst=30
RestartSec=5s

[Install]
WantedBy=multi-user.target
UNIT

    systemctl daemon-reload
    systemctl enable --now pteroq >/dev/null 2>&1 && systemctl is-active --quiet pteroq \
        || abbruch "The queue worker pteroq does not start. Check on the server with journalctl -u pteroq." "Der Queue-Worker pteroq startet nicht. Auf dem Server mit journalctl -u pteroq prüfen."
    ok "Cron and queue worker set up." "Cron und Queue-Worker eingerichtet."
}

gp_preflight() {
    [ "$PM" = apt ] || abbruch "The Pterodactyl panel is meant for Debian and Ubuntu." "Das Pterodactyl-Panel ist für Debian und Ubuntu vorgesehen."
    if [ -e "$GP_DIR" ] || [ -L "$GP_DIR" ]; then
        [ ! -L "$GP_DIR" ] && [ -f "$GP_ENV" ] && [ -f "$GP_DIR/artisan" ] \
            && [ "$(stat -c '%u:%a' "$GP_DIR")" = 0:755 ] \
            || abbruch "There is an existing installation in $GP_DIR. It is managed separately." "Unter $GP_DIR liegt eine vorhandene Installation. Sie wird separat verwaltet."
    fi
    gp_web_preflight sernuvio-game-panel
}

gp_web_preflight() {
    local vhosts name="$1"
    case "$WEBSERVER" in
        apache)
            GP_VHOST_DIR=/etc/apache2
            GP_WEB_SERVICE=apache2
            vhosts="$(apache2ctl -S 2>&1)" || abbruch "The Apache configuration could not be checked." "Apache-Konfiguration konnte nicht geprüft werden."
            ;;
        nginx)
            GP_VHOST_DIR=/etc/nginx
            GP_WEB_SERVICE=nginx
            vhosts="$(nginx -T 2>&1)" || abbruch "The nginx configuration could not be checked." "nginx-Konfiguration konnte nicht geprüft werden."
            ;;
    esac

    GP_VHOST="$GP_VHOST_DIR/sites-available/$name.conf"
    GP_LINK="$GP_VHOST_DIR/sites-enabled/$name.conf"
    if printf '%s\n' "$vhosts" | awk -v host="$GP_HOST" -v file="$name.conf:" '
        /^# configuration file / { managed = index($0, "/" file) > 0 }
        !managed && !index($0, "/" file) &&
            (/^[[:space:]]*server_name[[:space:]]/ || /namevhost|alias|\*:80|\*:443/) {
            for (i = 1; i <= NF; i++) if (tolower($i) == host || tolower($i) == host ";") found = 1
        }
        END { exit !found }'; then
        abbruch "The host name $GP_HOST is already used in the web server." "Der Hostname $GP_HOST ist im Webserver bereits belegt."
    fi

    if ! getent ahosts "$GP_HOST" >/dev/null; then
        abbruch "There is no DNS entry for $GP_HOST. Create one for this server." "DNS für $GP_HOST fehlt. Lege den Eintrag für diesen Server an."
    fi
}

gp_fpm() {
    getent passwd "$GP_USER" >/dev/null \
        || useradd --system --user-group --no-create-home --home-dir "$GP_DIR" --shell /usr/sbin/nologin "$GP_USER"
    local pool="/etc/php/$GP_PHPV/fpm/pool.d/sernuvio-game-panel.conf"
    GP_SOCKET="/run/php/sernuvio-game-panel-$GP_PHPV.sock"
    if [ ! -e "$pool" ]; then
        cat > "$pool" <<POOL
[sernuvio-game-panel]
user = $GP_USER
group = $GP_USER
listen = $GP_SOCKET
listen.owner = $WEBUSER
listen.group = $WEBGRUPPE
listen.mode = 0660
pm = ondemand
pm.max_children = 4
php_admin_flag[session.upload_progress.enabled] = off
POOL
        if ! "php-fpm$GP_PHPV" -t || ! systemctl reload "php$GP_PHPV-fpm"; then
            rm -f -- "$pool"
            abbruch "The PHP pool for Pterodactyl could not be loaded." "Der PHP-Pool für Pterodactyl konnte nicht geladen werden."
        fi
    fi
    local versuch
    for ((versuch = 0; versuch < 5; versuch++)); do
        if [ -S "$GP_SOCKET" ]; then return 0; fi
        sleep 1
    done
    abbruch "The PHP pool for Pterodactyl cannot be reached." "Der PHP-Pool für Pterodactyl ist nicht erreichbar."
}

gp_vhost_text() {
    local tls="$1"
    if [ "$WEBSERVER" = apache ]; then
        cat <<APACHE
<VirtualHost *:80>
    ServerName $GP_HOST
    DocumentRoot "$GP_ACME"
    <Directory "$GP_ACME">
        Require all granted
        AllowOverride None
        Options -Indexes
    </Directory>
APACHE
        if [ "$tls" = yes ]; then
            printf '    RedirectMatch 308 "^/(?!\\.well-known/acme-challenge/)(.*)$" "https://%s/$1"\n' "$GP_HOST"
        fi
        printf '</VirtualHost>\n'
        [ "$tls" = yes ] || return 0
        cat <<APACHE
<VirtualHost *:443>
    ServerName $GP_HOST
    DocumentRoot "$GP_DIR/public"
    SSLEngine on
    SSLCertificateFile "$GP_CERT/fullchain.pem"
    SSLCertificateKeyFile "$GP_CERT/privkey.pem"
    <Directory "$GP_DIR/public">
        Require all granted
        AllowOverride FileInfo Options=Indexes,MultiViews
        Options -Indexes
        DirectoryIndex index.php
    </Directory>
    <FilesMatch "\.php$">
        SetHandler "proxy:unix:$GP_SOCKET|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
APACHE
    else
        cat <<NGINX
server {
    listen 80;
    server_name $GP_HOST;
    location ^~ /.well-known/acme-challenge/ { root $GP_ACME; }
NGINX
        if [ "$tls" = yes ]; then
            printf '    location / { return 308 https://%s$request_uri; }\n' "$GP_HOST"
        else
            printf '    location / { return 503; }\n'
        fi
        printf '}\n'
        [ "$tls" = yes ] || return 0
        cat <<NGINX
server {
    listen 443 ssl;
    server_name $GP_HOST;
    ssl_certificate $GP_CERT/fullchain.pem;
    ssl_certificate_key $GP_CERT/privkey.pem;
    root $GP_DIR/public;
    index index.php;
    client_max_body_size 100m;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:$GP_SOCKET;
    }
    location ~ /\. { deny all; }
    location ~ \.php$ { return 404; }
}
NGINX
    fi
}

gp_vhost_laden() (
    local tls="$1" tmp linked=0
    tmp="$(mktemp -d "$GP_VHOST_DIR/sites-available/.sernuvio-game-panel.XXXXXX")"
    trap 'rm -rf -- "$tmp"' EXIT
    if [ -e "$GP_VHOST" ]; then cp -a -- "$GP_VHOST" "$tmp/before"; fi
    if [ -e "$GP_LINK" ] || [ -L "$GP_LINK" ]; then
        [ -L "$GP_LINK" ] && [ "$(readlink -f "$GP_LINK")" = "$GP_VHOST" ] \
            || abbruch "The virtual host entry $GP_LINK is already in use." "Der VHost-Eintrag $GP_LINK ist belegt."
        linked=1
    fi
    gp_vhost_text "$tls" > "$tmp/next"
    chmod 0644 "$tmp/next"
    mv -T -- "$tmp/next" "$GP_VHOST"
    if { [ "$linked" = 1 ] || ln -s "$GP_VHOST" "$GP_LINK"; } \
        && { if [ "$WEBSERVER" = apache ]; then apache2ctl configtest; else nginx -t; fi; } \
        && systemctl reload "$GP_WEB_SERVICE"; then
        return 0
    fi
    if [ "$linked" = 0 ]; then rm -f -- "$GP_LINK"; fi
    if [ -e "$tmp/before" ]; then
        mv -T -- "$tmp/before" "$GP_VHOST"
    else
        rm -f -- "$GP_VHOST"
    fi
    abbruch "The virtual host configuration could not be loaded." "Die VHost-Konfiguration konnte nicht geladen werden."
)

gp_acme_certificate() {
    GP_CERT="/etc/letsencrypt/live/$GP_HOST"
    install -d -o root -g root -m 0755 "$GP_ACME"
    if [ ! -s "$GP_CERT/fullchain.pem" ] || [ ! -s "$GP_CERT/privkey.pem" ]; then
        command -v certbot >/dev/null || abbruch "Certbot is missing for $GP_HOST." "Für $GP_HOST fehlt Certbot."
        gp_vhost_laden no
        certbot certonly --webroot --webroot-path "$GP_ACME" --cert-name "$GP_HOST" \
            --non-interactive --agree-tos -m "$GP_ADMIN_MAIL" -d "$GP_HOST" \
            || abbruch "No certificate for $GP_HOST. Check DNS and whether port 80 is reachable from outside." "Kein Zertifikat für $GP_HOST. Prüfe DNS und den öffentlichen Zugang auf Port 80."
    fi
}

gp_vhost() {
    schritt "Web server and HTTPS for the panel" "Webserver und HTTPS für das Panel"
    if [ "$WEBSERVER" = apache ]; then
        a2enmod proxy_fcgi rewrite ssl >/dev/null
    fi
    gp_acme_certificate
    gp_vhost_laden yes
    curl -fsS --max-time 15 --noproxy '*' --resolve "$GP_HOST:443:127.0.0.1" \
        "https://$GP_HOST/auth/login" -o /dev/null \
        || abbruch "The login page of the panel does not answer over HTTPS." "Die Anmeldeseite des Panels antwortet nicht über HTTPS."
}

gp_installieren() {
    gp_preflight
    gp_php_waehlen || abbruch "The panel needs PHP 8.2 or newer. There is none on this server." "Das Panel braucht PHP 8.2 oder neuer. Auf diesem Server ist keines vorhanden."
    gp_pakete
    # Zertifikate zuerst: Daran scheitert es am ehesten (DNS, Port 80), und dann ist noch nichts eingerichtet
    schritt "Certificates" "Zertifikate"
    gp_acme_certificate
    if [ "${MIT_GAMENODE:-0}" -eq 1 ] && [ -n "${GN_HOST:-}" ]; then gn_zertifikat; fi
    systemctl enable --now redis-server >/dev/null 2>&1 || abbruch "Redis does not start." "Redis startet nicht."
    gp_fpm
    gp_datenbank
    gp_panel_holen
    gp_redis
    gp_panel_einrichten
    gp_dienste
    gp_vhost
    ok "Panel available at https://$GP_HOST." "Panel erreichbar unter https://$GP_HOST."
}
