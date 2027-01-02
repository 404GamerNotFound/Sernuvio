#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

sprache_waehlen
fail() { printf 'Rollout: %s\n' "$(txt "$@")" >&2; exit 1; }
if [ "${1:-}" = --help ]; then
    printf '%s\n' 'bash sernuvio-update.run [--dry-run] [--migrate] [--health-url=http(s)://...]' "$(txt '--migrate: back up the database and apply open migrations before the exchange' '--migrate: Datenbank sichern und offene Migrationen vor dem Austausch anwenden')"
    exit 0
fi
dry_run=false
migrate=false
health_url=
join_code=
for option in "$@"; do
    case "$option" in
        --dry-run) dry_run=true ;;
        --migrate) migrate=true ;;
        --join=*) join_code="${option#*=}" ;;
        --health-url=*) health_url="${option#*=}" ;;
        *) fail "Unknown option $option" "Unbekannte Option $option" ;;
    esac
done
[ -z "$health_url" ] || [[ "$health_url" =~ ^https?://[^[:space:]]+$ ]] || fail 'Invalid check URL.' 'Ungültige Prüf-URL.'
[ "$(id -u)" -eq 0 ] || fail 'Please run this as root on the target server.' 'Auf dem Zielserver als root ausführen.'
[[ "${release_sha256:-}" =~ ^[a-f0-9]{64}$ ]] || fail 'Please build the package with rollout.sh build.' 'Das Paket mit rollout.sh build erstellen.'
type release_path >/dev/null 2>&1 || fail 'Invalid package.' 'Ungültiges Paket.'
marker=/etc/sernuvio/installed
[ -f "$marker" ] && [ ! -L "$marker" ] && [ "$(stat -c %u "$marker")" = 0 ]     && (( (8#$(stat -c %a "$marker") & 022) == 0 )) || fail 'No trusted Sernuvio installation found.' 'Keine vertrauenswürdige Sernuvio-Installation gefunden.'
app_path="$(sed -n 's/^Projekt: //p' "$marker")"
[[ "$app_path" = /* && "$app_path" != / ]] || fail 'Invalid installation path.' 'Ungültiger Installationspfad.'
app="$(realpath -e "$app_path")"
panel="$(sed -n 's/^Oberflaeche: \([^:]*\):.*$/\1/p' "$marker")"
[[ "$panel" =~ ^[a-z_][a-z0-9_-]*$ ]] && id "$panel" >/dev/null || fail 'The panel user was not recognised.' 'Panel-Benutzer nicht erkannt.'
[ "$app" != / ] && [ -f "$app/public/index.php" ] && [ -f "$app/config/app.php" ]     && [ -d "$app/storage" ] || fail 'The installation path is incomplete.' 'Installationspfad ist unvollständig.'

systemctl_path="$(command -v systemctl)" || fail 'systemd is missing.' 'systemd fehlt.'
php_bin="$(command -v php)" || fail 'The PHP command line is missing.' 'PHP-CLI fehlt.'
exec 9>/run/sernuvio-program-rollout.lock
flock -n 9 || fail 'An update is already running on this server.' 'Auf diesem Server läuft bereits ein Rollout.'
work="$(mktemp -d /var/tmp/sernuvio-rollout.XXXXXX)"
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/release"
archive_line="$(awk '/^__SERNUVIO_RELEASE_ARCHIVE__$/ {print NR+1; exit}' "$0")"
[ -n "$archive_line" ] || fail 'The package contains no archive.' 'Paket enthält kein Archiv.'
tail -n "+$archive_line" "$0" > "$work/release.tgz"
printf '%s  %s\n' "$release_sha256" "$work/release.tgz" | sha256sum -c --status - || fail 'The checksum does not match.' 'Prüfsumme stimmt nicht.'
tar -tzf "$work/release.tgz" > "$work/manifest"
while IFS= read -r file; do
    release_path "$file" || fail "Path not allowed in the archive: $file" "Nicht erlaubter Archivpfad $file"
done < "$work/manifest"
tar -xzf "$work/release.tgz" --no-same-owner --no-same-permissions -C "$work/release"
for required in public/index.php config/routes.php src/Core/App.php vendor/autoload.php deploy/apply-release.sh deploy/sudo-rule.sh deploy/wireguard-port.sh deploy/sernuvio.sudoers; do
    [ -f "$work/release/$required" ] || fail "The package lacks $required" "Im Paket fehlt $required"
done
while IFS= read -r file; do
    target="$work/release/$file"
    [ -f "$target" ] && [ ! -L "$target" ] && [ "$(realpath -m "$target")" = "$target" ]         || fail "Invalid file in the archive: $file" "Ungültige Archivdatei $file"
    case "$file" in
        *.php|deploy/sernuvio-apply|deploy/sernuvio-cert|deploy/sernuvio-php|deploy/sernuvio-discover|deploy/sernuvio-site-isolation|deploy/sernuvio-composer|deploy/sernuvio-terminal|deploy/sernuvio-update)
            "$php_bin" -l "$target" >/dev/null ;;
        *.sh|deploy/sernuvio-sync|deploy/sernuvio-cert-hook)
            bash -n "$target" ;;
    esac
done < "$work/manifest"

probe() {
    if [ "$health_url" = cli ]; then
        # Der Panel-Code startet unter seinem Konto, liest Datenbank und alle Routen
        sudo -u "$panel" -- "$php_bin" -r 'require $argv[1] . "/vendor/autoload.php"; Sernuvio\Core\App::init($argv[1]); Sernuvio\Core\App::router(); echo 200;' "$app" 2>/dev/null || true
        return
    fi
    "$php_bin" -r '
$context = stream_context_create([
    "http" => ["timeout" => 5, "ignore_errors" => true, "follow_location" => false],
    "ssl" => ["verify_peer" => false, "verify_peer_name" => false],
]);
@file_get_contents($argv[1], false, $context);
echo substr($http_response_header[0] ?? "", 9, 3);
' "$health_url"
}

if [ -z "$health_url" ]; then
    # Läuft die Oberfläche unter einer eigenen Domain, antwortet 8443 nicht: dann ohne HTTP prüfen
    health_url=https://127.0.0.1:8443/login
    case "$(probe)" in 200|301|302|303) ;; *) health_url=cli ;; esac
fi
before="$(probe)"
case "$before" in 200|301|302|303) ;; *) fail "The panel was not reachable before the update (HTTP $before)." "Panel vor dem Rollout nicht erreichbar (HTTP $before)." ;; esac
mapfile -t php_units < <("$systemctl_path" list-units --type=service --state=running --no-legend --plain | awk '$1 ~ /^php([0-9.]+)?-fpm\.service$/ {print $1}')
[ "${#php_units[@]}" -gt 0 ] || fail 'No running PHP-FPM service.' 'Kein laufender PHP-FPM-Hauptdienst.'
migrations_pending=false
mapfile -t migrations < <(find "$work/release/database/migrations" -maxdepth 1 -name '*.sql' -printf '%f\n' | LC_ALL=C sort)
# Read-only check. A code rollback must never require restoring a live database.
if ! sudo -u "$panel" -- "$php_bin" -r '
$config = (require $argv[1])["database"];
$dsn = $config["dsn"];
$options = str_starts_with($dsn, "sqlite:")
    ? [PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]
    : [];
$db = new PDO($dsn, $config["user"] ?? null, $config["password"] ?? null, $options);
$done = $db->query("SELECT name FROM migrations")->fetchAll(PDO::FETCH_COLUMN);
$pending = array_diff(array_slice($argv, 2), $done);
if ($pending !== []) {
    fwrite(STDERR, "Open database migrations: " . implode(", ", $pending) . PHP_EOL);
    exit(1);
}
' "$app/config/app.php" "${migrations[@]}"; then
    "$migrate" || fail 'No files changed yet. Migrate the database schema with a backup first (or use --migrate).' 'Dateien noch nicht geändert. Datenbankschema vor dem Code-Wechsel mit Sicherung migrieren (oder --migrate angeben).'
    migrations_pending=true
fi

key="$(printf %s "$app" | sha256sum | cut -c1-20)"
rollouts="/var/lib/sernuvio-rollouts"
previous="$rollouts/$key/files"
if [ -e "$rollouts" ] || [ -L "$rollouts" ]; then
    [ -d "$rollouts" ] && [ "$(realpath -m "$rollouts")" = "$rollouts" ] \
        && [ "$(stat -c %u:%a "$rollouts")" = 0:700 ] || fail 'Unsafe backup path.' 'Unsicherer Sicherungspfad.'
fi
if [ -f "$previous" ]; then
    [ "$(realpath -m "$previous")" = "$previous" ] \
        && [ "$(stat -c %u:%a "$previous")" = 0:600 ] || fail 'Unsafe file list of the last update.' 'Unsichere Rollout-Dateiliste.'
    while IFS= read -r file; do
        release_path_before "$file" || fail "Invalid path in the last file list: $file" "Ungültiger bisheriger Programmpfad $file"
    done < "$previous"
    LC_ALL=C sort -u "$work/manifest" "$previous" > "$work/touched"
else
    cp "$work/manifest" "$work/touched"
fi

# Dollar-free, root-owned absolute destinations only. Existing project-level
# symlinks such as /var/www/.../current have already been resolved above.
check_target() {
    local target="$1"
    [ "$(realpath -m "$target")" = "$target" ] && [ ! -L "$target" ]         && { [ ! -e "$target" ] || [ -f "$target" ]; } || fail "The target is not a safe regular file: $target" "Ziel ist keine sichere reguläre Datei: $target"
}
while IFS= read -r file; do check_target "$app/$file"; done < "$work/touched"

# Binaries copied out of the repository during installation also need updating.
declare -A system_sources=()
for helper in sernuvio-apply sernuvio-php sernuvio-cert sernuvio-discover sernuvio-update sernuvio-site-isolation sernuvio-composer sernuvio-python sernuvio-node sernuvio-firewall sernuvio-mail sernuvio-mail-fetch sernuvio-mail-list sernuvio-fpm-pool sernuvio-sitetool sernuvio-phpapp sernuvio-docker sernuvio-terminal sernuvio-ssh sernuvio-protect sernuvio-vpn sernuvio-vm sernuvio-steam sernuvio-serverbackup sernuvio-ftp sernuvio-usage sernuvio-cluster sernuvio-mail-policy sernuvio-mail-guard sernuvio-panel-cert sernuvio-mail-tls sernuvio-analytics-update sernuvio-sync sernuvio-sync-bridge.php sernuvio-sync-catalog.php; do
    target="/usr/local/sbin/$helper"
    if [ -f "$target" ]; then
        [ -f "$work/release/deploy/$helper" ] || fail "The package lacks the installed helper $helper" "Im Paket fehlt der installierte Helfer $helper"
        system_sources["$target"]="$work/release/deploy/$helper"
    fi
done
# Neue Helfer, die ohne install.sh auskommen: Sie holen sich beim Einrichten selbst, was ihnen fehlt.
# Bei einem Rückrollen verschwinden sie wieder, weil es keine vorige Fassung gibt.
for helper in sernuvio-serverbackup sernuvio-ftp sernuvio-usage sernuvio-cluster sernuvio-mail-policy sernuvio-mail-guard sernuvio-mail-fetch sernuvio-mail-list; do
    if [ -f "$work/release/deploy/$helper" ] && [ ! -e "/usr/local/sbin/$helper" ]; then
        system_sources["/usr/local/sbin/$helper"]="$work/release/deploy/$helper"
    fi
done
[ -f /usr/local/lib/sernuvio/sernuvio_radicale.py ] && system_sources[/usr/local/lib/sernuvio/sernuvio_radicale.py]="$work/release/deploy/sernuvio_radicale.py"
[ -f "$work/release/deploy/sernuvio-sendmail" ] && system_sources[/usr/local/bin/sernuvio-sendmail]="$work/release/deploy/sernuvio-sendmail"
if [ -f /etc/letsencrypt/renewal-hooks/deploy/sernuvio ]; then
    system_sources[/etc/letsencrypt/renewal-hooks/deploy/sernuvio]="$work/release/deploy/sernuvio-cert-hook"
fi
# Protokolle liegen seit 0.25 in einem root-eigenen Ordner; der alte Eintrag drehte sie in Ordnern der Webseiten
if [ -f /etc/logrotate.d/sernuvio ] && ! grep -qF '/var/log/sernuvio/' /etc/logrotate.d/sernuvio; then
    system_sources[/etc/logrotate.d/sernuvio]="$work/release/deploy/sernuvio.logrotate"
fi
# Auch die sudo-Regel: Ohne sie darf das Panel keinen Helfer starten, auch nicht den für sein nächstes Update
if [ -d /etc/sudoers.d ]; then
    . "$work/release/deploy/sudo-rule.sh"
    if sudo_regel_bauen "$work/release/deploy/sernuvio.sudoers" "$panel" "$work/sudoers"; then
        system_sources[/etc/sudoers.d/sernuvio]="$work/sudoers"
    else
        printf '%s\n' "$(txt 'Note: visudo rejects the sudo rule, it stays unchanged.' 'Hinweis: visudo lehnt die sudo-Regel ab, sie bleibt unverändert.')" >&2
    fi
fi
for target in "${!system_sources[@]}"; do check_target "$target"; done

printf '%s\n' "$(txt "Check OK $(hostname) $app" "Vorprüfung OK $(hostname) $app")"     "$(txt "Program files in the package:" "Programmdateien im Paket:") $(wc -l < "$work/manifest")"     "$(txt "Protected: storage/, config/app.php, local configuration and all server data outside the program code." "Geschützt: storage/, config/app.php, lokale Konfiguration und alle Serverdaten außerhalb des Programmcodes.")"
if "$dry_run"; then
    exit 0
fi

if "$migrations_pending"; then
    # Migrationen ergänzen nur, der bisherige Code läuft damit weiter. Zurückgerollt wird die Datenbank nie.
    chmod -R a+rX "$work"
    sudo -u "$panel" -- "$php_bin" -r '
[, $app, $release, $sicherung] = $argv;
require $release . "/vendor/autoload.php";
$config = (require $app . "/config/app.php")["database"];
if (!str_starts_with($config["dsn"], "sqlite:")) {
    fwrite(STDERR, "Only SQLite is backed up automatically. Please back up the database and run php bin/migrate.php." . PHP_EOL);
    exit(1);
}
umask(0077);
$db = new PDO($config["dsn"], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("VACUUM INTO " . $db->quote($sicherung));
$db = null;
Sernuvio\Core\App::init($app);
foreach ((new Sernuvio\Core\Migrator($release . "/database/migrations"))->run() as $name) {
    echo "Migration $name", PHP_EOL;
}
' "$app" "$work/release" "$app/storage/vor-update-$(date +%Y%m%d-%H%M%S).sqlite" || fail 'The migration failed. The program files are unchanged.' 'Migration fehlgeschlagen. Programmdateien unverändert.'
fi

state="$rollouts/$key"
[ "$(realpath -m "$state")" = "$state" ] || fail 'Unsafe backup path.' 'Unsicherer Sicherungspfad.'
install -d -o root -g root -m 0700 "$rollouts" "$state"
backup="$(mktemp -d "$state/before.XXXXXX")"
printf '%s %s\n' "$(txt "Backup for a rollback:" "Rückrollsicherung:")" "$backup"
backup_file() {
    local target="$1"
    if [ -e "$target" ]; then
        mkdir -p "$backup/files$(dirname "$target")"
        cp -a -- "$target" "$backup/files$target"
    fi
}
while IFS= read -r file; do backup_file "$app/$file"; done < "$work/touched"
for target in "${!system_sources[@]}"; do backup_file "$target"; done
backup_file "$previous"
install_file() {
    local source="$1" target="$2" mode="$3" scratch
    if [ ! -d "$(dirname "$target")" ]; then
        install -d -o root -g root -m 0755 "$(dirname "$target")"
    fi
    scratch="$(mktemp "$(dirname "$target")/.sernuvio-rollout.XXXXXX")"
    install -o root -g root -m "$mode" -- "$source" "$scratch"
    mv -fT -- "$scratch" "$target"
}

restore_file() {
    local target="$1"
    if [ -f "$backup/files$target" ]; then
        cp -a -- "$backup/files$target" "$target"
    elif [ -f "$target" ]; then
        rm -f -- "$target"
    fi
}

rollback() {
    trap - ERR INT TERM
    local failed=false file target
    while IFS= read -r file; do restore_file "$app/$file" || failed=true; done < "$work/touched"
    for target in "${!system_sources[@]}"; do restore_file "$target" || failed=true; done
    restore_file "$previous" || failed=true
    "$systemctl_path" reload "${php_units[@]}" || failed=true
    if "$failed"; then printf '%s %s\n' "$(txt "Rollback incomplete. Backup:" "Rückrollen unvollständig. Sicherung:")" "$backup" >&2
    else printf '%s %s\n' "$(txt "Code rolled back. Backup:" "Code zurückgerollt. Sicherung:")" "$backup" >&2
    fi
    exit 1
}
trap rollback ERR INT TERM
while IFS= read -r file; do
    if [ -f "$work/release/$file" ]; then
        mode=0644
        if [ -x "$work/release/$file" ]; then mode=0755; fi
        install_file "$work/release/$file" "$app/$file" "$mode"
    elif [ -f "$app/$file" ]; then
        rm -f -- "$app/$file"
    fi
done < "$work/touched"
for target in "${!system_sources[@]}"; do
    mode=0440
    if [ "$target" != /etc/sudoers.d/sernuvio ]; then
        mode=0755
        [ ! -e "$target" ] || mode="$(stat -c %a "$target")"
    fi
    install_file "${system_sources[$target]}" "$target" "$mode"
done
"$systemctl_path" reload "${php_units[@]}"
after="$(probe)"
[ "$after" = "$before" ]
sudo -u "$panel" -- "$php_bin" -r 'require $argv[1] . "/vendor/autoload.php"; Sernuvio\Core\App::init($argv[1]);' "$app"
install_file "$work/manifest" "$previous" 0600
trap - ERR INT TERM
. "$work/release/deploy/wireguard-port.sh"
wireguard_nachziehen || true
. "$work/release/deploy/fpm-sandbox.sh"
fpm_doppelte || true
fpm_freigeben "${php_units[@]}" || printf '%s\n' "$(txt 'Note: the PHP service could not be changed, see the system check.' 'Hinweis: Der PHP-Dienst ließ sich nicht umstellen, siehe Systemprüfung.')" >&2
. "$work/release/deploy/panel-ipv6.sh"
for vhost in /etc/nginx/sites-available/sernuvio.conf /etc/nginx/conf.d/sernuvio.conf; do
    if panel_ipv6_tls "$vhost"; then
        if nginx -t >/dev/null 2>&1; then "$systemctl_path" reload nginx || true; else cp -p "$vhost.vor-ipv6-tls" "$vhost"; fi
    fi
    if panel_http_host "$vhost"; then
        if nginx -t >/dev/null 2>&1; then "$systemctl_path" reload nginx || true; else cp -p "$vhost.vor-http-host" "$vhost"; fi
    fi
done
. "$work/release/deploy/nginx-single.sh"
nginx_einer || printf '%s\n' "$(txt 'Note: nginx is running twice and could not be restarted: systemctl restart nginx' 'Hinweis: nginx läuft doppelt und ließ sich nicht neu starten: systemctl restart nginx')" >&2
# Bis 0.34 kam unter Debian 13 (Dovecot 2.4) keine Mail an: Dessen Vorgaben kürzten die Domain weg und legten den Posteingang nach /var/mail
dov=/etc/dovecot/conf.d/90-sernuvio.conf
if grep -qs '(Dovecot 2.4)' "$dov" && ! grep -q '^mail_inbox_path' "$dov"; then
    konten=/etc/dovecot/conf.d/auth-sernuvio.conf.ext
    cp -p "$dov" "$work/90-sernuvio.conf"
    cp -p "$konten" "$work/auth-sernuvio.conf.ext"
    # Heimatordner nicht im Maildir, sonst erscheinen Dovecots eigene Ordner als Mailordner
    sed -i -E 's#^( *(mail_)?home = /var/vmail/)%#\1sieve/%#' "$dov" "$konten"
    printf '%s\n' 'mail_inbox_path = /var/vmail/%{user | domain}/%{user | username}' 'maildir_very_dirty_syncs = no' 'protocol lmtp {' '  auth_username_format = %{user | lower}' '}' >> "$dov"
    if doveconf -n >/dev/null 2>&1; then "$systemctl_path" reload dovecot || true; else cat "$work/90-sernuvio.conf" > "$dov"; cat "$work/auth-sernuvio.conf.ext" > "$konten"; fi
fi
. "$work/release/deploy/sieve-port.sh"
sieve_port_schliessen || printf '%s\n' "$(txt 'Note: Dovecot is still listening on port 2000: ss -ltnp "sport = :2000"' 'Hinweis: Dovecot lauscht weiter auf Port 2000: ss -ltnp "sport = :2000"')" >&2
# Webmail im Aussehen des Panels
if [ -d /opt/sernuvio-webmail/current/skins/elastic ]; then "$php_bin" "$work/release/deploy/roundcube-skin.php" /opt/sernuvio-webmail/current || true; fi
. "$work/release/deploy/memory.sh"
speicher_sparen || true
# Bis 0.33 konnte OpenDKIM die Schlüssel nicht lesen, und Postfix wies Mails dieser Domains ab
if id opendkim >/dev/null 2>&1 && [ -d /etc/opendkim/keys ]; then
    find /etc/opendkim/keys -mindepth 1 -maxdepth 1 -type d -exec chgrp opendkim {} + || true
    find /etc/opendkim/keys -mindepth 2 -maxdepth 2 -type f -name '*.private' -exec chown opendkim {} + || true
fi
# Alte Stände aufräumen, die fünf neuesten bleiben. Klappt das nicht, ist das Update trotzdem gut.
aeltere() { find "$1" -mindepth 1 -maxdepth 1 -type "$2" -name "$3" -printf '%T@ %p\n' 2>/dev/null | sort -rn | sed '1,5d;s/^[^ ]* //'; }
aeltere "$state" d 'before.*' | while IFS= read -r alt; do rm -rf -- "$alt"; done || true
aeltere "$app/storage" f 'vor-update-*.sqlite' | while IFS= read -r alt; do sudo -u "$panel" -- rm -f -- "$alt" </dev/null; done || true
printf 'ROLLOUT OK %s · Panel HTTP %s · %s %s\n' "$(hostname)" "$after" "$(txt Backup Sicherung)" "$backup"
# In einen Verbund aufnehmen: derselbe Befehl wie auf einem neuen Server
if [ -n "$join_code" ]; then /usr/local/sbin/sernuvio-cluster "--join=$join_code" || exit 1; fi
exit 0
