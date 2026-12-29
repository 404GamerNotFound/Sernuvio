#!/usr/bin/env bash
# PostgreSQL für die Webseiten auf diesem Server. Eingebunden von install.sh (--with-postgres), wiederholbar.
# Lauscht nur auf dem Server selbst. Das Panel bekommt eine Rolle, die Datenbanken und Rollen anlegen darf, aber kein Superuser ist.

pg_einrichten() {
    schritt "PostgreSQL"
    if [ "$PM" != apt ]; then
        hinweis "Debian and Ubuntu only. Skipped." "Nur auf Debian und Ubuntu. Übersprungen."
        return 0
    fi
    if ! command -v pg_lsclusters >/dev/null 2>&1 || [ -z "$(pg_lsclusters -h 2>/dev/null)" ]; then
        local versuch meldung=""
        # Das Einrichten des Pakets bricht ab und zu ab und gelingt beim zweiten Mal
        for versuch in 1 2; do
            if meldung="$(DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends postgresql postgresql-client 2>&1)"; then
                versuch=0
                break
            fi
            sleep 3
            DEBIAN_FRONTEND=noninteractive dpkg --configure -a >/dev/null 2>&1 || true
        done
        if [ "$versuch" != 0 ] && [ -z "$(pg_lsclusters -h 2>/dev/null)" ]; then
            fehler "PostgreSQL could not be installed:" "PostgreSQL ließ sich nicht installieren:"
            tail -n 12 <<<"$meldung" | sed 's/^/        /' >&2
            return 1
        fi
    fi
    # Damit Webseiten es benutzen können: die Erweiterung für jede vorhandene PHP-Version
    local v
    for v in /etc/php/*/fpm; do
        v="$(basename "$(dirname "$v")")"
        [ -x "/usr/sbin/php-fpm$v" ] || continue
        if DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends "php$v-pgsql" >/dev/null 2>&1; then
            systemctl reload "php$v-fpm" >/dev/null 2>&1 || true
        else
            hinweis "php$v-pgsql is not available here. PHP $v cannot use PostgreSQL." "php$v-pgsql gibt es hier nicht. PHP $v kann PostgreSQL nicht benutzen."
        fi
    done
    systemctl enable --now postgresql >/dev/null 2>&1 || true
    local port i
    port="$(pg_lsclusters -h | awk '$4 ~ /online/ {p = $3} END {print p}')"
    for ((i = 0; i < 20; i++)); do
        [ -n "$port" ] && runuser -u postgres -- psql -X -p "$port" -Atc 'SELECT 1' >/dev/null 2>&1 && break
        sleep 1
        port="$(pg_lsclusters -h | awk '$4 ~ /online/ {p = $3} END {print p}')"
    done
    if [ -z "$port" ]; then
        fehler "PostgreSQL is not running (pg_lsclusters)." "PostgreSQL läuft nicht (pg_lsclusters)."
        return 1
    fi
    local datei=/etc/sernuvio/postgres.json kw=""
    [ -s "$datei" ] && kw="$(sed -n 's/.*"password":"\([0-9a-f]\{40,\}\)".*/\1/p' "$datei")"
    [ -n "$kw" ] || kw="$(openssl rand -hex 24)"
    # Jeder Kunde hat eine eigene Rolle: Die mitgelieferten Datenbanken gehen sie nichts an
    if ! runuser -u postgres -- psql -X -q -p "$port" -v ON_ERROR_STOP=1 >/dev/null <<SQL
DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'sernuvio') THEN CREATE ROLE sernuvio; END IF; END \$\$;
ALTER ROLE sernuvio LOGIN NOSUPERUSER CREATEDB CREATEROLE PASSWORD '$kw';
REVOKE ALL ON DATABASE postgres, template1 FROM PUBLIC;
GRANT CONNECT ON DATABASE postgres TO sernuvio;
SQL
    then
        fehler "The management account in PostgreSQL could not be created." "Das Verwaltungskonto in PostgreSQL ließ sich nicht anlegen."
        return 1
    fi
    printf '{"host":"127.0.0.1","port":%s,"user":"sernuvio","password":"%s"}\n' "$port" "$kw" > "$datei.neu"
    chown root:"$(id -gn "$PANELUSER")" "$datei.neu"
    chmod 0640 "$datei.neu"
    mv "$datei.neu" "$datei"
    if ! PGPASSWORD="$kw" psql -X -h 127.0.0.1 -p "$port" -U sernuvio -d postgres -Atc 'SELECT 1' >/dev/null 2>&1; then
        rm -f "$datei"
        fehler "Signing in with a password does not work. pg_hba.conf lacks the usual line for 127.0.0.1 (scram-sha-256)." "Die Anmeldung mit Kennwort klappt nicht. In pg_hba.conf fehlt die übliche Zeile für 127.0.0.1 (scram-sha-256)."
        return 1
    fi
    ok "PostgreSQL is running on 127.0.0.1:$port. Create databases in the website." "PostgreSQL läuft auf 127.0.0.1:$port. Datenbanken legt man bei der Webseite an."
}
