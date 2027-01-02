#!/usr/bin/env bash
#
# Sernuvio — Einrichtung eines Servers.
#
# Bereitet alles vor, was Sernuvio braucht: Pakete, Ordner und Rechte, den
# Schlüssel, die privilegierten Helfer samt sudo-Regel, den Eintrag für den
# Planer, die Datenbank, einen vHost für die Oberfläche und das erste
# Administratorkonto.
#
# Das Skript ist wiederholbar: Was schon da ist, bleibt, wie es ist. Keine
# vorhandene Konfiguration wird überschrieben, kein Schlüssel neu erzeugt.
#
#   sudo ./install.sh                     mit einer Rückfrage vor der Paketinstallation
#   sudo ./install.sh --web               zum Durchklicken im Browser
#   sudo ./install.sh --yes               ohne Rückfragen
#   sudo ./install.sh --no-packages       Pakete nur benennen, nicht installieren
#   sudo ./install.sh --lang=de           Ausgaben auf Deutsch (Vorgabe: Englisch)
#   sudo ./install.sh --help              alle Schalter
#
set -euo pipefail

# Ubuntu startet nach jeder Paketinstallation von selbst Dienste neu, viele zugleich. nginx kam dabei nicht immer wieder hoch.
export NEEDRESTART_MODE=l

# --- Ausgabe ---------------------------------------------------------------

# Jede Meldung steht zweimal da, erst englisch, dann deutsch: ok "Done." "Fertig."
# shellcheck source=deploy/lang.sh
. "$(dirname "${BASH_SOURCE[0]}")/deploy/lang.sh" || { echo "deploy/lang.sh is missing. Please run install.sh from the Sernuvio folder." >&2; exit 1; }
sprache_waehlen
for arg in "$@"; do case "$arg" in --lang=en|--lang=de) sprache_waehlen "${arg#*=}" ;; esac; done

if [ -t 1 ] && [ "$(tput colors 2>/dev/null || echo 0)" -ge 8 ]; then
    F_ROT=$'\033[31m'; F_GRUEN=$'\033[32m'; F_GELB=$'\033[33m'
    F_BLAU=$'\033[34m'; F_FETT=$'\033[1m'; F_AUS=$'\033[0m'
else
    F_ROT=''; F_GRUEN=''; F_GELB=''; F_BLAU=''; F_FETT=''; F_AUS=''
fi

schritt() { printf '\n%s==>%s %s%s%s\n' "$F_BLAU" "$F_AUS" "$F_FETT" "$(txt "$@")" "$F_AUS"; }
ok()      { printf '    %s✓%s %s\n' "$F_GRUEN" "$F_AUS" "$(txt "$@")"; }
hinweis() { printf '    %s•%s %s\n' "$F_GELB" "$F_AUS" "$(txt "$@")"; }
PROBLEME=0
fehler()  { PROBLEME=$((PROBLEME + 1)); printf '    %s✗%s %s\n' "$F_ROT" "$F_AUS" "$(txt "$@")" >&2; }
abbruch() { fehler "$@"; exit 1; }

# set -e beendet das Skript wortlos. Ohne diese Meldung stünde im Protokoll nur,
# was zuletzt geklappt hat. $- ohne e: dort bricht nichts ab, also auch keine Meldung.
abbruch_melden() {
    case "$-" in *e*) ;; *) return 0 ;; esac
    fehler "Stopped unexpectedly: ${1##*/}, line $2" "Unerwartet abgebrochen: ${1##*/}, Zeile $2"
}
set -E
trap 'abbruch_melden "${BASH_SOURCE[0]}" "$LINENO"' ERR

# Freier Platz in MB dort, wohin Pakete und Datenbanken kommen
platz_frei() { df -Pm /var/lib 2>/dev/null | awk 'NR == 2 {print $4}'; }

# Ubuntu Server teilt dem System bei der Installation oft nur einen Teil der Platte zu.
platz_hinweis() {
    local quelle rest
    quelle="$(findmnt -no SOURCE --target /var/lib 2>/dev/null || true)"
    rest="$(lvs --noheadings --units m --nosuffix -o vg_free "$quelle" 2>/dev/null | awk '{print int($1)}' || true)"
    if [ "${rest:-0}" -ge 1000 ]; then
        hinweis "$rest MB of the disk are not allocated yet. This gives them to the system:" "Auf der Platte sind noch $rest MB nicht zugeteilt. So bekommt das System sie dazu:"
        hinweis "sudo lvextend -r -l +100%FREE $quelle"
    else
        hinweis "Enlarge the disk or free some space: sudo apt-get clean; df -h shows the current state." "Vergrößere die Platte oder schaffe Platz: sudo apt-get clean; df -h zeigt den Stand."
    fi
}

# --- Schalter --------------------------------------------------------------

JA=0
BEITRITT=""
OHNE_PAKETE=0
OHNE_MYSQL=0
OHNE_IMPORT=0
WEBSERVER=""
PANEL_PORT="8443"
PANEL_HOST=""
OHNE_PANEL=0
PANEL_HTTP=0
OHNE_ADMIN=0
ADMIN_MAIL=""
ADMIN_NAME="Administrator"
ADMIN_BENUTZER=""
ADMIN_PASSWORT=""
VHOST_ROOT="/var/www/vhosts"
WEBUSER=""
PANELUSER=""
OHNE_TRENNUNG=0
ZIELORDNER=""
MIT_GAMEPANEL=0
NUR_SPIELE=0
NUR_VMS=0
NUR_STEAM=0
GP_HOST=""
GP_ADMIN_MAIL=""
MIT_GAMENODE=0
GN_PANEL_URL=""
GN_TOKEN=""
GN_TOKEN_FILE=""
GN_NODE=""
MIT_HARDENING=1
MIT_DNS=1
MIT_MAIL=1
MIT_WEBMAIL=1
MIT_ANALYTICS=1
MIT_DOCKER=0
MIT_VMS=0
MIT_STEAM=0
MIT_FTP=0
MIT_KALENDER=1
MIT_POSTGRES=0
# Vorgabe: auf einem neuen Server ja, auf einem eingerichteten nur, wenn es dort schon läuft
MIT_QUOTA=auto
VM_PLATZ=""
HD_IGNORE=""
HD_AUTO_UPDATES=1
OHNE_MELDUNG=0
HD_SSH_KEYS_ONLY=0
HD_SSH_VPN_ONLY=0
HD_SSH_SFTP=0
GN_HOST=""
GN_EMAIL=""
GC_HERKUNFT=""
MIT_GAMECONNECT=0
MYSQL_LOKAL=0
SERVERNAME_NEU=""
WEB=0
WEB_PORT=8444
WEB_MINUTEN=60

# Geheimnisse der Web-Einrichtung kommen über die Umgebung, nicht über die Befehlszeile,
# und sollen nicht an jedes Programm weitergereicht werden, das von hier aus startet.
ADMIN_PASSWORT="${SERNUVIO_SETUP_ADMIN_PASSWORD:-}"
MYSQL_VORGABE_HOST="${SERNUVIO_SETUP_MYSQL_HOST:-}"
MYSQL_VORGABE_PORT="${SERNUVIO_SETUP_MYSQL_PORT:-}"
MYSQL_VORGABE_USER="${SERNUVIO_SETUP_MYSQL_USER:-}"
MYSQL_VORGABE_PASSWORT="${SERNUVIO_SETUP_MYSQL_PASSWORD:-}"
unset SERNUVIO_SETUP_ADMIN_PASSWORD SERNUVIO_SETUP_MYSQL_HOST SERNUVIO_SETUP_MYSQL_PORT \
    SERNUVIO_SETUP_MYSQL_USER SERNUVIO_SETUP_MYSQL_PASSWORD

hilfe() {
    if [ "$SV_LANG" = de ]; then
        cat <<'HILFE'
Sernuvio — Einrichtung

  --web                    Einrichtung im Browser: zeigt einen Link mit Code, alles Weitere
                           wird dort angeklickt, an- und abgewählt. Ist der Server schon
                           eingerichtet, zeigt die Seite zuerst eine Prüfung.
  --web-port=8444          Port der Web-Einrichtung (nur währenddessen offen)
  --web-minutes=60         so lange gilt der Link ohne Benutzung (5 bis 1440)
  --lang=en|de             Sprache der Ausgaben (Vorgabe: Englisch; wird gemerkt)
  --yes                    keine Rückfragen stellen
  --no-packages            fehlende Pakete nur benennen, nicht installieren
  --no-mysql-setup         MySQL-Einrichtung überspringen
  --mysql-local            Zugang zum MariaDB-Server auf diesem Server selbst anlegen
  --server-name=…          vollständiger Name dieses Servers, z. B. server1.example.de
                           (wichtig für Mail; setzt den Hostnamen)
  --no-import-websites     keine bestehenden Webseiten importieren
  --webserver=nginx|apache Webserver, für den eingerichtet wird (sonst: erkannt)
  --panel-port=8443        Port, auf dem die Oberfläche erreichbar wird
  --panel-host=panel.de    Hostname statt Port (dann Port 443)
  --panel-http             Oberfläche ohne HTTPS ausliefern (nur hinter einem
                           Proxy sinnvoll, der die Verschlüsselung übernimmt)
  --no-panel               keinen vHost für die Oberfläche anlegen
  --no-admin               kein Administratorkonto anlegen
  --admin-email=…          E-Mail des ersten Kontos
  --admin-name=…           Name des ersten Kontos (nur zur Anzeige)
  --admin-username=…       Benutzername, mit dem man sich statt der E-Mail anmelden kann
  --admin-password=…       Passwort des ersten Kontos (sonst: Abfrage)
  --vhost-root=/var/www/vhosts   Basisverzeichnis der Kundenwebseiten
  --web-user=www-data      Benutzer, unter dem PHP läuft (sonst: erkannt)
  --panel-user=sernuvio    eigener Benutzer für die Oberfläche. Er bekommt
                           einen eigenen PHP-FPM-Pool; die Webseiten laufen
                           weiter unter dem Webserver-Benutzer. Dadurch kommt
                           eine übernommene Webseite nicht an den Schlüssel,
                           die Datenbank und den Ablageordner der Anwendung.
  --move-to=/opt/sernuvio  Projekt zuerst dorthin verschieben und von dort
                           weiterlaufen. Nötig, wenn es in einem Ordner liegt,
                           der schon eine andere Aufgabe hat (/root, /var/www).
                           Ohne Angabe wird in diesem Fall gefragt.
  --keep-web-user          Oberfläche weiter unter dem Webserver-Benutzer
                           laufen lassen (wie vor Version 0.13) — nur, wenn
                           der eigene Pool nicht in Frage kommt
  --games-only             Nur gewählte Spieleserver-Komponenten einrichten
  --with-game-panel        Pterodactyl-Panel für Spieleserver auf diesem Server
                           einrichten (PHP 8.2+, MariaDB, Redis, Apache oder nginx). Braucht
                           --game-panel-host und --game-panel-email.
  --game-panel-host=…      Hostname des Panels (eigene Domain, DNS vorher setzen)
  --game-panel-email=…     E-Mail für das Panel-Konto und das Zertifikat
  --with-game-node         Spielhost einrichten: Docker und Wings
  --with-postgres          PostgreSQL für die Webseiten, neben MySQL/MariaDB
  --with-docker            Docker für Webseiten: fertige Apps hinter einer Domain
  --with-vms               Virtuelle Maschinen und Container mit Incus (Debian ab 13, Ubuntu ab 24.04)
  --vm-size=GB             Speicherplatz für die Maschinen (Vorgabe: 60 % des freien Platzes)
  --vms-only               Nur die virtuellen Maschinen einrichten
  --with-steam             Spieleserver mit SteamCMD, ohne Pterodactyl (Debian und Ubuntu, x86-64)
  --steam-only             Nur SteamCMD einrichten
  --with-ftp               SFTP und FTP für Webseiten mit ProFTPD (Debian und Ubuntu)
  --with-disk-quota        Speicherplatz je Webseite vom Dateisystem begrenzen (ext4; Vorgabe auf neuen Servern)
  --without-disk-quota     nicht einrichten; eine vorhandene Quote bleibt
  --game-connect           Pterodactyl selbst mit Sernuvio verbinden: Standort, Schlüssel und,
                           mit --with-game-node, dieser Server als Spielhost samt Ports
  --game-origin=…          Adresse, unter der Sernuvio im Browser geöffnet wird; von dort darf
                           die Live-Konsole kommen (Vorgabe: Adresse und Port der Oberfläche)
  --game-node-host=…       Eigener Wings-Hostname für das TLS-Zertifikat
  --game-node-email=…      E-Mail für das Wings-Zertifikat
  --game-node-panel=…      Adresse des Panels, mit dem Wings sich verbindet
  --game-node-token-file=… Root-lesbare Datei mit dem Token aus dem Panel
  --game-node-token=…      Token aus dem Panel (Knoten, Konfiguration)
  --game-node-id=…         Knoten-ID aus dem Panel
  Standardmäßig richtet der Installer auch Serverschutz, DNS und Mail ein.
  Ein schon laufender fremder DNS- oder Mailserver wird erkannt und nicht angefasst.
  --without-hardening      ohne Serverschutz (Firewall ufw/firewalld, Fail2ban, ModSecurity).
                           Mit Schutz öffnet die Firewall, was lauscht, plus SSH, 80, 443,
                           53/udp für DNS und die Ports von Wings. Datenbanken bleiben zu.
  --hardening-ignore=…     IP-Adressen (durch Leerzeichen getrennt), die Fail2ban
                           nie sperrt, z. B. die eigene Adresse
  --without-auto-updates   ohne automatische Sicherheitsupdates des Systems
  --ssh-keys-only          SSH nur noch mit Schlüssel, root nicht mit Passwort.
                           Nur wenn schon ein Schlüssel hinterlegt ist; sonst Hinweis.
  --ssh-vpn-only           SSH nur noch über WireGuard oder Tailscale (nur mit ufw)
                           Das SFTP der Webseiten geht weiter von außen.
  --ssh-include-sftp       mit --ssh-vpn-only: auch das SFTP nur noch über VPN
                           Beide SSH-Schalter gelten 10 Minuten auf Probe, wenn die
                           laufende Sitzung nicht beweist, dass man noch hereinkommt.
                           Ohne Schalter fragt der Installer danach.
  --join=CODE              diesen Server in einen Verbund aufnehmen; den Code gibt es im
                           Hauptpanel unter Server → Server hinzufügen
  --without-usage-report   ohne stündliche Meldung an sernuvio.de (zufällige Kennung, Version,
                           Betriebssystem, PHP, Webserver; keine Domains, keine Kundendaten)
  --without-dns            ohne eigenen DNS-Server (PowerDNS, API nur auf 127.0.0.1)
  --without-mail           ohne Mail (Postfix, Dovecot, OpenDKIM, Rspamd, Sieve)
  --without-calendar       ohne Kalender und Kontakte zu den Postfächern (Radicale)
  --without-webmail        ohne Webmail (Roundcube unter /webmail/ auf der Adresse der Oberfläche)
  --without-analytics      ohne Statistik (Matomo unter /analytics/; Knoten im Verbund installieren
                           es nie, sie schicken ihre Zugriffsprotokolle an den Hauptserver)
  --help                   diese Übersicht
HILFE
        return
    fi
    cat <<'HELP'
Sernuvio setup

  --web                    Setup in the browser: shows a link with a code, everything else is
                           chosen there. If the server is already set up, the page shows
                           a check first.
  --web-port=8444          Port of the web setup (only open while it runs)
  --web-minutes=60         how long the link stays valid without being used (5 to 1440)
  --lang=en|de             Language of the output (default: English; it is remembered)
  --yes                    do not ask any questions
  --no-packages            only name missing packages, do not install them
  --no-mysql-setup         skip the MySQL setup
  --mysql-local            create the access to the MariaDB server on this server automatically
  --server-name=…          full name of this server, e.g. server1.example.com
                           (important for mail; sets the host name)
  --no-import-websites     do not import existing websites
  --webserver=nginx|apache Web server to set up for (otherwise: detected)
  --panel-port=8443        Port of the panel
  --panel-host=panel.com   Host name instead of a port (then port 443)
  --panel-http             Serve the panel without HTTPS (only useful behind a proxy
                           that takes care of the encryption)
  --no-panel               do not create a virtual host for the panel
  --no-admin               do not create an administrator account
  --admin-email=…          E-mail of the first account
  --admin-name=…           Name of the first account (only displayed)
  --admin-username=…       Username for signing in instead of the e-mail address
  --admin-password=…       Password of the first account (otherwise: you are asked)
  --vhost-root=/var/www/vhosts   Base directory of the customer websites
  --web-user=www-data      User that runs PHP (otherwise: detected)
  --panel-user=sernuvio    Separate user for the panel. It gets its own PHP-FPM pool;
                           the websites keep running as the web server user. This way a
                           hacked website cannot reach the secret, the database and the
                           drop folder of the application.
  --move-to=/opt/sernuvio  Move the project there first and continue from there. Needed
                           if it lies in a folder that already has another purpose
                           (/root, /var/www). Without this option you are asked.
  --keep-web-user          Keep running the panel as the web server user (as before
                           version 0.13). Only if a separate pool is not possible.
  --games-only             Only set up the chosen game server parts
  --with-game-panel        Set up the Pterodactyl panel for game servers on this server
                           (PHP 8.2+, MariaDB, Redis, Apache or nginx). Needs
                           --game-panel-host and --game-panel-email.
  --game-panel-host=…      Host name of that panel (its own domain, set up DNS first)
  --game-panel-email=…     E-mail for the panel account and the certificate
  --with-game-node         Set up a game host: Docker and Wings
  --with-postgres          PostgreSQL for the websites, next to MySQL/MariaDB
  --with-docker            Docker for websites: ready-made apps behind a domain
  --with-vms               Virtual machines and containers with Incus (Debian 13+, Ubuntu 24.04+)
  --vm-size=GB             Disk space for the machines (default: 60 % of the free space)
  --vms-only               Only set up the virtual machines
  --with-steam             Game servers with SteamCMD, without Pterodactyl (Debian and Ubuntu, x86-64)
  --steam-only             Only set up SteamCMD
  --with-ftp               SFTP and FTP for websites with ProFTPD (Debian and Ubuntu)
  --with-disk-quota        Let the file system limit the disk space per website (ext4; default on new servers)
  --without-disk-quota     do not set it up; an existing quota stays
  --game-connect           Connect Pterodactyl with Sernuvio automatically: location, keys and,
                           with --with-game-node, this server as a game host including ports
  --game-origin=…          Address used to open Sernuvio in the browser; the live console may
                           come from there (default: address and port of the panel)
  --game-node-host=…       Separate Wings host name for the TLS certificate
  --game-node-email=…      E-mail for the Wings certificate
  --game-node-panel=…      Address of the panel Wings connects to
  --game-node-token-file=… File with the token from the panel, readable by root
  --game-node-token=…      Token from the panel (node, configuration)
  --game-node-id=…         Node ID from the panel
  By default the installer also sets up server hardening, DNS and mail.
  Another DNS or mail server that is already running is detected and left alone.
  --without-hardening      no server hardening (firewall ufw/firewalld, Fail2ban, ModSecurity).
                           With hardening the firewall opens what is listening, plus SSH, 80, 443,
                           53/udp for DNS and the ports of Wings. Databases stay closed.
  --hardening-ignore=…     IP addresses (separated by spaces) that Fail2ban never
                           blocks, e.g. your own address
  --without-auto-updates   no automatic security updates of the system
  --ssh-keys-only          SSH only with a key, root not with a password.
                           Only if a key is already stored; otherwise a note.
  --ssh-vpn-only           SSH only through WireGuard or Tailscale (only with ufw).
                           SFTP of the websites still works from outside.
  --ssh-include-sftp       with --ssh-vpn-only: SFTP through the VPN only as well
                           Both SSH options are on trial for 10 minutes if the current
                           session does not prove that you can still get in.
                           Without these options the installer asks.
  --join=CODE              add this server to a cluster; the code comes from the main panel
                           under Servers → Add server
  --without-usage-report   no hourly report to sernuvio.de (random ID, version, operating
                           system, PHP, web server; no domains, no customer data)
  --without-dns            no DNS server of its own (PowerDNS, API only on 127.0.0.1)
  --without-mail           no mail (Postfix, Dovecot, OpenDKIM, Rspamd, Sieve)
  --without-calendar       no calendar and contacts for the mailboxes (Radicale)
  --without-webmail        no webmail (Roundcube under /webmail/ on the address of the panel)
  --without-analytics      no statistics (Matomo under /analytics/; nodes of a cluster never
                           install it, they send their access logs to the main server)
  --help                   this overview
HELP
}

# Für den Fall, dass sich der Installer nach dem Verschieben selbst neu
# startet: dieselben Schalter noch einmal mitgeben.
URSPRUNGS_ARGUMENTE=("$@")

for arg in "$@"; do
    case "$arg" in
        --lang=en|--lang=de) ;;   # schon oben ausgewertet
        --lang=*)            abbruch "--lang: please use en or de." "--lang: bitte en oder de angeben." ;;
        --yes|-y)            JA=1 ;;
        --web)               WEB=1; JA=1 ;;
        --join=*)            BEITRITT="${arg#*=}" ;;
        --web-port=*)        WEB_PORT="${arg#*=}" ;;
        --web-minutes=*)     WEB_MINUTEN="${arg#*=}" ;;
        --server-name=*)     SERVERNAME_NEU="${arg#*=}" ;;
        --mysql-local)       MYSQL_LOKAL=1 ;;
        --game-connect)      MIT_GAMECONNECT=1 ;;
        --game-origin=*)     GC_HERKUNFT="${arg#*=}" ;;
        --no-packages)       OHNE_PAKETE=1 ;;
        --no-mysql-setup)    OHNE_MYSQL=1 ;;
        --no-import-websites) OHNE_IMPORT=1 ;;
        --no-panel)          OHNE_PANEL=1 ;;
        --panel-http)        PANEL_HTTP=1 ;;
        --no-admin)          OHNE_ADMIN=1 ;;
        --webserver=*)       WEBSERVER="${arg#*=}" ;;
        --panel-port=*)      PANEL_PORT="${arg#*=}" ;;
        --panel-host=*)      PANEL_HOST="${arg#*=}" ;;
        --admin-email=*)     ADMIN_MAIL="${arg#*=}" ;;
        --admin-name=*)      ADMIN_NAME="${arg#*=}" ;;
        --admin-username=*)  ADMIN_BENUTZER="${arg#*=}" ;;
        --admin-password=*)  ADMIN_PASSWORT="${arg#*=}" ;;
        --vhost-root=*)      VHOST_ROOT="${arg#*=}" ;;
        --web-user=*)        WEBUSER="${arg#*=}" ;;
        --panel-user=*)      PANELUSER="${arg#*=}" ;;
        --move-to=*)         ZIELORDNER="${arg#*=}" ;;
        --keep-web-user)     OHNE_TRENNUNG=1 ;;
        --games-only)        NUR_SPIELE=1 ;;
        --vms-only)          NUR_VMS=1; MIT_VMS=1 ;;
        --with-vms)          MIT_VMS=1 ;;
        --steam-only)        NUR_STEAM=1; MIT_STEAM=1 ;;
        --with-steam)        MIT_STEAM=1 ;;
        --with-ftp)          MIT_FTP=1 ;;
        --with-disk-quota)   MIT_QUOTA=1 ;;
        --without-disk-quota) MIT_QUOTA=0 ;;
        --vm-size=*)         VM_PLATZ="${arg#*=}" ;;
        --with-game-panel)   MIT_GAMEPANEL=1 ;;
        --game-panel-host=*) GP_HOST="${arg#*=}" ;;
        --game-panel-email=*) GP_ADMIN_MAIL="${arg#*=}" ;;
        --with-game-node)    MIT_GAMENODE=1 ;;
        --game-node-host=*)  GN_HOST="${arg#*=}" ;;
        --game-node-email=*) GN_EMAIL="${arg#*=}" ;;
        --game-node-panel=*) GN_PANEL_URL="${arg#*=}" ;;
        --game-node-token=*) GN_TOKEN="${arg#*=}" ;;
        --game-node-token-file=*) GN_TOKEN_FILE="${arg#*=}" ;;
        --game-node-id=*)    GN_NODE="${arg#*=}" ;;
        --with-hardening)    MIT_HARDENING=1 ;;   # Standard, bleibt für alte Aufrufe
        --with-dns)          MIT_DNS=1 ;;
        --with-mail)         MIT_MAIL=1 ;;
        --without-hardening) MIT_HARDENING=0 ;;
        --without-dns)       MIT_DNS=0 ;;
        --without-mail)      MIT_MAIL=0; MIT_WEBMAIL=0 ;;
        --without-webmail)   MIT_WEBMAIL=0 ;;
        --without-calendar)  MIT_KALENDER=0 ;;
        --without-analytics) MIT_ANALYTICS=0 ;;
        --with-docker)       MIT_DOCKER=1 ;;
        --with-postgres)     MIT_POSTGRES=1 ;;
        --hardening-ignore=*) HD_IGNORE="${arg#*=}" ;;
        --without-auto-updates) HD_AUTO_UPDATES=0 ;;
        --without-usage-report) OHNE_MELDUNG=1 ;;
        --ssh-keys-only)     HD_SSH_KEYS_ONLY=1 ;;
        --ssh-vpn-only)      HD_SSH_VPN_ONLY=1 ;;
        --ssh-include-sftp)  HD_SSH_SFTP=1 ;;
        --help|-h)           hilfe; exit 0 ;;
        *)                   abbruch "Unknown option: $arg (--help lists them all)" "Unbekannter Schalter: $arg (--help zeigt alle)" ;;
    esac
done

# Als Hosting-Server in einen Verbund: ohne Fragen und ohne eigenes Konto. DNS, Mail und Statistik laufen auf dem Hauptserver.
# --web kommt von get.sh mit und gilt dann nicht.
if [ -n "$BEITRITT" ]; then
    [[ "$BEITRITT" =~ ^[A-Za-z0-9_-]{80,800}$ ]] || abbruch "--join: this code is not valid. Please copy the whole command from the panel." "--join: Dieser Code ist ungültig. Bitte den ganzen Befehl aus dem Panel kopieren."
    WEB=0; JA=1; OHNE_ADMIN=1; OHNE_MELDUNG=1; MYSQL_LOKAL=1
    MIT_DNS=0; MIT_MAIL=0; MIT_WEBMAIL=0; MIT_KALENDER=0; MIT_ANALYTICS=0
fi

frage_ja() {
    # Frage, englisch und deutsch. Mit --yes immer ja.
    [ "$JA" -eq 1 ] && return 0
    local antwort
    printf '    %s [%s] ' "$(txt "$@")" "$(txt Y/n J/n)"
    read -r antwort </dev/tty || return 1
    case "${antwort:-j}" in [jJyY]*|'') return 0 ;; *) return 1 ;; esac
}

# Serverschutz-Schalter früh prüfen
if [ "$MIT_HARDENING" -eq 0 ] && [ "$HD_SSH_KEYS_ONLY$HD_SSH_VPN_ONLY" != 00 ]; then
    abbruch "--ssh-keys-only and --ssh-vpn-only are part of server hardening and do not work with --without-hardening." "--ssh-keys-only und --ssh-vpn-only gehören zum Serverschutz und gehen nicht mit --without-hardening."
fi
if [ "$MIT_HARDENING" -eq 1 ] && [ -n "$HD_IGNORE" ]; then
    for ip in $HD_IGNORE; do
        [[ "$ip" =~ ^[0-9a-fA-F.:]+(/[0-9]{1,3})?$ ]] || abbruch "--hardening-ignore: invalid address: $ip" "--hardening-ignore: ungültige Adresse: $ip"
    done
fi

# Spieleserver-Schalter früh prüfen, bevor irgendetwas installiert wird
spiel_hostname() {
    [ "${#1}" -le 253 ] && [[ "$1" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$ ]]
}
spiel_email() { [[ "$1" =~ ^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$ ]]; }

[[ "$WEB_PORT" =~ ^[0-9]{4,5}$ ]] && [ "$WEB_PORT" -ge 1024 ] && [ "$WEB_PORT" -le 65535 ] \
    || abbruch "--web-port: please use a port between 1024 and 65535." "--web-port: bitte einen Port zwischen 1024 und 65535 angeben."
[[ "$WEB_MINUTEN" =~ ^[1-9][0-9]{0,3}$ ]] && [ "$WEB_MINUTEN" -ge 5 ] && [ "$WEB_MINUTEN" -le 1440 ] \
    || abbruch "--web-minutes: please use 5 to 1440 minutes." "--web-minutes: bitte 5 bis 1440 Minuten angeben."
if [ -n "$SERVERNAME_NEU" ] && ! spiel_hostname "$SERVERNAME_NEU"; then
    abbruch "--server-name needs a full name, e.g. server1.example.com" "--server-name braucht einen vollständigen Namen, z. B. server1.example.de"
fi
if [ "$MIT_GAMECONNECT" -eq 1 ] && [ "$MIT_GAMEPANEL" -eq 0 ]; then
    abbruch "--game-connect only works together with --with-game-panel." "--game-connect gehört zu --with-game-panel."
fi
if [ -n "$GC_HERKUNFT" ] && ! [[ "$GC_HERKUNFT" =~ ^https://[a-z0-9.-]+(:[0-9]{1,5})?$ ]]; then
    abbruch "--game-origin needs an address like https://panel.example.com:8443" "--game-origin braucht eine Adresse wie https://panel.example.de:8443"
fi

if [ "$MIT_GAMEPANEL" -eq 1 ]; then
    if ! spiel_hostname "$GP_HOST"; then
        abbruch "--with-game-panel needs --game-panel-host=<host name>, e.g. games.example.com" "--with-game-panel braucht --game-panel-host=<Hostname>, z. B. spiele.example.de"
    fi
    if ! spiel_email "$GP_ADMIN_MAIL"; then
        abbruch "--with-game-panel needs --game-panel-email=<e-mail>" "--with-game-panel braucht --game-panel-email=<E-Mail>"
    fi
    [ "$GP_HOST" != "$PANEL_HOST" ] || abbruch "Pterodactyl needs a different host name than the Sernuvio panel." "Pterodactyl braucht einen anderen Hostnamen als das Sernuvio-Panel."
fi

if [ "$MIT_GAMENODE" -eq 1 ] && [ -n "$GN_HOST$GN_EMAIL" ]; then
    spiel_hostname "$GN_HOST" && spiel_email "$GN_EMAIL" \
        || abbruch "A Wings certificate needs both --game-node-host and --game-node-email." "Für ein Wings-Zertifikat sind --game-node-host und --game-node-email erforderlich."
    [ "$GN_HOST" != "$GP_HOST" ] && [ "$GN_HOST" != "$PANEL_HOST" ] \
        || abbruch "Wings needs its own host name." "Wings braucht einen eigenen Hostnamen."
fi

if [ "$MIT_GAMENODE" -eq 1 ] && [ -n "${GN_PANEL_URL}${GN_TOKEN}${GN_TOKEN_FILE}${GN_NODE}" ]; then
    if ! [[ "$GN_PANEL_URL" =~ ^https://[a-zA-Z0-9.-]+(:[0-9]{1,5})?/?$ && "$GN_NODE" =~ ^[1-9][0-9]*$ ]]; then
        abbruch "The Wings connection needs an HTTPS panel address and a numeric node ID." "Die Wings-Verbindung braucht eine HTTPS-Panel-Adresse und eine numerische Knoten-ID."
    fi
    if [ -n "$GN_TOKEN_FILE" ]; then
        [ -z "$GN_TOKEN" ] || abbruch "Choose one token source for Wings." "Wähle eine Token-Quelle für Wings."
        [ -f "$GN_TOKEN_FILE" ] && [ ! -L "$GN_TOKEN_FILE" ] \
            && [[ "$(stat -c '%u:%a' -- "$GN_TOKEN_FILE" 2>/dev/null)" =~ ^0:(400|600)$ ]] \
            || abbruch "The Wings token file must belong to root and have mode 0400 or 0600." "Die Wings-Token-Datei muss root gehören und Modus 0400 oder 0600 haben."
        GN_TOKEN="$(cat -- "$GN_TOKEN_FILE")"
    fi
    [[ "$GN_TOKEN" =~ ^[a-zA-Z0-9_]+$ ]] || abbruch "The Wings connection needs a valid token." "Für die Wings-Verbindung fehlt ein gültiger Token."
fi

if [ -n "$VM_PLATZ" ] && ! [[ "$VM_PLATZ" =~ ^[1-9][0-9]{1,4}$ ]]; then
    abbruch "--vm-size needs a number in GB, at least 10." "--vm-size braucht eine Zahl in GB, mindestens 10."
fi
[ "$NUR_VMS" -eq 0 ] || [ -z "$ZIELORDNER" ] || abbruch "--vms-only does not move the Sernuvio installation." "--vms-only verschiebt die Sernuvio-Installation nicht."
[ "$NUR_STEAM" -eq 0 ] || [ -z "$ZIELORDNER" ] || abbruch "--steam-only does not move the Sernuvio installation." "--steam-only verschiebt die Sernuvio-Installation nicht."

if [ "$NUR_SPIELE" -eq 1 ]; then
    [ "$MIT_GAMEPANEL" -eq 1 ] || [ "$MIT_GAMENODE" -eq 1 ] \
        || abbruch "--games-only needs --with-game-panel or --with-game-node." "--games-only braucht --with-game-panel oder --with-game-node."
    [ -z "$ZIELORDNER" ] || abbruch "--games-only does not move the Sernuvio installation." "--games-only verschiebt die Sernuvio-Installation nicht."
fi

# --- Vorbedingungen --------------------------------------------------------

hinweis "Sernuvio is a beta and is being tested on several systems. Back up your data first." "Sernuvio ist eine Beta, im Test auf mehreren Systemen. Sichere vorher deine Daten."
schritt "Checking the environment" "Umgebung prüfen"

[ "$(id -u)" -eq 0 ] || abbruch "Please run with sudo: sudo ./install.sh" "Bitte mit sudo starten: sudo ./install.sh"

PROJEKT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
[ -f "$PROJEKT/public/index.php" ] || abbruch "This does not look like the Sernuvio folder: $PROJEKT" "Das sieht nicht nach dem Sernuvio-Ordner aus: $PROJEKT"

# Die Teile, aus denen das Projekt besteht. Verschoben wird genau das —
# alles andere in einem gemeinsam genutzten Ordner (etwa /var/www/html) bleibt
# liegen und wird benannt.
PROJEKT_TEILE=(
    install.sh rollout.sh composer.json composer.lock AGENTS.md README.md LICENSE NOTICE
    bin config database deploy lang public resources src templates vendor storage
    .git .gitignore .gitattributes .editorconfig
)

# Das Projekt an einen eigenen Ort bringen und von dort weiterlaufen.
projekt_verschieben() {
    local ziel="$1" teil uebrig=()

    case "$ziel" in
        /*) ;;
        *) abbruch "--move-to needs an absolute path, not: $ziel" "--move-to braucht einen absoluten Pfad, nicht: $ziel" ;;
    esac

    ziel="${ziel%/}"

    if [ "$ziel" = "$PROJEKT" ]; then
        return 0
    fi

    # Kein fremder oder bereits belegter Ordner
    if [ -e "$ziel" ] && [ ! -d "$ziel" ]; then
        abbruch "$ziel is not a directory." "$ziel ist kein Verzeichnis."
    fi

    if [ -f "$ziel/public/index.php" ]; then
        fehler "There is already an installation in $ziel." "In $ziel liegt bereits eine Installation."
        hinweis "Start it from there: cd $ziel && sudo ./install.sh" "Dann von dort starten: cd $ziel && sudo ./install.sh"
        exit 1
    fi

    if [ -d "$ziel" ] && [ -n "$(ls -A "$ziel" 2>/dev/null)" ]; then
        abbruch "$ziel is not empty. Please choose an empty folder." "$ziel ist nicht leer. Bitte einen leeren Ordner angeben."
    fi

    mkdir -p "$ziel" || abbruch "Could not create $ziel." "$ziel ließ sich nicht anlegen."

    for teil in "${PROJEKT_TEILE[@]}"; do
        [ -e "$PROJEKT/$teil" ] || continue
        mv "$PROJEKT/$teil" "$ziel/" || abbruch "Moving failed: $teil" "Verschieben fehlgeschlagen: $teil"
    done

    [ -f "$ziel/public/index.php" ] || abbruch "$ziel/public/index.php is missing after the move." "Nach dem Verschieben fehlt $ziel/public/index.php."

    ok "Project moved: $PROJEKT -> $ziel" "Projekt verschoben: $PROJEKT -> $ziel"

    # Was im alten Ordner geblieben ist, gehört jemand anderem — nennen,
    # nicht anfassen.
    while IFS= read -r teil; do
        [ -n "$teil" ] && uebrig+=("$teil")
    done < <(ls -A "$PROJEKT" 2>/dev/null)

    if [ "${#uebrig[@]}" -gt 0 ]; then
        hinweis "Left in $PROJEKT (not part of Sernuvio): ${uebrig[*]}" "In $PROJEKT geblieben (nicht von Sernuvio): ${uebrig[*]}"
    fi

    # Von der neuen Stelle weiterlaufen. Die Schleifensperre verhindert, dass
    # ein zweiter Durchgang noch einmal verschiebt.
    ok "Continuing from $ziel …" "Weiter aus $ziel …"
    cd "$ziel" || abbruch "Could not change to $ziel." "Wechsel nach $ziel fehlgeschlagen."
    export SERNUVIO_VERSCHOBEN=1
    exec "$ziel/install.sh" "${URSPRUNGS_ARGUMENTE[@]}"
}

# Der Code darf nicht in einem Systemordner liegen, der schon eine andere
# Aufgabe hat. /var/www ist der verlockendste Fehler: dort landet sonst das
# Basisverzeichnis der Webseiten *innerhalb* des Projekts, die Oberfläche
# steht neben /var/www/html, und ein falsch gesetzter vHost liefert plötzlich
# den Quellcode aus. /root ist ebenso falsch, weil der Webserver nicht hinein
# darf (das prüft weiter unten noch einmal die Lesbarkeit).
PROJEKT_UNGEEIGNET=0
case "$PROJEKT" in
    / | /root | /root/* | /home | /usr | /usr/* | /etc | /etc/* | /var | /var/www | /var/lib | /var/log | /tmp | /opt)
        PROJEKT_UNGEEIGNET=1
        ;;
esac

if [ -n "$ZIELORDNER" ]; then
    projekt_verschieben "$ZIELORDNER"
elif [ "$PROJEKT_UNGEEIGNET" -eq 1 ] && [ "$NUR_SPIELE" -eq 0 ] && [ "$NUR_VMS" -eq 0 ] && [ "$NUR_STEAM" -eq 0 ]; then
    if [ -n "${SERNUVIO_VERSCHOBEN:-}" ]; then
        abbruch "The project is still in $PROJEKT after the move." "Auch nach dem Verschieben liegt das Projekt in $PROJEKT."
    fi

    fehler "The project folder must not be $PROJEKT." "Der Projektordner darf nicht $PROJEKT sein."
    hinweis "Otherwise the base directory of the websites would be inside the project, and" "Dort liegt sonst das Basisverzeichnis der Webseiten im Projekt, und"
    hinweis "a wrong virtual host would serve the source code." "ein verrutschter vHost liefert den Quellcode aus."

    if frage_ja "Move the project to /opt/sernuvio and continue from there?" "Projekt nach /opt/sernuvio verschieben und von dort weitermachen?"; then
        projekt_verschieben "/opt/sernuvio"
    else
        hinweis "Then move it by hand, and only the parts that belong to Sernuvio:" "Dann von Hand, und nur die Teile von Sernuvio:"
        printf '      sudo mkdir -p /opt/sernuvio\n'
        printf '      cd %s && sudo mv install.sh composer.json AGENTS.md README.md \\\n' "$PROJEKT"
        printf '        bin config database deploy lang public resources src templates /opt/sernuvio/\n'
        printf '      cd /opt/sernuvio && sudo ./install.sh\n'
        exit 1
    fi
fi

ok "Project: $PROJEKT" "Projekt: $PROJEKT"

if [ -r /etc/os-release ]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    ok "System: ${PRETTY_NAME:-unknown}" "System: ${PRETTY_NAME:-unbekannt}"
fi

if command -v apt-get >/dev/null 2>&1; then
    PM="apt"
elif command -v dnf >/dev/null 2>&1; then
    PM="dnf"
elif command -v yum >/dev/null 2>&1; then
    PM="yum"
else
    PM=""
    hinweis "No known package manager found. You have to install the packages yourself." "Keine bekannte Paketverwaltung gefunden — Pakete musst du selbst installieren."
    OHNE_PAKETE=1
fi
[ -n "$PM" ] && ok "Package manager: $PM" "Paketverwaltung: $PM"

# Pakete installieren, ohne dass ein unbekannter Name alles verhindert.
pakete_installieren() {
    local misslungen=() p

    FEHLGESCHLAGENE_PAKETE=()

    if [ "$PM" = "apt" ]; then
        DEBIAN_FRONTEND=noninteractive apt-get update -qq || true

        if DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$@"; then
            return 0
        fi

        hinweis "Installing them together failed. Trying one by one so that the rest still gets installed." "Zusammen ging es nicht — jetzt einzeln, damit der Rest trotzdem kommt."

        for p in "$@"; do
            DEBIAN_FRONTEND=noninteractive apt-get install -y -qq "$p" >/dev/null 2>&1 \
                || misslungen+=("$p")
        done
    else
        if "$PM" install -y -q "$@"; then
            return 0
        fi

        hinweis "Installing them together failed. Trying one by one so that the rest still gets installed." "Zusammen ging es nicht — jetzt einzeln, damit der Rest trotzdem kommt."

        for p in "$@"; do
            "$PM" install -y -q "$p" >/dev/null 2>&1 || misslungen+=("$p")
        done
    fi

    if [ "${#misslungen[@]}" -gt 0 ]; then
        FEHLGESCHLAGENE_PAKETE=("${misslungen[@]}")
        return 1
    fi

    return 0
}

# shellcheck source=deploy/database-local.sh
. "$PROJEKT/deploy/database-local.sh"

spiele_installieren() {
    if [ "$MIT_GAMEPANEL" -eq 1 ] || { [ "$MIT_GAMENODE" -eq 1 ] && [ -n "$GN_HOST" ]; }; then
        # shellcheck source=deploy/game-panel.sh
        . "$PROJEKT/deploy/game-panel.sh"
    fi
    # Schon hier: gp_installieren holt das Zertifikat des Spielhosts gleich mit
    if [ "$MIT_GAMENODE" -eq 1 ]; then
        # shellcheck source=deploy/game-node.sh
        . "$PROJEKT/deploy/game-node.sh"
    fi
    if [ "$MIT_GAMEPANEL" -eq 1 ]; then
        gp_installieren
    fi
    if [ "$MIT_GAMECONNECT" -eq 1 ]; then
        # shellcheck source=deploy/game-connect.sh
        . "$PROJEKT/deploy/game-connect.sh"
        gc_verbinden
    fi
    if [ "$MIT_GAMENODE" -eq 1 ]; then
        gn_installieren
    fi
}

vms_einrichten() {
    schritt "Virtual machines" "Virtuelle Maschinen"
    if /usr/local/sbin/sernuvio-vm --setup ${VM_PLATZ:+"--size=$VM_PLATZ"}; then
        ok "Virtual machines are ready." "Virtuelle Maschinen sind bereit."
    else
        fehler "Virtual machines could not be set up, the reason is shown above. Once it is fixed, start the setup again in the panel or with: sudo sernuvio-vm --setup" "Virtuelle Maschinen ließen sich nicht einrichten, der Grund steht darüber. Ist er behoben, die Einrichtung im Panel noch einmal starten oder hier: sudo sernuvio-vm --setup"
        return 1
    fi
}

if [ "$NUR_VMS" -eq 1 ]; then
    [ -f /etc/sernuvio/installed ] || abbruch "Set up Sernuvio first: sudo ./install.sh" "Zuerst Sernuvio einrichten: sudo ./install.sh"
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-vm" /usr/local/sbin/sernuvio-vm
    vms_einrichten || exit 1
    exit 0
fi

steam_einrichten() {
    schritt "Steam game servers" "Steam-Spieleserver"
    if /usr/local/sbin/sernuvio-steam --setup; then
        ok "SteamCMD is ready." "SteamCMD ist bereit."
    else
        fehler "SteamCMD could not be set up. Try again with: sudo sernuvio-steam --setup" "SteamCMD ließ sich nicht einrichten. Noch einmal versuchen: sudo sernuvio-steam --setup"
        return 1
    fi
}

if [ "$NUR_STEAM" -eq 1 ]; then
    [ -f /etc/sernuvio/installed ] || abbruch "Set up Sernuvio first: sudo ./install.sh" "Zuerst Sernuvio einrichten: sudo ./install.sh"
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-steam" /usr/local/sbin/sernuvio-steam
    steam_einrichten || exit 1
    exit 0
fi

if [ "$NUR_SPIELE" -eq 1 ]; then
    [ "$PM" = apt ] || abbruch "Game servers need Debian or Ubuntu here." "Spieleserver brauchen hier Debian oder Ubuntu."
    if [ "$MIT_GAMEPANEL" -eq 1 ] || [ -n "$GN_HOST" ]; then
        marke=/etc/sernuvio/installed
        [ -f "$marke" ] && [ "$(stat -c '%u' "$marke")" = 0 ] \
            || abbruch "For HTTPS, the game server setup needs a configured Sernuvio web server." "Für HTTPS braucht die Spieleserver-Installation einen eingerichteten Sernuvio-Webserver."
        WEBSERVER="$(sed -nE 's/^Webserver: (apache|nginx), Benutzer: .*$/\1/p' "$marke")"
        WEBUSER="$(sed -nE 's/^Webserver: (apache|nginx), Benutzer: ([a-z_][a-z0-9_-]*)$/\2/p' "$marke")"
        [ -n "$WEBSERVER" ] && [ -n "$WEBUSER" ] || abbruch "The installation marker does not name a web server." "Die Installationsmarke enthält keinen Webserver."
        WEBGRUPPE="$(id -gn "$WEBUSER")"
        # Alte Marken ohne „Oberflaeche“: Dort läuft sie unter dem Webserver-Benutzer
        PANELUSER="$(sed -nE 's/^Oberflaeche: ([a-z_][a-z0-9_-]*):.*$/\1/p' "$marke")"
        PANELUSER="${PANELUSER:-$WEBUSER}"
        PHPBIN="$(command -v php)" || abbruch "PHP is missing." "PHP fehlt."
    fi
    spiele_installieren
    exit 0
fi

# --- Einrichtung im Browser ------------------------------------------------

if [ "$WEB" -eq 1 ]; then
    # shellcheck source=deploy/web-setup.sh
    . "$PROJEKT/deploy/web-setup.sh"
    ws_starten
    exit 0
fi

# Vollständiger Name des Servers: Postfix, MX-Vorlagen und Zertifikate richten sich danach
if [ -n "$SERVERNAME_NEU" ] && [ "$(hostname -f 2>/dev/null || true)" != "$SERVERNAME_NEU" ]; then
    if hostnamectl set-hostname "$SERVERNAME_NEU" 2>/dev/null || hostname "$SERVERNAME_NEU" 2>/dev/null; then
        [ -f /etc/hostname ] && printf '%s\n' "$SERVERNAME_NEU" > /etc/hostname
        if ! grep -qE "^[0-9a-f.:]+[[:space:]].*(^|[[:space:]])$SERVERNAME_NEU([[:space:]]|\$)" /etc/hosts; then
            printf '127.0.1.1 %s %s\n' "$SERVERNAME_NEU" "${SERVERNAME_NEU%%.*}" >> /etc/hosts
        fi
        # cloud-init setzte ihn sonst beim nächsten Start zurück
        [ -d /etc/cloud/cloud.cfg.d ] && printf 'preserve_hostname: true\n' > /etc/cloud/cloud.cfg.d/99-sernuvio.cfg
        ok "Server name: $SERVERNAME_NEU" "Name des Servers: $SERVERNAME_NEU"
    else
        hinweis "Could not set the name $SERVERNAME_NEU." "Der Name $SERVERNAME_NEU ließ sich nicht setzen."
    fi
fi

# PHP-Profil für die Helfer: Debian-Layout oder Remi
if [ "$PM" = "apt" ]; then PHP_PROFIL="debian"; else PHP_PROFIL="rhel"; fi

# Webserver-Benutzer erkennen
if [ -z "$WEBUSER" ]; then
    for kandidat in www-data apache nginx http; do
        if id -u "$kandidat" >/dev/null 2>&1; then WEBUSER="$kandidat"; break; fi
    done
fi
[ -n "$WEBUSER" ] || abbruch "No web server user found. Please name it with --web-user=…" "Kein Webserver-Benutzer gefunden. Bitte mit --web-user=… angeben."
WEBGRUPPE="$(id -gn "$WEBUSER")"
ok "Web server user: $WEBUSER:$WEBGRUPPE" "Webserver-Benutzer: $WEBUSER:$WEBGRUPPE"

# Eigener Benutzer für die Oberfläche
#
# Bis Version 0.12 lief die Oberfläche unter demselben Benutzer wie die
# Webseiten. Damit kam der Code jeder gehosteten Webseite an den Schlüssel,
# an die Datenbank mit allen Hashes und verschlüsselten Zugängen und an den
# Ablageordner, aus dem der privilegierte Helfer die Webserver-Konfiguration
# übernimmt. Eine einzige verwundbare Webseite genügte.
#
# Jetzt bekommt die Oberfläche einen eigenen Benutzer und einen eigenen
# PHP-FPM-Pool. Die Webseiten bleiben, wo sie sind. Damit beide Seiten
# dieselben Dateien bearbeiten können, ist der Panel-Benutzer Mitglied in der
# Gruppe des Webservers — diese Richtung und nur diese.
if [ "$OHNE_TRENNUNG" -eq 1 ]; then
    PANELUSER="$WEBUSER"
    PANELGRUPPE="$WEBGRUPPE"
    hinweis "The panel runs as the web server user (--keep-web-user)." "Oberfläche läuft unter dem Webserver-Benutzer (--keep-web-user)."
    hinweis "This lets the code of a hosted website read the secret and the database." "Der Code einer gehosteten Webseite kann damit den Schlüssel und die Datenbank lesen."
else
    PANELUSER="${PANELUSER:-sernuvio}"

    if ! printf '%s' "$PANELUSER" | grep -qE '^[a-z_][a-z0-9_-]{0,30}$'; then
        abbruch "--panel-user: invalid user name: $PANELUSER" "--panel-user: ungültiger Benutzername: $PANELUSER"
    fi

    if [ "$PANELUSER" = "$WEBUSER" ]; then
        abbruch "--panel-user must not be the web server user. For the old layout use --keep-web-user." "--panel-user darf nicht der Webserver-Benutzer sein. Für den alten Aufbau: --keep-web-user."
    fi

    if ! id -u "$PANELUSER" >/dev/null 2>&1; then
        NOLOGIN="/usr/sbin/nologin"
        [ -x "$NOLOGIN" ] || NOLOGIN="/sbin/nologin"
        [ -x "$NOLOGIN" ] || NOLOGIN="/bin/false"

        if useradd -r -M -d "$PROJEKT" -s "$NOLOGIN" "$PANELUSER" 2>/dev/null; then
            ok "User created: $PANELUSER (without login)" "Benutzer angelegt: $PANELUSER (ohne Anmeldung)"
        else
            abbruch "Could not create the user $PANELUSER. Choose another one with --panel-user=…" "Benutzer $PANELUSER ließ sich nicht anlegen. Mit --panel-user=… einen anderen wählen."
        fi
    fi

    PANELGRUPPE="$(id -gn "$PANELUSER")"

    if id -nG "$PANELUSER" | tr ' ' '\n' | grep -qx "$WEBGRUPPE"; then
        ok "Panel: $PANELUSER:$PANELGRUPPE (in the group $WEBGRUPPE)" "Oberfläche: $PANELUSER:$PANELGRUPPE (in der Gruppe $WEBGRUPPE)"
    elif usermod -aG "$WEBGRUPPE" "$PANELUSER"; then
        ok "Panel: $PANELUSER:$PANELGRUPPE (added to the group $WEBGRUPPE)" "Oberfläche: $PANELUSER:$PANELGRUPPE (zur Gruppe $WEBGRUPPE hinzugefügt)"
    else
        abbruch "Could not add $PANELUSER to the group $WEBGRUPPE." "$PANELUSER ließ sich nicht in die Gruppe $WEBGRUPPE aufnehmen."
    fi
fi

# Beide Betriebsarten brauchen einen eindeutigen Namen für die sudo-Regel.
[[ "$PANELUSER" =~ ^[a-z_][a-z0-9_-]{0,30}$ ]] || abbruch "Invalid panel user: $PANELUSER" "Ungültiger Panel-Benutzer: $PANELUSER"

# Webserver bestimmen
if [ -z "$WEBSERVER" ] && [ -r /etc/sernuvio/installed ]; then
    WEBSERVER="$(sed -nE 's/^Webserver: (apache|nginx),.*$/\1/p' /etc/sernuvio/installed | head -n 1)"
fi
if [ -z "$WEBSERVER" ]; then
    if systemctl is-active --quiet apache2.service 2>/dev/null \
        || systemctl is-active --quiet httpd.service 2>/dev/null; then
        WEBSERVER="apache"
    elif command -v nginx >/dev/null 2>&1; then WEBSERVER="nginx"
    elif command -v apache2 >/dev/null 2>&1 || command -v httpd >/dev/null 2>&1; then WEBSERVER="apache"
    else WEBSERVER="nginx"; fi
fi
case "$WEBSERVER" in nginx|apache) ok "Web server: $WEBSERVER" "Webserver: $WEBSERVER" ;;
    *) abbruch "--webserver must be nginx or apache." "--webserver muss nginx oder apache sein." ;; esac

# Beides installiert? Dann hängt die Erkennung davon ab, was gerade läuft —
# und beim nächsten Lauf kann sie anders ausfallen. Zwei Webserver streiten
# sich außerdem um Port 80. Also sagen, was gilt, statt es zu raten.
if command -v nginx >/dev/null 2>&1 \
    && { command -v apache2 >/dev/null 2>&1 || command -v httpd >/dev/null 2>&1; }; then
    hinweis "Both nginx and Apache are installed. Setting up for: $WEBSERVER" "Es sind nginx und Apache installiert. Eingerichtet wird für: $WEBSERVER"
    hinweis "The other one should be switched off, otherwise both fight for port 80:" "Der andere sollte abgeschaltet sein, sonst streiten sie um Port 80:"

    if [ "$WEBSERVER" = "nginx" ]; then
        hinweis "  sudo systemctl disable --now apache2"
    else
        hinweis "  sudo systemctl disable --now nginx"
    fi

    hinweis "Choose explicitly with --webserver=nginx or --webserver=apache" "Ausdrücklich wählen mit: --webserver=nginx oder --webserver=apache"
fi

# Kommt der Webserver-Benutzer überhaupt an den Ordner? Liegt das Projekt etwa
# unter /root oder in einem Heimverzeichnis mit 0700, kann er es nicht lesen —
# und zwar unabhängig davon, wem die Dateien darin gehören.
if [ "$PANELUSER" != "$WEBUSER" ] && ! sudo -u "$PANELUSER" test -r "$PROJEKT/public/index.php" 2>/dev/null; then
    fehler "$PANELUSER cannot read $PROJEKT. The folder has to be readable for this user." "$PANELUSER kann $PROJEKT nicht lesen. Der Ordner muss für ihn lesbar sein."
fi

if ! sudo -u "$WEBUSER" test -r "$PROJEKT/public/index.php" 2>/dev/null; then
    fehler "The user $WEBUSER cannot read $PROJEKT." "Der Benutzer $WEBUSER kann $PROJEKT nicht lesen."
    fehler "Usually a parent folder has permissions that are too strict (such as /root)." "Meist liegt das an einem Elternordner mit zu engen Rechten (etwa /root)."
    fehler "Common places are /opt/sernuvio or /var/www/sernuvio:" "Üblich ist /opt/sernuvio oder /var/www/sernuvio:"
    printf '      sudo mv %s /opt/sernuvio && cd /opt/sernuvio && sudo ./install.sh
' "$PROJEKT" >&2
    exit 1
fi
ok "$WEBUSER can read the project folder." "$WEBUSER kann den Projektordner lesen."

PHPBIN="$(command -v php || true)"
if [ -n "$PHPBIN" ]; then
    PHPVER="$("$PHPBIN" -r 'echo PHP_VERSION;' 2>/dev/null || echo 0)"
    if "$PHPBIN" -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);'; then
        ok "PHP: $PHPVER ($PHPBIN)"
    else
        hinweis "PHP $PHPVER is too old, 8.2 or newer is required." "PHP $PHPVER ist zu alt, gebraucht wird 8.2 oder neuer."
    fi
else
    hinweis "PHP is not installed yet." "PHP ist noch nicht installiert."
fi

# --- Pakete ----------------------------------------------------------------

schritt "Checking packages" "Pakete prüfen"

FEHLENDE_PAKETE=()

# Frisch installierte Dienste laufen nicht von selbst. In Containern ohne
# systemd geht das ins Leere — dann bleibt es bei einem Hinweis.
dienste_starten() {
    command -v systemctl >/dev/null 2>&1 || return 0

    # || true: Für einen Dienst, den es nicht gibt (crond auf Debian), meldet systemctl
    # einen Fehler, und mit pipefail endete hier die ganze Einrichtung.
    local einheit muster
    for muster in 'php*-fpm.service' 'cron.service' 'crond.service'; do
        einheit="$(systemctl list-unit-files --no-legend "$muster" 2>/dev/null | awk '{print $1}' | head -1 || true)"
        [ -n "$einheit" ] || continue

        if systemctl is-active --quiet "$einheit" 2>/dev/null; then
            ok "$einheit is running." "$einheit läuft."
        elif systemctl enable --now "$einheit" >/dev/null 2>&1; then
            ok "$einheit started." "$einheit gestartet."
        else
            hinweis "Could not start $einheit. Please check it by hand." "$einheit ließ sich nicht starten — bitte von Hand nachsehen."
        fi
    done
}

# PHP-FPM gilt als vorhanden, wenn es das Programm gibt oder ein Socket da ist. Nach dem Entfernen
# des Pakets bleiben Verweise ins Leere zurück; die zählen nicht.
fpm_vorhanden() {
    command -v php-fpm >/dev/null 2>&1 && return 0

    local f
    for f in /usr/sbin/php-fpm* /usr/sbin/php*-fpm; do
        [ -x "$f" ] && return 0
    done
    for f in /run/php/php*-fpm.sock /run/php-fpm/*.sock; do
        [ -S "$f" ] && return 0
    done
    return 1
}

paket_fehlt() {
    # $1 Prüfbefehl, $2 Paketname apt, $3 Paketname dnf, $4 Beschreibung
    if eval "$1" >/dev/null 2>&1; then
        return
    fi

    local paket
    if [ "$PM" = "apt" ]; then paket="$2"; else paket="$3"; fi
    [ -n "$paket" ] || return

    FEHLENDE_PAKETE+=("$paket")
    hinweis "$4 is missing (package: $paket)" "$4 fehlt (Paket: $paket)"
}

# --- Paketnamen, die es wirklich gibt ---------------------------------------
#
# Die Namen der PHP-Erweiterungen unterscheiden sich je Distribution und je
# Version: Debian 13 kennt php8.4-mbstring, aber kein php-sodium — dort steckt
# sodium in php8.4-common. Ein geratener Name ist nicht nur unnötig, er ist
# gefährlich: apt installiert bei einem einzigen unbekannten Namen die ganze
# Liste nicht. Genau daran scheiterte vorher die komplette Einrichtung, weil
# ein Name nicht passte — und PHP, FPM und MariaDB fehlten gleich mit.
#
# Deshalb wird jeder Name vorher gegen die Paketverwaltung geprüft.

OFFENE_ERWEITERUNGEN=()
FEHLGESCHLAGENE_PAKETE=()

# Die PHP-Version, auf die diese Distribution zeigt. Vorhandenes PHP zählt,
# sonst die Abhängigkeit von php-cli (bei Debian 13 ist das 8.4).
php_zielversion() {
    local v=""

    if command -v php >/dev/null 2>&1; then
        v="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;' 2>/dev/null || true)"
    fi

    if [ -z "$v" ] && [ "$PM" = "apt" ]; then
        v="$(apt-cache depends php-cli 2>/dev/null \
            | sed -nE 's/.*php([0-9]+\.[0-9]+)-cli.*/\1/p' | head -1)"
    fi

    printf '%s' "$v"
}

# Kennt die Paketverwaltung diesen Namen als installierbares Paket?
paket_bekannt() {
    [ -n "$1" ] || return 1

    case "$PM" in
        apt)
            # Ein virtuelles Paket hat "Candidate: (none)" und lässt sich
            # nicht installieren — das gilt hier als unbekannt.
            # Erst lesen, dann suchen: „grep -q“ beendet apt-cache mitten im Schreiben, und mit pipefail hieße das „unbekannt“
            local stand
            stand="$(apt-cache policy "$1" 2>/dev/null)" || return 1
            grep -qE '^ +Candidate: [^( ]' <<<"$stand"
            ;;
        dnf|yum)
            "$PM" info -q -- "$1" >/dev/null 2>&1
            ;;
        *)
            return 1
            ;;
    esac
}

# Den ersten Namen zurückgeben, den es wirklich gibt.
paket_waehlen() {
    local name
    for name in "$@"; do
        if paket_bekannt "$name"; then
            printf '%s' "$name"
            return 0
        fi
    done

    return 1
}

# Eine PHP-Erweiterung einsortieren.
# $1 Namensteil des Pakets, $2 Beschreibung, $3 Prüfbefehl
erweiterung_fehlt() {
    local teil="$1" beschreibung="$2" pruefung="$3" paket=""

    if eval "$pruefung" >/dev/null 2>&1; then
        return
    fi

    if [ "$PM" = "apt" ]; then
        paket="$(paket_waehlen "php${PHPVER}-${teil}" "php-${teil}" || true)"
    else
        paket="$(paket_waehlen "php-${teil}" "php${PHPVER}-${teil}" || true)"
    fi

    if [ -z "$paket" ]; then
        # Kein eigenes Paket. Oft ist die Erweiterung schon in php-common
        # enthalten — das zeigt sich erst, wenn PHP installiert ist. Also
        # vormerken und danach noch einmal nachsehen.
        OFFENE_ERWEITERUNGEN+=("$teil")
        return
    fi

    FEHLENDE_PAKETE+=("$paket")
    hinweis "$beschreibung is missing (package: $paket)" "$beschreibung fehlt (Paket: $paket)"
}

PHPVER="$(php_zielversion)"
[ -n "$PHPVER" ] && ok "PHP version of the distribution: $PHPVER" "PHP-Version der Distribution: $PHPVER"

PHPPAKET="$(paket_waehlen "php${PHPVER}-cli" "php-cli" || true)"
[ -n "$PHPPAKET" ] || PHPPAKET="php-cli"

paket_fehlt "command -v php" "$PHPPAKET" "$PHPPAKET" "$(txt "PHP on the command line" "PHP auf der Kommandozeile")"

FPMPAKET="$(paket_waehlen "php${PHPVER}-fpm" "php-fpm" || true)"
[ -n "$FPMPAKET" ] || FPMPAKET="php-fpm"

erweiterung_fehlt "sqlite3"  "$(txt "PHP extension pdo_sqlite" "PHP-Erweiterung pdo_sqlite")" "php -m | grep -qi '^sqlite3$\|^pdo_sqlite$'"
erweiterung_fehlt "sodium"   "$(txt "PHP extension sodium" "PHP-Erweiterung sodium")"     "php -m | grep -qi '^sodium$'"
erweiterung_fehlt "mbstring" "$(txt "PHP extension mbstring" "PHP-Erweiterung mbstring")"   "php -m | grep -qi '^mbstring$'"
erweiterung_fehlt "curl"     "$(txt "PHP extension curl" "PHP-Erweiterung curl")"       "php -m | grep -qi '^curl$'"
erweiterung_fehlt "gd"       "$(txt "PHP extension gd" "PHP-Erweiterung gd")"         "php -m | grep -qi '^gd$'"
erweiterung_fehlt "zip"      "$(txt "PHP extension zip (CMS archives)" "PHP-Erweiterung zip (CMS-Archive)")" "php -r 'exit(class_exists(\"ZipArchive\") ? 0 : 1);'"
erweiterung_fehlt "xml"      "$(txt "PHP extensions xml, DOM and SimpleXML (Drupal)" "PHP-Erweiterungen xml, DOM und SimpleXML (Drupal)")" \
    "php -r 'exit(extension_loaded(\"dom\") && extension_loaded(\"simplexml\") ? 0 : 1);'"

if [ "$WEBSERVER" = "nginx" ]; then
    paket_fehlt "command -v nginx" "nginx" "nginx" "nginx"
    paket_fehlt "fpm_vorhanden" "$FPMPAKET" "$FPMPAKET" "PHP-FPM"
else
    paket_fehlt "command -v apache2 || command -v httpd" "apache2" "httpd" "Apache"
    paket_fehlt "fpm_vorhanden" "$FPMPAKET" "$FPMPAKET" "PHP-FPM"
fi

if [ "$OHNE_MYSQL" -eq 0 ]; then
    erweiterung_fehlt "mysql" "$(txt "PHP extension pdo_mysql" "PHP-Erweiterung pdo_mysql")" \
        "php -r 'exit(extension_loaded(\"pdo_mysql\") ? 0 : 1);'"
    paket_fehlt "command -v mysqldump || command -v mariadb-dump" \
                "mariadb-client" "mariadb" "$(txt "mysqldump (database backups)" "mysqldump (Sicherungen der Datenbanken)")"
    # Mit einem Zugang aus der Web-Einrichtung steht der Datenbankserver schon woanders
    if [ "$OHNE_PAKETE" -eq 0 ] && [ -z "$MYSQL_VORGABE_USER" ] && ! db_vorhanden; then
        if [ "$JA" -eq 1 ] || { [ -t 0 ] && frage_ja "Install a local MariaDB server?" "Lokalen MariaDB-Server installieren?"; }; then
            paket_fehlt "db_vorhanden" "mariadb-server" "mariadb-server" "MariaDB"
        fi
    fi
fi
paket_fehlt "command -v certbot"  "certbot"         "certbot"         "certbot"
paket_fehlt "command -v git"      "git"             "git"             "git"
paket_fehlt "command -v ssh-keygen" "openssh-client" "openssh-clients" "$(txt "ssh-keygen (deploy keys)" "ssh-keygen (Deploy-Keys)")"
paket_fehlt "command -v chromium || command -v chromium-browser || command -v google-chrome" \
            "chromium" "chromium" "$(txt "Browser for preview images" "Browser für Vorschaubilder")"
paket_fehlt "command -v tar"      "tar"             "tar"             "$(txt "tar (backups)" "tar (Sicherungen)")"
paket_fehlt "command -v crontab"  "cron"            "cronie"          "cron"
paket_fehlt "command -v sudo"     "sudo"            "sudo"            "sudo"
paket_fehlt "command -v openssl"  "openssl"         "openssl"         "openssl"

if [ "$PM" = "apt" ] && [ "$PANELUSER" != "$WEBUSER" ] && [ "$PANELUSER" != "root" ]; then
    paket_fehlt "command -v setfacl" "acl" "acl" "$(txt "File permissions for website isolation" "Dateirechte für Webseiten-Isolation")"
    paket_fehlt "test -x /usr/sbin/sshd" "openssh-server" "openssh-server" "$(txt "SFTP for websites" "SFTP für Webseiten")"
fi

if [ "${#FEHLENDE_PAKETE[@]}" -eq 0 ]; then
    ok "Everything is there." "Alles da."
elif [ "$OHNE_PAKETE" -eq 1 ]; then
    hinweis "Not installed (--no-packages). By hand: ${FEHLENDE_PAKETE[*]}" "Nicht installiert (--no-packages). Von Hand: ${FEHLENDE_PAKETE[*]}"
else
    printf '\n    %s %d\n      %s\n\n' "$(txt "Missing packages:" "Fehlende Pakete:")" "${#FEHLENDE_PAKETE[@]}" "${FEHLENDE_PAKETE[*]}"

    if frage_ja "Install them now with $PM?" "Jetzt mit $PM installieren?"; then
        frei="$(platz_frei || true)"
        if [ "${frei:-99999}" -lt 2000 ]; then
            platz_hinweis
            abbruch "Not enough space: only $frei MB free under /var/lib. At least 2000 MB are needed, 15 GB are recommended." "Zu wenig Platz: nur noch $frei MB frei unter /var/lib, gebraucht werden mindestens 2000 MB, empfohlen 15 GB."
        fi
        if pakete_installieren "${FEHLENDE_PAKETE[@]}"; then
            ok "Packages installed." "Pakete installiert."
        else
            fehler "Not installed: ${FEHLGESCHLAGENE_PAKETE[*]}" "Nicht installiert: ${FEHLGESCHLAGENE_PAKETE[*]}"
            frei="$(platz_frei || true)"
            if [ "${frei:-99999}" -lt 500 ]; then
                platz_hinweis
                abbruch "The disk is full: only $frei MB left under /var/lib." "Die Platte ist voll: nur noch $frei MB frei unter /var/lib."
            fi
            hinweis "Everything else went through. If something important is missing, the package" "Alles andere ist durchgelaufen. Fehlt etwas Wichtiges, stimmt vermutlich"
            hinweis "probably has a different name on this distribution: apt-cache search <keyword>" "der Paketname auf dieser Distribution nicht: apt-cache search <stichwort>"
        fi

        PHPBIN="$(command -v php || true)"
        dienste_starten
        # shellcheck source=deploy/nginx-single.sh
        . "$PROJEKT/deploy/nginx-single.sh"
        nginx_einer || hinweis "nginx is running twice and could not be restarted: sudo systemctl restart nginx" "nginx läuft doppelt und ließ sich nicht neu starten: sudo systemctl restart nginx"
    else
        hinweis "Skipped. Without them, parts of Sernuvio stay switched off." "Übersprungen. Ohne sie bleiben Teile von Sernuvio abgeschaltet."
    fi
fi

# Erweiterungen, für die es kein eigenes Paket gab: jetzt mit installiertem
# PHP nachsehen. Bei Debian steckt sodium zum Beispiel in php<version>-common
# und war damit nie ein eigenes Paket.
if [ "${#OFFENE_ERWEITERUNGEN[@]}" -gt 0 ]; then
    [ -n "$PHPBIN" ] || PHPBIN="$(command -v php || true)"

    for teil in "${OFFENE_ERWEITERUNGEN[@]}"; do
        name="$teil"
        [ "$teil" = "sqlite3" ] && name="pdo_sqlite"
        [ "$teil" = "mysql" ] && name="pdo_mysql"

        if [ -n "$PHPBIN" ] && "$PHPBIN" -r "exit(extension_loaded('$name') ? 0 : 1);" 2>/dev/null; then
            ok "The PHP extension $name is included (no package of its own needed)." "PHP-Erweiterung $name ist dabei (kein eigenes Paket nötig)."
        else
            fehler "The PHP extension $name is missing, and $PM has no matching package." "PHP-Erweiterung $name fehlt, und $PM kennt kein passendes Paket."
            hinweis "Search with: $PM search php | grep -i $teil" "Suchen mit: $PM search php | grep -i $teil"
        fi
    done
fi

[ -n "$PHPBIN" ] || abbruch "This cannot continue without PHP." "Ohne PHP geht es nicht weiter."

# --- Schlüssel und Konfiguration unter /etc/sernuvio ------------------------

schritt "Secret and configuration" "Schlüssel und Konfiguration"

install -d -o root -g root -m 0755 /etc/sernuvio
printf '%s\n' "$SV_LANG" > /etc/sernuvio/language   # für Helfer, Updates und den nächsten Lauf
chmod 0644 /etc/sernuvio/language

if [ -s /etc/sernuvio/secret ]; then
    ok "The secret already exists and stays unchanged." "Schlüssel liegt schon vor — bleibt unverändert."
else
    umask 077
    "$PHPBIN" -r 'echo base64_encode(random_bytes(36)), "\n";' > /etc/sernuvio/secret
    chown "root:$PANELGRUPPE" /etc/sernuvio/secret
    chmod 0640 /etc/sernuvio/secret
    umask 022
    ok "Secret created: /etc/sernuvio/secret (readable only for root and $WEBGRUPPE)" "Schlüssel erzeugt: /etc/sernuvio/secret (nur root und $WEBGRUPPE dürfen lesen)"
fi

# Die drei Helfer-Konfigurationen aus den Beispielen, mit echten Pfaden
cert_conf_nachziehen() {
    # Bis 28.11.2026 kommentierte konf_anlegen bei Apache die Zeile reload_command
    # in cert.conf aus, ohne einen Ersatz zu setzen (anders als apply.conf hatte
    # die Vorlage keine Apache-Zeile). Der Zertifikatshelfer brach dann bei jedem
    # Aufruf ab: "Eintrag fehlt in /etc/sernuvio/cert.conf: reload_command".
    # Nur diese eine Zeile wird ergänzt, und nur, wenn sie fehlt.
    local datei=/etc/sernuvio/cert.conf befehl
    [ -f "$datei" ] || return 0
    grep -qE '^[[:space:]]*reload_command[[:space:]]*=[[:space:]]*[^[:space:]]' "$datei" && return 0

    if [ "$WEBSERVER" = "apache" ]; then
        befehl="/bin/systemctl reload apache2"
        [ -x /usr/sbin/httpd ] && [ ! -x /usr/sbin/apache2 ] && befehl="/bin/systemctl reload httpd"
    else
        befehl="/bin/systemctl reload nginx"
    fi
    cp -p "$datei" "$datei.vor-reload" 2>/dev/null || true
    printf '\n; Ergänzt von install.sh: fehlte\nreload_command = %s\n' "$befehl" >> "$datei"
    ok "cert.conf: added reload_command ($befehl, backup: cert.conf.vor-reload)" "cert.conf: reload_command ergänzt ($befehl, Sicherung: cert.conf.vor-reload)"
}

update_conf_nachziehen() {
    # /etc/sernuvio/update.conf zeigt auf den Auftragsordner der Oberfläche.
    # konf_anlegen lässt eine bestehende Datei absichtlich unangetastet —
    # sonst gingen eigene Einstellungen bei jedem Lauf verloren. Nach einem
    # Umzug des Projekts steht damit aber der alte Pfad drin, der Helfer sucht
    # im Nichts und meldet "jobs_dir fehlt" mit einem Pfad, den im Panel
    # niemand kennt. Diese eine Zeile wird deshalb nachgezogen, und nur sie.
    local datei=/etc/sernuvio/update.conf
    local soll="$PROJEKT/storage/update-jobs"
    [ -f "$datei" ] || return 0

    local ist
    ist=$(sed -n 's#^[[:space:]]*jobs_dir[[:space:]]*=[[:space:]]*\(.*[^[:space:]]\)[[:space:]]*$#\1#p' "$datei" | head -1)
    ist=${ist%/}

    [ -z "$ist" ] && return 0
    [ "$ist" = "$soll" ] && return 0

    cp -p "$datei" "$datei.vor-umzug" 2>/dev/null || true
    sed -i "s#^[[:space:]]*jobs_dir[[:space:]]*=.*#jobs_dir = $soll#" "$datei"

    if grep -q "^jobs_dir = $soll\$" "$datei"; then
        ok "update.conf: job folder set to $soll (was $ist, backup: update.conf.vor-umzug)" "update.conf: Auftragsordner auf $soll gesetzt (war $ist, Sicherung: update.conf.vor-umzug)"
    else
        hinweis "update.conf: please set jobs_dir to $soll by hand (currently $ist)." "update.conf: jobs_dir bitte von Hand auf $soll setzen (steht auf $ist)."
    fi
}

konf_anlegen() {
    # $1 Beispieldatei, $2 Ziel
    if [ -f "$2" ]; then
        ok "$(basename "$2") already exists and stays unchanged." "$(basename "$2") besteht bereits — bleibt unverändert."
        return
    fi

    sed -e "s#/opt/sernuvio#$PROJEKT#g" \
        -e "s#^document_root_base = .*#document_root_base = $VHOST_ROOT#" \
        -e "s#^log_bases = .*#log_bases = /var/log $VHOST_ROOT#" \
        -e "s#^webroot_base = .*#webroot_base = $VHOST_ROOT#" \
        -e "s#^document_root_owner = .*#document_root_owner = $WEBUSER#" \
        -e "s#^document_root_group = .*#document_root_group = $WEBGRUPPE#" \
        -e "s#^profile = .*#profile = $PHP_PROFIL#" \
        "$1" > "$2"

    if [ "$WEBSERVER" = "apache" ]; then
        sed -i -e 's#^webserver    = nginx#; &#' \
               -e 's#^dump_command = /usr/sbin/nginx -T#; &#' \
               -e 's#^; webserver    = apache#webserver    = apache#' \
               -e 's#^; dump_command = /usr/sbin/apachectl -S#dump_command = /usr/sbin/apachectl -S#' \
               -e 's#^target_dir     = /etc/nginx/sites-enabled#; &#' \
               -e 's#^test_command   = /usr/sbin/nginx -t#; &#' \
               -e 's#^reload_command = /bin/systemctl reload nginx#; &#' \
               -e 's#^; target_dir     = /etc/apache2/sites-enabled#target_dir     = /etc/apache2/sites-enabled#' \
               -e 's#^; test_command   = /usr/sbin/apachectl configtest#test_command   = /usr/sbin/apachectl configtest#' \
               -e 's#^; reload_command = /bin/systemctl reload apache2#reload_command = /bin/systemctl reload apache2#' \
               -e 's#^reload_command = /bin/systemctl reload nginx#reload_command = /bin/systemctl reload apache2#' \
               "$2"
    fi

    chown root:root "$2"
    chmod 0644 "$2"
    ok "$(basename "$2") created." "$(basename "$2") angelegt."
}

php_conf_auto_nachziehen() {
    # $1 Pfad der php.conf
    #
    # konf_anlegen lässt eine bestehende Konfiguration in Ruhe, und das ist
    # richtig: sie gehört root und ist die maßgebliche Positivliste. Nur
    # bleibt dann nach einer Aktualisierung die alte feste Versionsliste
    # stehen, während die Oberfläche längst anbietet, was die Paketquelle
    # hergibt — und der Helfer lehnt jeden Auftrag für eine neuere Version ab.
    #
    # Umgestellt wird deshalb nur, was erkennbar die unveränderte Vorgabe
    # früherer Fassungen ist. Wer die Liste selbst angefasst hat, bekommt
    # einen Hinweis und entscheidet selbst.
    [ -f "$1" ] || return 0

    IST="$(sed -nE 's/^[[:space:]]*allowed_versions[[:space:]]*=[[:space:]]*(.*)$/\1/p' "$1" | head -1)"
    NORMIERT="$(printf '%s' "$IST" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')"

    if [ "$NORMIERT" = "auto" ]; then
        if ! grep -qE '^[[:space:]]*min_version' "$1"; then
            printf '\nmin_version = 8.1\n' >> "$1"
            ok "Added min_version to $(basename "$1")." "min_version in $(basename "$1") ergänzt."
        fi
        return 0
    fi

    if [ "$NORMIERT" = "8.1,8.2,8.3,8.4" ]; then
        cp -p "$1" "$1.vor-auto" 2>/dev/null || true
        sed -i -E 's/^[[:space:]]*allowed_versions[[:space:]]*=.*/allowed_versions = auto/' "$1"
        if ! grep -qE '^[[:space:]]*min_version' "$1"; then
            printf '\nmin_version = 8.1\n' >> "$1"
        fi
        ok "$(basename "$1"): allowed_versions set to \"auto\" (backup: $(basename "$1").vor-auto)." "$(basename "$1"): allowed_versions auf \"auto\" gestellt (Sicherung: $(basename "$1").vor-auto)."
        hinweis "The panel can now install every version the package source offers, starting at min_version." "Damit installiert die Oberfläche jede Version, die die Paketquelle führt, ab min_version."
    else
        hinweis "$(basename "$1") has its own list of versions ($IST)." "$(basename "$1") führt eine eigene Versionsliste ($IST)."
        hinweis "To get new PHP versions automatically, set allowed_versions = auto." "Für neue PHP-Versionen von selbst: allowed_versions = auto eintragen."
    fi
}

konf_anlegen "$PROJEKT/deploy/apply.conf.example" /etc/sernuvio/apply.conf
konf_anlegen "$PROJEKT/deploy/php.conf.example"   /etc/sernuvio/php.conf
konf_anlegen "$PROJEKT/deploy/cert.conf.example"  /etc/sernuvio/cert.conf
cert_conf_nachziehen
konf_anlegen "$PROJEKT/deploy/discover.conf.example" /etc/sernuvio/discover.conf
konf_anlegen "$PROJEKT/deploy/update.conf.example"   /etc/sernuvio/update.conf
update_conf_nachziehen

php_conf_auto_nachziehen /etc/sernuvio/php.conf

# --- Helfer und sudo-Regel -------------------------------------------------

schritt "Privileged helpers" "Privilegierte Helfer"

# Der Webserver-Benutzer ist die einzige Kennung, unter der eigene Pools laufen dürfen
if [ -n "$WEBUSER" ]; then
    mkdir -p /etc/sernuvio
    printf '%s\n' "$WEBUSER" > /etc/sernuvio/web-user
    chown root:root /etc/sernuvio/web-user
    chmod 0644 /etc/sernuvio/web-user
fi

HELFER=(sernuvio-apply sernuvio-php sernuvio-cert sernuvio-discover sernuvio-update sernuvio-site-isolation sernuvio-terminal sernuvio-composer sernuvio-python sernuvio-node sernuvio-firewall sernuvio-mail sernuvio-fpm-pool sernuvio-sitetool sernuvio-phpapp sernuvio-docker sernuvio-ssh sernuvio-protect sernuvio-vpn sernuvio-vm sernuvio-steam sernuvio-serverbackup sernuvio-ftp sernuvio-usage sernuvio-cluster)
# Diese ruft nie das Panel auf, sondern ein anderer Helfer oder Postfix: ohne sudo-Regel
HELFER_INTERN=(sernuvio-mail-fetch sernuvio-mail-list)
for helfer in "${HELFER[@]}" "${HELFER_INTERN[@]}"; do
    install -o root -g root -m 0755 "$PROJEKT/deploy/$helfer" "/usr/local/sbin/$helfer"
    ok "/usr/local/sbin/$helfer"
done

if [ -d /etc/letsencrypt/renewal-hooks/deploy ]; then
    install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-cert-hook" \
        /etc/letsencrypt/renewal-hooks/deploy/sernuvio
    ok "Renewal hook for certbot installed." "Erneuerungs-Hook für certbot eingehängt."
else
    hinweis "certbot hook skipped: /etc/letsencrypt/renewal-hooks/deploy does not exist yet." "certbot-Hook übersprungen: /etc/letsencrypt/renewal-hooks/deploy gibt es noch nicht."
fi

# shellcheck source=deploy/sudo-rule.sh
. "$PROJEKT/deploy/sudo-rule.sh"
SUDO_TMP="$(mktemp)"
sudo_regel_bauen "$PROJEKT/deploy/sernuvio.sudoers" "$PANELUSER" "$SUDO_TMP" || true

if [ "$(grep -Fc "$PANELUSER ALL=(root) NOPASSWD: /usr/local/sbin/sernuvio-" "$SUDO_TMP")" -eq "${#HELFER[@]}" ] \
    && visudo -cf "$SUDO_TMP" >/dev/null 2>&1; then
    install -o root -g root -m 0440 "$SUDO_TMP" /etc/sudoers.d/sernuvio
    sudo_erlaubt=1
    for helfer in "${HELFER[@]}"; do
        if ! sudo -u "$PANELUSER" -- sudo -n -l -- "/usr/local/sbin/$helfer" >/dev/null 2>&1; then
            sudo_erlaubt=0
            fehler "The sudo rule for $PANELUSER does not work for $helfer." "sudo-Regel für $PANELUSER ist für $helfer nicht wirksam."
        fi
    done
    if [ "$sudo_erlaubt" -eq 1 ]; then
        ok "sudo rule for $PANELUSER installed and checked." "sudo-Regel für $PANELUSER eingespielt und geprüft."
    fi
else
    fehler "The sudo rule is incomplete or visudo rejected it. It was not installed." "Die sudo-Regel ist unvollständig oder wurde von visudo abgelehnt und nicht eingespielt."
    visudo -cf "$SUDO_TMP" || true
fi
rm -f "$SUDO_TMP"

# --- Webseiten-Isolation -------------------------------------------------

site_isolation_einrichten() {
    [ "$PM" = "apt" ] && [ "$PANELUSER" != "$WEBUSER" ] && [ "$PANELUSER" != "root" ] \
        && [ -d /run/systemd/system ] && [ -x /usr/sbin/sshd ] && [ -x /usr/bin/setfacl ] || return 1

    # Startet SSH erst bei Bedarf (Ubuntu ab 22.10), fehlt der Ordner, und jede Prüfung mit sshd scheitert
    install -d -m 0755 /run/sshd || return 1
    local base=/var/lib/sernuvio fragment=/etc/ssh/sernuvio-site-isolation.conf
    local config=/etc/ssh/sshd_config candidate previous
    if [ ! -e "$base" ]; then
        install -d -o root -g root -m 0755 "$base" || return 1
    fi
    [ -d "$base" ] && [ ! -L "$base" ] && [ "$(stat -c '%u:%a' "$base")" = "0:755" ] || return 1
    getent group sernuvio-sftp >/dev/null || groupadd --system sernuvio-sftp || return 1

    if [ -e "$fragment" ]; then
        cmp -s "$PROJEKT/deploy/sshd-site-isolation.conf" "$fragment" || return 1
    else
        install -o root -g root -m 0644 "$PROJEKT/deploy/sshd-site-isolation.conf" "$fragment" || return 1
    fi

    if ! grep -Fxq "Include $fragment" "$config"; then
        candidate="$(mktemp /etc/ssh/.sernuvio-sshd.XXXXXX)" || return 1
        previous="$(mktemp /etc/ssh/.sernuvio-sshd-old.XXXXXX)" || { rm -f "$candidate"; return 1; }
        if ! cp -p "$config" "$previous" || ! cp -p "$config" "$candidate" \
            || ! { printf 'Include %s\n\n' "$fragment"; cat "$previous"; } > "$candidate" \
            || ! /usr/sbin/sshd -t -f "$candidate" || ! mv "$candidate" "$config"; then
            rm -f "$candidate" "$previous"
            return 1
        fi
        if systemctl is-active --quiet ssh.service && ! systemctl reload ssh.service; then
            mv "$previous" "$config"
            return 1
        fi
        rm -f "$previous"
    fi
    /usr/sbin/sshd -t || return 1

    if [ ! -e /etc/sernuvio/site-isolation.ini ]; then
        local settings
        settings="$(mktemp)" || return 1
        printf 'panel_user = %s\nweb_user = %s\n' "$PANELUSER" "$WEBUSER" > "$settings"
        if ! install -o root -g root -m 0644 "$settings" /etc/sernuvio/site-isolation.ini; then
            rm -f "$settings"
            return 1
        fi
        rm -f "$settings"
    fi
    ok "Website isolation and restricted SFTP accounts prepared." "Webseiten-Isolation und eingeschränkte SFTP-Konten vorbereitet."
}

if ! site_isolation_einrichten; then
    hinweis "Website isolation is not set up. It needs Debian/Ubuntu, systemd, OpenSSH, ACLs and a separate panel user." "Webseiten-Isolation nicht eingerichtet. Sie benötigt Debian/Ubuntu, systemd, OpenSSH, ACLs und einen eigenen Panel-Benutzer."
fi

# --- Terminal --------------------------------------------------------------
#
# Die Datei entsteht mit leerem admin_user. Das ist die sichere Vorgabe: die
# Adminshell läuft dann als Panel-Benutzer und gewinnt keine Rechte dazu. Wer
# eine root-Shell im Panel will, trägt sie hier als root auf dem Server ein —
# nicht über einen Klick in der Oberfläche.
if [ ! -e /etc/sernuvio/terminal.ini ]; then
    terminal_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'admin_user =\n'
        printf 'busybox = %s\n' "$(command -v busybox || echo /usr/bin/busybox)"
    } > "$terminal_ini"
    install -o root -g root -m 0644 "$terminal_ini" /etc/sernuvio/terminal.ini
    rm -f "$terminal_ini"
fi

# Die Wurzeln, unterhalb derer Composer bei einer nicht isolierten Webseite
# arbeiten darf. Das Verzeichnis des Panels und, wenn es ein anderes ist,
# /var/www: dort liegen die gewachsenen Bestandswebseiten, und ihre Dateien
# werden vom Webserver ohnehin ausgeliefert.
COMPOSER_ROOTS="${VHOST_ROOT:-/var/www/vhosts}"
[ "${VHOST_ROOT:-/var/www/vhosts}" = "/var/www" ] || COMPOSER_ROOTS="$COMPOSER_ROOTS, /var/www"

if [ ! -e /etc/sernuvio/composer.ini ]; then
    composer_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'composer = %s\n' "$(command -v composer || echo /usr/local/bin/composer)"
        printf 'php = %s\n' "$(command -v php || echo /usr/bin/php)"
        printf 'memory_limit = 1536M\n'
        printf 'web_user = %s\n' "${WEBUSER:-www-data}"
        printf 'roots = %s\n' "$COMPOSER_ROOTS"
    } > "$composer_ini"
    install -o root -g root -m 0644 "$composer_ini" /etc/sernuvio/composer.ini
    rm -f "$composer_ini"
else
    # Bestehende Datei: nur fehlende Schlüssel ergänzen, nichts überschreiben.
    # Ohne sie griffen die Vorgaben des Helfers (www-data und /var/www), und
    # bei einem abweichenden Basisverzeichnis wiese er jede nicht isolierte
    # Webseite ab — mit einer Meldung über Pfade, die niemand gesetzt hat.
    composer_ergaenzt=""
    if ! grep -qE '^[[:space:]]*web_user[[:space:]]*=' /etc/sernuvio/composer.ini; then
        printf 'web_user = %s\n' "${WEBUSER:-www-data}" >> /etc/sernuvio/composer.ini
        composer_ergaenzt="web_user"
    fi
    if ! grep -qE '^[[:space:]]*roots[[:space:]]*=' /etc/sernuvio/composer.ini; then
        printf 'roots = %s\n' "$COMPOSER_ROOTS" >> /etc/sernuvio/composer.ini
        composer_ergaenzt="${composer_ergaenzt:+$composer_ergaenzt, }roots"
    fi
    if [ -n "$composer_ergaenzt" ]; then
        ok "composer.ini: added $composer_ergaenzt (roots = $COMPOSER_ROOTS)." "composer.ini: $composer_ergaenzt ergänzt (roots = $COMPOSER_ROOTS)."
    else
        ok "composer.ini already exists and stays unchanged." "composer.ini besteht bereits — bleibt unverändert."
    fi
fi

if [ ! -e /etc/sernuvio/python.ini ]; then
    python_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'python = %s\n' "$(command -v python3 || echo /usr/bin/python3)"
        printf 'web_user = %s\n' "${WEBUSER:-www-data}"
        printf 'roots = %s\n' "$COMPOSER_ROOTS"
    } > "$python_ini"
    install -o root -g root -m 0644 "$python_ini" /etc/sernuvio/python.ini
    rm -f "$python_ini"
    ok "python.ini created (roots = $COMPOSER_ROOTS)." "python.ini angelegt (roots = $COMPOSER_ROOTS)."
else
    python_ergaenzt=""
    for schluessel in python web_user roots; do
        grep -qE "^[[:space:]]*${schluessel}[[:space:]]*=" /etc/sernuvio/python.ini && continue

        case "$schluessel" in
            python)   printf 'python = %s\n' "$(command -v python3 || echo /usr/bin/python3)" ;;
            web_user) printf 'web_user = %s\n' "${WEBUSER:-www-data}" ;;
            roots)    printf 'roots = %s\n' "$COMPOSER_ROOTS" ;;
        esac >> /etc/sernuvio/python.ini

        python_ergaenzt="${python_ergaenzt:+$python_ergaenzt, }$schluessel"
    done

    if [ -n "$python_ergaenzt" ]; then
        ok "python.ini: added $python_ergaenzt." "python.ini: $python_ergaenzt ergänzt."
    else
        ok "python.ini already exists and stays unchanged." "python.ini besteht bereits — bleibt unverändert."
    fi
fi

# Für `python3 -m venv` braucht Debian/Ubuntu ein eigenes Paket. Ohne das
# scheitert jeder Lauf mit einer Meldung, die nach einem Fehler des Projekts
# aussieht, statt nach einem fehlenden Paket.
if python3 -c 'import venv, ensurepip' >/dev/null 2>&1; then
    ok "Found Python with venv: $(python3 --version 2>&1)" "Python mit venv gefunden: $(python3 --version 2>&1)"
elif [ "$PM" = "apt" ]; then
    schritt "Python environment" "Python-Umgebung"

    if DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends python3-venv >/dev/null 2>&1 \
        && python3 -c 'import venv, ensurepip' >/dev/null 2>&1; then
        ok "python3-venv installed." "python3-venv nachinstalliert."
    else
        hinweis "python3-venv is missing. Without it the Python tab stays empty: apt-get install python3-venv" "python3-venv fehlt. Ohne das Paket bleibt der Python-Reiter leer: apt-get install python3-venv"
    fi
else
    hinweis "Python per website needs the venv module. Please install the matching package of your distribution." "Für Python je Webseite fehlt das venv-Modul. Bitte das passende Paket der Distribution nachinstallieren."
fi

# dig für die DNS-Diagnose: nur damit lässt sich jeder Nameserver einzeln fragen
if ! command -v dig >/dev/null 2>&1; then
    if [ "$PM" = "apt" ]; then
        DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends bind9-dnsutils >/dev/null 2>&1 \
            || DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends dnsutils >/dev/null 2>&1 || true
    else
        [ -n "$PM" ] && "$PM" install -y bind-utils >/dev/null 2>&1 || true
    fi
    command -v dig >/dev/null 2>&1 && ok "dig installed for the DNS check." "dig für die DNS-Diagnose installiert." \
        || hinweis "dig is missing: the DNS check cannot ask each name server separately." "dig fehlt: die DNS-Diagnose fragt dann die Nameserver nicht einzeln."
fi

# Node.js je Webseite: Vorgaben für den Helfer sernuvio-node. Node.js selbst
# wird nicht mitinstalliert — welche Hauptversion, entscheidet der Betreiber
# (Paket nodejs der Distribution oder NodeSource). Fehlt es, bleibt der Reiter
# mit einem Hinweis stehen.
if [ ! -e /etc/sernuvio/node.ini ]; then
    node_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'node = %s\n' "$(command -v node || echo /usr/bin/node)"
        printf 'npm = %s\n' "$(command -v npm || echo /usr/bin/npm)"
        printf 'port_min = 31000\nport_max = 31999\nmemory_max = 1024\n'
    } > "$node_ini"
    install -o root -g root -m 0644 "$node_ini" /etc/sernuvio/node.ini
    rm -f "$node_ini"
    ok "node.ini created (ports 31000–31999)." "node.ini angelegt (Ports 31000–31999)."
else
    ok "node.ini already exists and stays unchanged." "node.ini besteht bereits — bleibt unverändert."
fi
if command -v node >/dev/null 2>&1 && command -v npm >/dev/null 2>&1; then
    ok "Found Node.js: $(node --version 2>&1)" "Node.js gefunden: $(node --version 2>&1)"
else
    hinweis "Node.js applications need node and npm, e.g.: apt-get install nodejs npm" "Für Node.js-Anwendungen fehlen node und npm, z. B.: apt-get install nodejs npm"
fi

# PHP-Anwendungen (Laravel): Vorgaben für sernuvio-phpapp. Worker und Planer
# laufen als systemd-Dienste unter dem Konto der isolierten Webseite.
if [ ! -e /etc/sernuvio/phpapp.ini ]; then
    phpapp_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'php = %s\n' "$(command -v php || echo /usr/bin/php)"
        printf 'php_pattern = /usr/bin/php{version}\n'
        printf 'composer = %s\n' "$(command -v composer || echo /usr/local/bin/composer)"
        printf 'memory_max = 1024\n'
    } > "$phpapp_ini"
    install -o root -g root -m 0644 "$phpapp_ini" /etc/sernuvio/phpapp.ini
    rm -f "$phpapp_ini"
    ok "phpapp.ini created." "phpapp.ini angelegt."
else
    ok "phpapp.ini already exists and stays unchanged." "phpapp.ini besteht bereits — bleibt unverändert."
fi

# Docker-Container je Webseite: Vorgaben für sernuvio-docker. Ohne „apps“ und
# „images“ bleibt die Funktion aus; --with-docker schaltet sie ein.
if [ ! -e /etc/sernuvio/docker.ini ]; then
    docker_ini="$(mktemp)"
    {
        printf 'docker = %s\n' "$(command -v docker || echo /usr/bin/docker)"
        printf 'images =\n'
        printf 'port_min = 31000\nport_max = 31999\nmemory_max = 1024\ncpu_max = 1\n'
    } > "$docker_ini"
    install -o root -g root -m 0644 "$docker_ini" /etc/sernuvio/docker.ini
    rm -f "$docker_ini"
    ok "docker.ini created (no images allowed yet)." "docker.ini angelegt (noch keine Images freigegeben)."
else
    ok "docker.ini already exists and stays unchanged." "docker.ini besteht bereits — bleibt unverändert."
fi
if [ "$MIT_DOCKER" -eq 1 ]; then
    schritt "Docker"
    if [ "$OHNE_PAKETE" -eq 1 ] && [ ! -x /usr/bin/docker ]; then
        fehler "Docker is not installed and packages are deselected. Later: sudo sernuvio-docker --setup" "Docker ist nicht installiert, und Pakete sind abgewählt. Später: sudo sernuvio-docker --setup"
    elif /usr/local/sbin/sernuvio-docker --setup; then
        ok "Docker is ready. Choose apps in the website under “Docker”." "Docker ist bereit. Apps wählt man bei der Webseite unter „Docker“."
    else
        fehler "Docker could not be set up. Try again with: sudo sernuvio-docker --setup" "Docker ließ sich nicht einrichten. Noch einmal versuchen: sudo sernuvio-docker --setup"
    fi
fi

if [ "$MIT_VMS" -eq 1 ]; then
    if [ "$OHNE_PAKETE" -eq 1 ]; then
        hinweis "Virtual machines skipped because packages are deselected. Later: sudo sernuvio-vm --setup" "Virtuelle Maschinen übersprungen, weil Pakete abgewählt sind. Später: sudo sernuvio-vm --setup"
    else
        vms_einrichten || true
    fi
fi

if [ "$MIT_STEAM" -eq 1 ]; then
    if [ "$OHNE_PAKETE" -eq 1 ]; then
        hinweis "SteamCMD skipped because packages are deselected. Later: sudo sernuvio-steam --setup" "SteamCMD übersprungen, weil Pakete abgewählt sind. Später: sudo sernuvio-steam --setup"
    else
        steam_einrichten || true
    fi
fi

# WordPress-Verwaltung und Schadcode-Suche: Vorgaben für sernuvio-sitetool.
# Dieselben Wurzeln wie bei Composer, aus demselben Grund.
if [ ! -e /etc/sernuvio/sitetool.ini ]; then
    sitetool_ini="$(mktemp)"
    {
        printf 'panel_user = %s\n' "$PANELUSER"
        printf 'web_user = %s\n' "${WEBUSER:-www-data}"
        printf 'roots = %s\n' "$COMPOSER_ROOTS"
        printf 'wp = /usr/local/bin/wp\n'
        printf 'php = %s\n' "$(command -v php || echo /usr/bin/php)"
        printf 'memory_limit = 512M\n'
        printf 'clamscan = %s\n' "$(command -v clamscan || echo /usr/bin/clamscan)"
    } > "$sitetool_ini"
    install -o root -g root -m 0644 "$sitetool_ini" /etc/sernuvio/sitetool.ini
    rm -f "$sitetool_ini"
    ok "sitetool.ini created." "sitetool.ini angelegt."
else
    ok "sitetool.ini already exists and stays unchanged." "sitetool.ini besteht bereits — bleibt unverändert."
fi

# shellcheck source=deploy/wp-cli.sh
. "$PROJEKT/deploy/wp-cli.sh"
wp_cli_einrichten || true
command -v clamscan >/dev/null 2>&1 && ok "Found ClamAV: the malware scan uses it as well." "ClamAV gefunden: Schadcode-Suche nutzt es mit." \
    || hinweis "ClamAV is optional and not set up. The button for it is in the panel under “Security”." "ClamAV ist freiwillig und nicht eingerichtet. Den Knopf dafür gibt es im Panel unter „Sicherheit“."
# Apache reicht an Node.js-Anwendungen über mod_proxy_http und mod_proxy_wstunnel weiter;
# die Vorschau ohne DNS braucht dazu mod_substitute (Adressen umschreiben) und mod_ssl
# für die Weitergabe an https.
if command -v a2enmod >/dev/null 2>&1; then
    a2enmod proxy proxy_http proxy_wstunnel headers rewrite substitute ssl >/dev/null 2>&1 || true
fi

# Seiten-Cache von nginx (Core\PageCache): eine gemeinsame Zone, getrennt wird über
# den Schlüssel. Die Webseiten schalten den Cache einzeln ein; ohne diese Datei bietet
# die Oberfläche ihn nicht an. Nur anlegen, nie überschreiben — Größen sind Sache des Betriebs.
if [ -d /etc/nginx/conf.d ] && [ ! -e /etc/nginx/conf.d/sernuvio-cache.conf ]; then
    install -d -o www-data -g www-data -m 0700 /var/cache/nginx/sernuvio 2>/dev/null \
        || install -d -m 0700 /var/cache/nginx/sernuvio
    printf '%s\n' '# Angelegt von install.sh (Sernuvio, Seiten-Cache je Webseite).' \
        'fastcgi_cache_path /var/cache/nginx/sernuvio levels=1:2 keys_zone=sernuvio:64m max_size=2g inactive=60m use_temp_path=off;' \
        > /etc/nginx/conf.d/sernuvio-cache.conf
    chmod 0644 /etc/nginx/conf.d/sernuvio-cache.conf
    if nginx -t >/dev/null 2>&1; then
        ok "Page cache set up (/etc/nginx/conf.d/sernuvio-cache.conf)." "Seiten-Cache eingerichtet (/etc/nginx/conf.d/sernuvio-cache.conf)."
    else
        rm -f /etc/nginx/conf.d/sernuvio-cache.conf
        hinweis "Page cache: nginx did not accept the zone. Not set up." "Seiten-Cache: nginx nahm die Zone nicht an — nicht eingerichtet."
    fi
fi

# Composer selbst herbeischaffen, statt nur darauf hinzuweisen. Die Arbeit
# macht der Helfer — erst die Paketverwaltung, sonst der geprüfte Download —,
# damit es diese Strecke genau einmal im Projekt gibt und nicht zweimal:
# einmal hier und einmal hinter dem Knopf in der Oberfläche.
composer_pfad="$(sed -n 's/^[[:space:]]*composer[[:space:]]*=[[:space:]]*//p' /etc/sernuvio/composer.ini | head -n1)"

if [ -n "$composer_pfad" ] && [ -x "$composer_pfad" ]; then
    ok "Found Composer: $composer_pfad" "Composer gefunden: $composer_pfad"
elif [ -x /usr/local/sbin/sernuvio-composer ]; then
    schritt "Setting up Composer" "Composer einrichten"
    composer_log="$(mktemp)"

    if SERNUVIO_COMPOSER='{"action":"provision"}' /usr/local/sbin/sernuvio-composer > "$composer_log" 2>&1; then
        ok "$(tail -n 1 "$composer_log")"
    else
        hinweis "Composer could not be set up: $(tail -n 1 "$composer_log")" "Composer ließ sich nicht einrichten: $(tail -n 1 "$composer_log")"
        hinweis "Without Composer the Composer tab stays empty. You can add it later under Settings → System." "Ohne Composer bleibt der Composer-Reiter leer. Später nachholbar unter Einstellungen → System."
    fi

    rm -f "$composer_log"
else
    hinweis "Composer is not installed and the helper is missing. Please let install.sh run through completely." "Composer ist nicht installiert und der Helfer fehlt — bitte install.sh vollständig durchlaufen lassen."
fi

# busybox für das Terminal einer isolierten Webseite. Zwei Pakete kommen in
# Frage, und der Unterschied entscheidet: `busybox-static` ist statisch
# gebunden, das gewöhnliche `busybox` nicht. Ein dynamisch gebundenes Programm
# im Jail scheitert mit „No such file or directory" an einer Datei, die
# sichtbar dort liegt — weil der Lader fehlt, nicht das Programm. Der Helfer
# kommt inzwischen mit beidem zurecht und legt die Bibliotheken mit ins Jail;
# das statische Paket bleibt trotzdem der ruhigere Weg, weil dann nichts
# mitwandert, was nach einem libc-Update veralten kann.
busybox_pfad="$(command -v busybox || true)"
busybox_statisch=""

if [ -n "$busybox_pfad" ] && ! head -c 4096 "$busybox_pfad" | grep -qa "ld-linux"; then
    busybox_statisch="ja"
fi

if [ -z "$busybox_statisch" ] && [ "$PM" = "apt" ]; then
    schritt "Terminal: busybox-static"

    if DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends busybox-static >/dev/null 2>&1; then
        busybox_pfad="$(command -v busybox || echo "$busybox_pfad")"
        busybox_statisch="ja"
        ok "busybox-static installed." "busybox-static nachinstalliert."
    fi
fi

if [ -n "$busybox_pfad" ] && [ -n "$busybox_statisch" ]; then
    ok "Terminal prepared (busybox static: $busybox_pfad)." "Terminal vorbereitet (busybox statisch: $busybox_pfad)."
elif [ -n "$busybox_pfad" ]; then
    ok "Terminal prepared (busybox dynamic: $busybox_pfad, its libraries are copied into the jail)." "Terminal vorbereitet (busybox dynamisch: $busybox_pfad — Bibliotheken wandern ins Jail)."
else
    hinweis "The terminal of an isolated website needs busybox. Without it the jail has no shell: apt-get install busybox-static" "Für das Terminal einer isolierten Webseite fehlt busybox. Ohne das Paket bleibt das Jail ohne Shell: apt-get install busybox-static"
fi

# Zeigt terminal.ini auf ein busybox, das es nicht mehr gibt, bleibt das
# Terminal stumm stehen. Den Pfad nachziehen, wenn er ins Leere zeigt.
if [ -e /etc/sernuvio/terminal.ini ] && [ -n "$busybox_pfad" ]; then
    eingetragen="$(sed -n 's/^[[:space:]]*busybox[[:space:]]*=[[:space:]]*//p' /etc/sernuvio/terminal.ini | head -n1)"

    if [ -z "$eingetragen" ] || [ ! -x "$eingetragen" ]; then
        if grep -qE '^[[:space:]]*busybox[[:space:]]*=' /etc/sernuvio/terminal.ini; then
            sed -i "s#^[[:space:]]*busybox[[:space:]]*=.*#busybox = $busybox_pfad#" /etc/sernuvio/terminal.ini
        else
            printf 'busybox = %s\n' "$busybox_pfad" >> /etc/sernuvio/terminal.ini
        fi

        ok "terminal.ini set to $busybox_pfad." "terminal.ini auf $busybox_pfad gesetzt."
    fi
fi

# --- Protokolle drehen -----------------------------------------------------

schritt "Logs" "Protokolle"

if [ -d /etc/logrotate.d ]; then
    if [ -f /etc/logrotate.d/sernuvio ] && grep -qF '/var/log/sernuvio/' /etc/logrotate.d/sernuvio; then
        ok "The logrotate entry already exists and stays unchanged." "logrotate-Eintrag besteht bereits — bleibt unverändert."
    else
        install -o root -g root -m 0644 "$PROJEKT/deploy/sernuvio.logrotate" /etc/logrotate.d/sernuvio
        ok "logrotate entry created: /var/log/sernuvio/*/*.log, weekly, 8 files." "logrotate-Eintrag angelegt: /var/log/sernuvio/*/*.log, wöchentlich, 8 Stück."
    fi
else
    hinweis "No /etc/logrotate.d. The logs of the websites will grow without limit." "Kein /etc/logrotate.d — die Protokolle der Webseiten wachsen ungebremst."
fi

# --- Ordner, Rechte, Datenbank ---------------------------------------------

schritt "Folders and permissions" "Ordner und Rechte"

install -d -o "$PANELUSER" -g "$PANELGRUPPE" -m 0750 \
    "$PROJEKT/storage" \
    "$PROJEKT/storage/vhosts" \
    "$PROJEKT/storage/php-jobs" \
    "$PROJEKT/storage/update-jobs" \
    "$PROJEKT/storage/cert-jobs" \
    "$PROJEKT/storage/cert-status" \
    "$PROJEKT/storage/git-jobs" \
    "$PROJEKT/storage/cron" \
    "$PROJEKT/storage/screenshots" \
    "$PROJEKT/storage/backups" \
    "$PROJEKT/storage/monitor"

# Eigener Sitzungsordner für die Oberfläche.
#
# Sonst landen ihre Sitzungen im gemeinsamen Ordner von PHP
# (/var/lib/php/sessions), in dem auch die Webseiten schreiben — jede Datei
# dort gehört dem Benutzer, der sie angelegt hat, mit 0600. Nach dem Umstieg
# auf den eigenen Benutzer kann die Oberfläche eine Sitzungsdatei von vorher
# damit weder lesen noch überschreiben: sie beginnt bei jeder Anfrage eine
# neue Sitzung, das CSRF-Merkmal im Formular passt nie zum nächsten Aufruf,
# und die Anmeldung endet mit „Die Sitzung ist abgelaufen" (419).
install -d -o "$PANELUSER" -g "$PANELGRUPPE" -m 0700 "$PROJEKT/storage/sessions"

# Hier liegen flüchtige Schlüssel und Zugangsdateien: niemand sonst hat etwas
# darin zu suchen
install -d -o "$PANELUSER" -g "$PANELGRUPPE" -m 0700 "$PROJEKT/storage/git-run"
install -d -o "$PANELUSER" -g "$PANELGRUPPE" -m 0700 "$PROJEKT/storage/backup-run"

# Bei einem Umstieg liegen hier noch Dateien des alten Benutzers
chown -R "$PANELUSER:$PANELGRUPPE" "$PROJEKT/storage" 2>/dev/null || true
ok "storage/ belongs to $PANELUSER:$PANELGRUPPE" "storage/ gehört $PANELUSER:$PANELGRUPPE"

# Statusdateien der Zertifikate schreibt der Helfer als root, lesen muss sie
# die Anwendung — deshalb 0755 statt 0750.
chmod 0755 "$PROJEKT/storage/cert-status"

# setgid und Schreibrecht für die Gruppe: der Webserver liefert aus, die
# Oberfläche verwaltet, und beide sind verschiedene Benutzer. Über die
# gemeinsame Gruppe kommen beide an dieselben Dateien.
install -d -o "$WEBUSER" -g "$WEBGRUPPE" -m 2775 "$VHOST_ROOT"
chmod 2775 "$VHOST_ROOT"
ok "Base directory of the websites: $VHOST_ROOT (2775, group $WEBGRUPPE)" "Basisverzeichnis der Webseiten: $VHOST_ROOT (2775, Gruppe $WEBGRUPPE)"

# Der Anwendungscode darf dem Webserver-Benutzer bewusst NICHT gehören:
# sonst könnte ein übernommenes Adminkonto den Code ändern und über die
# Helfer root erreichen.
if [ "$(stat -c '%U' "$PROJEKT/public/index.php")" = "$WEBUSER" ]; then
    hinweis "The code belongs to $WEBUSER. It should belong to root: chown -R root:root $PROJEKT (except storage/)." "Der Code gehört $WEBUSER. Besser root gehören lassen: chown -R root:root $PROJEKT (storage/ ausgenommen)."
fi

if [ ! -f "$PROJEKT/vendor/autoload.php" ]; then
    # Frisch aus Git geholt: der Autoloader ist nicht versioniert
    if ! command -v composer >/dev/null 2>&1 && [ "$OHNE_PAKETE" -eq 0 ]; then
        pakete_installieren composer || true
    fi
    if command -v composer >/dev/null 2>&1; then
        (cd "$PROJEKT" && composer dump-autoload -q) && ok "Autoloader created." "Autoloader erzeugt."
    else
        abbruch "vendor/autoload.php is missing and composer is not installed." "vendor/autoload.php fehlt und composer ist nicht installiert."
    fi
else
    ok "Autoloader is there." "Autoloader vorhanden."
fi

schritt "Database" "Datenbank"

if sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/migrate.php"; then
    ok "Migrations applied." "Migrationen angewendet."
else
    abbruch "The migrations failed." "Die Migrationen sind gescheitert."
fi
if [ "$OHNE_MELDUNG" -eq 1 ]; then
    if sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/settings.php" --set usage_report.enabled=0 >/dev/null; then
        ok "Hourly report to sernuvio.de switched off." "Stündliche Meldung an sernuvio.de abgeschaltet."
    else
        fehler "Could not switch off the hourly report to sernuvio.de. Please do it under Settings → Operation." "Die stündliche Meldung an sernuvio.de ließ sich nicht abschalten. Bitte unter Einstellungen → Betrieb nachholen."
    fi
elif [ ! -e /etc/sernuvio/installed ]; then
    hinweis "The panel reports to sernuvio.de once an hour (ID, version, system, PHP, web server). To switch it off: --without-usage-report or Settings → Operation. Privacy: https://sernuvio.de/en/privacy" "Das Panel meldet sich einmal in der Stunde bei sernuvio.de (Kennung, Version, System, PHP, Webserver). Abschalten: --without-usage-report oder Einstellungen → Betrieb. Datenschutz: https://sernuvio.de/datenschutz"
fi

# --- MySQL / MariaDB für Kundenwebseiten -----------------------------------

mysql_pruefen() {
    local config_datei="$1"
    sudo -u "$PANELUSER" env SERNUVIO_MYSQL_CONFIG_FILE="$config_datei" "$PHPBIN" -r '
        require $argv[1] . "/vendor/autoload.php";
        Sernuvio\Core\App::init($argv[1]);
        exit((new Sernuvio\Core\MysqlManager())->check() === null ? 0 : 1);
    ' "$PROJEKT" >/dev/null 2>&1
}

mysql_einrichten() (
    mysql_datei=/etc/sernuvio/mysql.json
    if [ "$OHNE_MYSQL" -eq 1 ]; then
        hinweis "Skipped (--no-mysql-setup)." "Übersprungen (--no-mysql-setup)."
        return
    fi
    if mysql_pruefen "$mysql_datei"; then
        ok "MySQL/MariaDB is already set up and reachable." "MySQL/MariaDB ist bereits eingerichtet und erreichbar."
        return
    fi
    # Einen Zugang zu einem anderen Server ersetzt nur, wer hier ausdrücklich neue Daten eingibt
    if [ -e "$mysql_datei" ] && [ -z "$MYSQL_VORGABE_USER" ] \
        && { [ "$MYSQL_LOKAL" -eq 0 ] || ! grep -qE '"host":"(127\.0\.0\.1|localhost|::1)"' "$mysql_datei"; }; then
        fehler "The database server in $mysql_datei cannot be reached or rejects the login." "Der Datenbankserver aus $mysql_datei ist nicht erreichbar oder lehnt den Zugang ab."
        return 1
    fi
    if [ -n "$MYSQL_VORGABE_USER" ]; then
        mysql_speichern "$MYSQL_VORGABE_HOST" "$MYSQL_VORGABE_PORT" "$MYSQL_VORGABE_USER" "$MYSQL_VORGABE_PASSWORT"
        return
    fi
    if [ "$MYSQL_LOKAL" -eq 1 ]; then
        mysql_lokal
        return
    fi
    if [ "$JA" -eq 1 ] || [ ! -t 0 ]; then
        hinweis "No MySQL access set up. To enter it, run sudo ./install.sh without --yes." "Kein MySQL-Zugang eingerichtet. Für die Eingabe sudo ./install.sh ohne --yes starten."
        return
    fi
    if ! frage_ja "Connect an existing MySQL/MariaDB server for the websites?" "Vorhandenen MySQL-/MariaDB-Server für die Webseiten verbinden?"; then
        hinweis "MySQL setup skipped." "MySQL-Einrichtung übersprungen."
        return
    fi

    printf '    Host [127.0.0.1]: '
    read -r mysql_host </dev/tty || return 1
    printf '    Port [3306]: '
    read -r mysql_port </dev/tty || return 1
    printf '    %s [sernuvio]: ' "$(txt "MySQL account with administrative rights" "MySQL-Konto mit Verwaltungsrechten")"
    read -r mysql_user </dev/tty || return 1
    mysql_host="${mysql_host:-127.0.0.1}"
    mysql_port="${mysql_port:-3306}"
    mysql_user="${mysql_user:-sernuvio}"

    printf '    %s: ' "$(txt "MySQL password (stays hidden)" "MySQL-Passwort (bleibt unsichtbar)")"
    IFS= read -rs mysql_passwort </dev/tty || return 1
    printf '\n'
    mysql_speichern "$mysql_host" "$mysql_port" "$mysql_user" "$mysql_passwort"
)

# Eigenes Verwaltungskonto auf dem MariaDB-Server hier anlegen. root kommt dort über
# den lokalen Socket hinein, ohne Passwort; nur deshalb geht das ohne Rückfrage.
mysql_lokal() {
    local konto=sernuvio passwort belegt
    if ! "$PHPBIN" -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then
        fehler "PHP lacks the pdo_mysql extension. Without it Sernuvio cannot reach a database server." "PHP fehlt die Erweiterung pdo_mysql. Ohne sie erreicht Sernuvio keinen Datenbankserver."
        return 1
    fi
    if ! db_vorhanden; then
        fehler "No database server is installed on this server. Package: mariadb-server" "Auf diesem Server ist kein Datenbankserver installiert. Paket: mariadb-server"
        return 1
    fi
    if ! db_starten; then
        fehler "The database server is not running or does not let root in through the local socket. Check: systemctl status $(db_dienst || echo mariadb)" "Der Datenbankserver läuft nicht oder lässt root nicht über den lokalen Zugang herein. Ansehen: systemctl status $(db_dienst || echo mariadb)"
        return 1
    fi
    # Stand er nur still, gilt der hinterlegte Zugang wieder
    if [ -e "$mysql_datei" ] && mysql_pruefen "$mysql_datei"; then
        ok "Database server started, the stored access works." "Datenbankserver gestartet, der hinterlegte Zugang gilt."
        return 0
    fi
    belegt="$(mysql -u root -NBe "SELECT COUNT(*) FROM mysql.user WHERE User = 'sernuvio'" 2>/dev/null)" \
        || { fehler "Could not read the accounts of the database server." "Die Konten des Datenbankservers ließen sich nicht lesen."; return 1; }
    # Ein Konto mit unbekanntem Passwort kann noch jemand benutzen: nicht anfassen, eigenes nehmen
    [ "$belegt" = 0 ] || konto="sernuvio_$("$PHPBIN" -r 'echo bin2hex(random_bytes(3));')"
    passwort="$("$PHPBIN" -r 'echo bin2hex(random_bytes(24));')"
    if mysql -u root <<SQL && mysql_speichern 127.0.0.1 3306 "$konto" "$passwort"
CREATE USER '$konto'@'localhost' IDENTIFIED BY '$passwort';
CREATE USER '$konto'@'127.0.0.1' IDENTIFIED BY '$passwort';
GRANT ALL PRIVILEGES ON *.* TO '$konto'@'localhost' WITH GRANT OPTION;
GRANT ALL PRIVILEGES ON *.* TO '$konto'@'127.0.0.1' WITH GRANT OPTION;
SQL
    then
        return 0
    fi
    # Sonst bliebe ein Konto mit allen Rechten zurück, dessen Passwort niemand kennt
    mysql -u root -e "DROP USER IF EXISTS '$konto'@'localhost', '$konto'@'127.0.0.1'" >/dev/null 2>&1 || true
    fehler "The database account for Sernuvio could not be set up." "Das Datenbankkonto für Sernuvio ließ sich nicht einrichten."
    return 1
}
mysql_speichern() (
    mysql_datei=/etc/sernuvio/mysql.json
    mysql_host="$1" mysql_port="$2" mysql_user="$3" mysql_passwort="$4"

    if [[ ! "$mysql_host" =~ ^[a-zA-Z0-9.:-]+$ || ! "$mysql_port" =~ ^[0-9]{1,5}$ ||
        ! "$mysql_user" =~ ^[a-zA-Z0-9_.-]{1,32}$ || "$mysql_user" = root ]] ||
        (( 10#$mysql_port < 1 || 10#$mysql_port > 65535 )); then
        fehler "Invalid host, port or user. Please use a separate MySQL account for Sernuvio." "Host, Port oder Benutzer ungültig. Bitte ein eigenes MySQL-Konto für Sernuvio verwenden."
        return 1
    fi

    if [ -z "$mysql_passwort" ]; then
        fehler "The MySQL account needs a password." "Für das MySQL-Konto fehlt ein Passwort."
        return 1
    fi

    mysql_temp="$(mktemp /etc/sernuvio/.mysql.XXXXXX)" || return 1
    trap 'rm -f -- "$mysql_temp"' EXIT
    if ! printf '%s\0' "$mysql_host" "$mysql_port" "$mysql_user" "$mysql_passwort" | "$PHPBIN" -r '
        [$host, $port, $user, $password] = explode("\0", stream_get_contents(STDIN));
        echo json_encode(["host" => $host, "port" => (int) $port, "user" => $user, "password" => $password],
            JSON_THROW_ON_ERROR), "\n";
    ' > "$mysql_temp"; then
        return 1
    fi
    unset mysql_passwort
    chown "root:$PANELGRUPPE" "$mysql_temp" && chmod 0640 "$mysql_temp" || return 1

    if ! mysql_pruefen "$mysql_temp"; then
        fehler "MySQL login failed. Please check server, pdo_mysql and credentials." "MySQL-Anmeldung fehlgeschlagen. Bitte Server, pdo_mysql und Zugangsdaten prüfen."
        return 1
    fi
    [ ! -e "$mysql_datei" ] || cp -p -- "$mysql_datei" "$mysql_datei.vorher" || return 1
    if ! mv -fT -- "$mysql_temp" "$mysql_datei"; then
        fehler "The verified MySQL access could not be saved." "Der geprüfte MySQL-Zugang konnte nicht gespeichert werden."
        return 1
    fi
    ok "MySQL access checked and stored in $mysql_datei." "MySQL-Zugang geprüft und in $mysql_datei hinterlegt."
)

schritt "MySQL / MariaDB for customer websites" "MySQL / MariaDB für Kundenwebseiten"
if ! mysql_einrichten; then
    PROBLEME=$((PROBLEME + 1))
fi

# --- Vorhandene Webseiten --------------------------------------------------

webserver_konfiguration() {
    if [ "$WEBSERVER" = nginx ]; then
        nginx -T
    elif command -v apache2ctl >/dev/null 2>&1; then
        apache2ctl -S 2>&1
    elif command -v apachectl >/dev/null 2>&1; then
        apachectl -S 2>&1
    else
        httpd -S 2>&1
    fi
}

webseiten_importieren() {
    local dump
    if ! dump="$(webserver_konfiguration)"; then
        fehler "The active web server configuration could not be read." "Die aktive Webserver-Konfiguration konnte nicht gelesen werden."
        return
    fi

    if [ "$JA" -eq 0 ]; then
        if ! printf '%s\n' "$dump" | sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/import-websites.php" \
            "$WEBSERVER" --dry-run "$PANEL_HOST"; then
            fehler "The preview of the website import failed." "Die Vorschau für den Website-Import ist fehlgeschlagen."
            return
        fi
        if ! frage_ja "Add the existing websites to Sernuvio?" "Gefundene Bestandswebseiten in Sernuvio aufnehmen?"; then
            hinweis "Website import skipped." "Website-Import übersprungen."
            return
        fi
    fi

    if ! printf '%s\n' "$dump" | sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/import-websites.php" \
        "$WEBSERVER" --apply "$PANEL_HOST"; then
        fehler "The website import failed." "Der Website-Import ist fehlgeschlagen."
    fi
}

schritt "Existing websites" "Vorhandene Webseiten"
if [ "$OHNE_IMPORT" -eq 1 ]; then
    hinweis "Skipped (--no-import-websites)." "Übersprungen (--no-import-websites)."
else
    webseiten_importieren
fi

# --- Dateien zwischen Webserver und Oberfläche teilen ----------------------
#
# Beim Umstieg einer bestehenden Installation gehören die vorhandenen Dateien
# noch dem Webserver-Benutzer allein. Die Oberfläche läuft jetzt unter einem
# eigenen Benutzer und erreicht sie über die gemeinsame Gruppe — die muss aber
# erst gesetzt und das Schreibrecht erteilt werden. Neue Dateien bekommen das
# von selbst (hosting.umask und hosting.dir_mode).

schritt "Sharing the files of the websites" "Dateien der Webseiten freigeben"

if [ "$OHNE_TRENNUNG" -eq 1 ]; then
    hinweis "Skipped (--keep-web-user): panel and websites are the same user." "Übersprungen (--keep-web-user): Oberfläche und Webseiten sind derselbe Benutzer."
else
    # Die Zugangsdateien der Oberfläche gehören ab jetzt ihrer Gruppe, nicht
    # mehr der des Webservers. Das ist der Kern der Trennung: der Code einer
    # gehosteten Webseite kann den Schlüssel danach nicht mehr lesen.
    for datei in /etc/sernuvio/secret /etc/sernuvio/mysql.json /etc/sernuvio/cluster-login.json /etc/sernuvio/sync.key; do
        [ -e "$datei" ] || [ -L "$datei" ] || continue
        if [ ! -f "$datei" ] || [ -L "$datei" ] || [ "$(stat -c %u "$datei")" != 0 ]; then
            fehler "$datei must be a regular file owned by root." "$datei muss eine reguläre Datei im Besitz von root sein."
            continue
        fi

        if chown "root:$PANELGRUPPE" "$datei" && chmod 0640 "$datei"; then
            ok "$(basename "$datei") belongs to root:$PANELGRUPPE (0640)" "$(basename "$datei") gehört root:$PANELGRUPPE (0640)"
        else
            hinweis "Could not change the owner of $datei. Please do it yourself: chown root:$PANELGRUPPE $datei" "$datei ließ sich nicht übereignen — bitte selbst: chown root:$PANELGRUPPE $datei"
        fi
    done

    # Die Datenbank mit allen Hashes und verschlüsselten Zugängen
    for datei in "$PROJEKT"/storage/sernuvio.sqlite*; do
        [ -e "$datei" ] || continue
        chown "$PANELUSER:$PANELGRUPPE" "$datei" 2>/dev/null || true
        chmod 0640 "$datei" 2>/dev/null || true
    done

    if [ -s "$PROJEKT/storage/sernuvio.sqlite" ]; then
        if "$PHPBIN" "$PROJEKT/bin/share-files.php" 2>&1 | sed 's/^/    /'; then
            ok "Permissions of the websites adjusted." "Rechte der Webseiten angeglichen."
        else
            hinweis "bin/share-files.php did not finish. Please run it yourself." "bin/share-files.php lief nicht durch — bitte selbst aufrufen."
        fi
    fi
fi

# --- Planer in die Crontab -------------------------------------------------

schritt "Scheduler" "Planer"

CRONZEILE="* * * * * $PHPBIN $PROJEKT/bin/scheduler.php"

if ! command -v crontab >/dev/null 2>&1; then
    hinweis "crontab not found. This line belongs into the crontab of $PANELUSER:" "crontab nicht gefunden. Diese Zeile gehört in die Crontab von $PANELUSER:"
    printf '      %s\n' "$CRONZEILE"
else
    if crontab -u "$PANELUSER" -l 2>/dev/null | grep -Fq "$PROJEKT/bin/scheduler.php"; then
        ok "The entry already exists." "Eintrag besteht bereits."
    elif crontab -u "$PANELUSER" -l 2>/dev/null | grep -Fq "bin/scheduler.php"; then
        # Es gibt einen Eintrag, aber auf einen anderen Pfad. Das passiert
        # nach einem Verschieben des Projekts: der Planer zeigte dann auf
        # einen Ordner, den es nicht mehr gibt, und lief still ins Leere.
        # grep -Fv liefert 1, wenn nichts übrig bleibt — mit pipefail wäre das
        # ein Fehlschlag, obwohl die Crontab danach stimmt. Deshalb erst
        # sammeln, dann schreiben.
        REST_CRON="$(crontab -u "$PANELUSER" -l 2>/dev/null | grep -Fv "bin/scheduler.php" || true)"

        if printf '%s\n%s\n' "$REST_CRON" "$CRONZEILE" | sed '/^[[:space:]]*$/d' \
            | crontab -u "$PANELUSER" -; then
            ok "Entry changed to the new path: $PROJEKT" "Eintrag auf den neuen Pfad umgestellt: $PROJEKT"
        else
            hinweis "Could not change the entry. Please do it yourself: crontab -u $PANELUSER -e" "Eintrag ließ sich nicht umstellen — bitte selbst: crontab -u $PANELUSER -e"
        fi
    else
        { crontab -u "$PANELUSER" -l 2>/dev/null || true; echo "$CRONZEILE"; } \
            | crontab -u "$PANELUSER" -
        ok "Entry created: every minute, as $PANELUSER." "Eintrag angelegt: jede Minute, als $PANELUSER."
    fi

    # Beim Umstieg: der alte Eintrag beim Webserver-Benutzer muss weg. Er
    # käme sonst nicht mehr an die Datenbank — und Dateien, die er doch noch
    # anlegt, gehörten dem falschen Benutzer.
    if [ "$PANELUSER" != "$WEBUSER" ] \
        && crontab -u "$WEBUSER" -l 2>/dev/null | grep -Fq "bin/scheduler.php"; then
        REST_CRON="$(crontab -u "$WEBUSER" -l 2>/dev/null | grep -Fv "bin/scheduler.php" || true)"

        if printf '%s\n' "$REST_CRON" | sed '/^[[:space:]]*$/d' | crontab -u "$WEBUSER" -; then
            ok "Old entry of $WEBUSER removed." "Alter Eintrag bei $WEBUSER entfernt."
        else
            hinweis "Could not remove the old entry of $WEBUSER. Please do it yourself: crontab -u $WEBUSER -e" "Alter Eintrag bei $WEBUSER ließ sich nicht entfernen — bitte selbst: crontab -u $WEBUSER -e"
        fi
    fi
fi

# --- vHost für die Oberfläche ----------------------------------------------

# Beim Umstieg zeigt ein bestehender vHost der Oberfläche noch auf den Pool
# der Webseiten. Dort läuft sie nicht mehr: die Datenbank und der Schlüssel
# gehören jetzt dem eigenen Benutzer. Bliebe die Zeile stehen, wäre die
# Oberfläche nach dem Update nicht mehr benutzbar — jede Seite, die die
# Datenbank braucht, endete mit einem Fehler. Deshalb wird sie nachgezogen.
panel_socket_nachziehen() {
    # $1 Pfad des vHosts
    [ -n "$PANEL_SOCKET" ] || return 0
    [ -f "$1" ] || return 0

    if grep -Fq "$PANEL_SOCKET" "$1"; then
        ok "$(basename "$1") already points to $PANEL_SOCKET." "$(basename "$1") zeigt schon auf $PANEL_SOCKET."
        return 0
    fi

    if ! grep -Eq 'fastcgi_pass unix:|proxy:unix:' "$1"; then
        hinweis "$(basename "$1") names no FPM socket. Please set it to $PANEL_SOCKET yourself." "$(basename "$1") nennt keinen FPM-Socket — bitte selbst auf $PANEL_SOCKET umstellen."
        return 0
    fi

    cp -p "$1" "$1.vor-sernuvio-pool" 2>/dev/null || true

    sed -i -e "s#fastcgi_pass unix:[^;]*;#fastcgi_pass unix:$PANEL_SOCKET;#g" \
           -e "s#proxy:unix:[^|]*|#proxy:unix:$PANEL_SOCKET|#g" "$1"

    ok "$(basename "$1") changed to $PANEL_SOCKET (backup: $(basename "$1").vor-sernuvio-pool)" "$(basename "$1") auf $PANEL_SOCKET umgestellt (Sicherung: $(basename "$1").vor-sernuvio-pool)"
}

panel_wellknown_nachziehen() {
    # $1 Pfad des vHosts
    #
    # Ältere Installationen tragen "location ~ /\. { deny all; }" ohne
    # Ausnahme. Damit antwortet das Panel auf
    # /.well-known/openid-configuration mit 403, und eine Webseite, die sich
    # mit dem Anmeldedienst verbinden soll, findet ihn nicht.
    [ -f "$1" ] || return 0
    grep -q 'location ~ /\\\.' "$1" || return 0

    if grep -q 'well-known' "$1"; then
        return 0
    fi

    cp -p "$1" "$1.vor-wellknown" 2>/dev/null || true
    sed -i -E 's#location ~ /\\\. \{#location ~ /\\.(?!well-known) {#' "$1"

    if grep -q 'well-known' "$1"; then
        ok "$(basename "$1") now lets /.well-known/ through (backup: $(basename "$1").vor-wellknown)" "$(basename "$1") lässt jetzt /.well-known/ durch (Sicherung: $(basename "$1").vor-wellknown)"
    else
        hinweis "$(basename "$1"): please change \"location ~ /\\.\" to \"location ~ /\\.(?!well-known)\" yourself." "$(basename "$1"): bitte \"location ~ /\\.\" selbst auf \"location ~ /\\.(?!well-known)\" ändern."
    fi
}

panel_auslieferung_nachziehen() {
    # $1 Pfad des vHosts
    #
    # Die Oberfläche liefert rund 230 KB CSS und JavaScript aus. nginx
    # komprimiert von Haus aus nur text/html, also ging das bisher
    # unkomprimiert über die Leitung. Und ohne Ablaufdatum holt der Browser
    # die Dateien bei jedem Seitenaufruf neu. Beides lässt sich nachtragen,
    # ohne den übrigen vHost anzufassen.
    [ -f "$1" ] || return 0
    grep -q 'location / {' "$1" || return 0
    grep -q 'sernuvio-auslieferung' "$1" && return 0

    cp -p "$1" "$1.vor-auslieferung" 2>/dev/null || true

    awk '
        /^[[:space:]]*location \/ \{/ && !getan {
            print "    # Die Oberflaeche liefert rund 230 KB CSS und JavaScript aus. nginx"
            print "    # komprimiert von Haus aus nur text/html; ohne diese Zeilen ginge"
            print "    # alles unkomprimiert ueber die Leitung."
            print "    # sernuvio-auslieferung"
            print "    gzip on;"
            print "    gzip_vary on;"
            print "    gzip_min_length 1024;"
            print "    gzip_types text/css application/javascript application/json image/svg+xml;"
            print ""
            print "    # Die Adressen tragen den Aenderungszeitpunkt als Marke, darum darf"
            print "    # der Browser die Dateien lange behalten: nach einem Update aendert"
            print "    # sich die Adresse und er holt sie von selbst neu."
            print "    location /assets/ {"
            print "        add_header Cache-Control \"public, max-age=2592000, immutable\";"
            print "        try_files $uri =404;"
            print "    }"
            print ""
            getan = 1
        }
        { print }
    ' "$1" > "$1.neu" && mv "$1.neu" "$1"

    if grep -q 'sernuvio-auslieferung' "$1"; then
        ok "$(basename "$1") now compresses CSS and JS (backup: $(basename "$1").vor-auslieferung)" "$(basename "$1") komprimiert jetzt CSS und JS (Sicherung: $(basename "$1").vor-auslieferung)"
    else
        rm -f "$1.neu"
        hinweis "$(basename "$1"): please add gzip and expires by hand." "$(basename "$1"): gzip und expires bitte von Hand nachtragen."
    fi
}

# --- Eigener PHP-FPM-Pool für die Oberfläche --------------------------------

PANEL_SOCKET=""

schritt "PHP-FPM pool of the panel" "PHP-FPM-Pool der Oberfläche"

if [ "$OHNE_TRENNUNG" -eq 1 ]; then
    hinweis "Skipped (--keep-web-user): the panel uses the pool of the websites." "Übersprungen (--keep-web-user): die Oberfläche nutzt den Pool der Webseiten."
else
    POOL_DIR=""
    FPM_DIENST=""

    # shellcheck source=deploy/fpm-sandbox.sh
    . "$PROJEKT/deploy/fpm-sandbox.sh"
    fpm_doppelte | sed 's/^/        /'

    # Debian-Layout: /etc/php/<version>/fpm/pool.d. Ein vorhandener Pool bleibt, wo er ist. Sonst das PHP der Kommandozeile,
    # dessen Erweiterungen oben geprüft sind; nur ohne das die neueste Version
    kandidat="$(fpm_pool_version sernuvio-panel)"
    [ -n "$kandidat" ] || kandidat="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    if [ -n "$kandidat" ] && [ -d "/etc/php/$kandidat/fpm/pool.d" ]; then
        POOL_DIR="/etc/php/$kandidat/fpm/pool.d"
    else
        for kandidat in /etc/php/*/fpm/pool.d; do
            [ -d "$kandidat" ] || continue
            POOL_DIR="$kandidat"
        done
    fi

    if [ -n "$POOL_DIR" ]; then
        PHP_VER="$(printf '%s' "$POOL_DIR" | sed -nE 's#^/etc/php/([0-9.]+)/fpm/pool\.d$#\1#p')"
        FPM_DIENST="php${PHP_VER}-fpm"
        PANEL_SOCKET="/run/php/sernuvio-panel.sock"
    elif [ -d /etc/php-fpm.d ]; then
        POOL_DIR="/etc/php-fpm.d"
        FPM_DIENST="php-fpm"
        PANEL_SOCKET="/run/php-fpm/sernuvio-panel.sock"
    fi

    if [ -z "$POOL_DIR" ]; then
        PANEL_SOCKET=""
        hinweis "No pool folder of PHP-FPM found. For now the panel uses the pool of the websites." "Kein Pool-Ordner von PHP-FPM gefunden — die Oberfläche nutzt vorerst den Pool der Webseiten."
        hinweis "After installing php-fpm, run sudo ./install.sh again." "Nach der Installation von php-fpm: sudo ./install.sh erneut starten."
    else
        POOL_DATEI="$POOL_DIR/sernuvio-panel.conf"

        if [ -f "$POOL_DATEI" ]; then
            ok "$(basename "$POOL_DATEI") already exists." "$(basename "$POOL_DATEI") besteht bereits."

            # Der eigene Sitzungsordner kam erst später dazu. Ohne ihn teilt
            # sich die Oberfläche den Sitzungsordner mit den Webseiten, und
            # eine Sitzungsdatei von vor dem Umstieg macht die Anmeldung
            # unmöglich (419, „Die Sitzung ist abgelaufen").
            if grep -q "session.save_path" "$POOL_DATEI"; then
                ok "The separate session folder is configured." "Eigener Sitzungsordner ist eingetragen."
            else
                cp -p "$POOL_DATEI" "$POOL_DATEI.vor-sitzungsordner" 2>/dev/null || true
                {
                    printf '\n; Eigener Sitzungsordner, getrennt von dem der Webseiten.\n'
                    printf 'php_admin_value[session.save_path] = %s/storage/sessions\n' "$PROJEKT"
                    printf 'php_admin_value[session.gc_probability] = 1\n'
                    printf 'php_admin_value[session.gc_divisor] = 100\n'
                    printf 'php_admin_value[session.gc_maxlifetime] = 28800\n'
                } >> "$POOL_DATEI"
                ok "Added a separate session folder (backup: $(basename "$POOL_DATEI").vor-sitzungsordner)" "Eigener Sitzungsordner nachgetragen (Sicherung: $(basename "$POOL_DATEI").vor-sitzungsordner)"
            fi
        else
            cat > "$POOL_DATEI" <<POOL
; Sernuvio: eigener Pool für die Oberfläche.
;
; Die Webseiten laufen weiter im Pool des Webservers ($WEBUSER). Die
; Oberfläche läuft hier unter $PANELUSER und kommt dadurch an Dateien, die
; den Webseiten verschlossen bleiben: den Schlüssel unter /etc/sernuvio, die
; Datenbank und den Ablageordner, aus dem der privilegierte Helfer die
; Webserver-Konfiguration übernimmt.
;
; Umgekehrt gilt das nicht: Code einer gehosteten Webseite läuft nie hier.
[sernuvio-panel]
user = $PANELUSER
group = $PANELGRUPPE

listen = $PANEL_SOCKET
; Verbinden darf nur der Webserver.
listen.owner = $WEBUSER
listen.group = $WEBGRUPPE
listen.mode = 0660

pm = ondemand
pm.max_children = 20
pm.process_idle_timeout = 60s
pm.max_requests = 500

; Sicherungen und Git laufen abgekoppelt im Hintergrund; die Oberfläche
; selbst soll trotzdem nicht mitten in einer langen Antwort abgeschnitten
; werden.
request_terminate_timeout = 300

catch_workers_output = yes
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $PROJEKT/storage/php-error.log

; Platz für Uploads im Dateimanager. Die eigentliche Grenze setzt
; files.max_upload_bytes in config/app.php.
php_admin_value[upload_max_filesize] = 128M
php_admin_value[post_max_size] = 128M
php_admin_value[memory_limit] = 256M

; Eigener Sitzungsordner, getrennt von dem der Webseiten. Im gemeinsamen
; Ordner von PHP gehört jede Sitzungsdatei dem Benutzer, der sie angelegt
; hat (0600) — die Oberfläche käme an ihre eigenen Sitzungen von vor dem
; Umstieg nicht mehr heran und könnte sich nicht mehr anmelden.
php_admin_value[session.save_path] = $PROJEKT/storage/sessions
; Sitzungen räumen sich selbst auf. Debian schaltet die Aufräumung von PHP ab
; und erledigt das per cron für den gemeinsamen Ordner; bei einem eigenen
; Ordner ist es verlässlicher, PHP selbst aufräumen zu lassen. Gleichzeitig
; bekommt damit eine unbenutzte Sitzung überhaupt erst ein Ende.
php_admin_value[session.gc_probability] = 1
php_admin_value[session.gc_divisor] = 100
php_admin_value[session.gc_maxlifetime] = 28800
POOL
            chown root:root "$POOL_DATEI"
            chmod 0644 "$POOL_DATEI"
            ok "$(basename "$POOL_DATEI") created ($PANELUSER, socket $PANEL_SOCKET)" "$(basename "$POOL_DATEI") angelegt ($PANELUSER, Socket $PANEL_SOCKET)"
        fi

        if systemctl restart "$FPM_DIENST" 2>/dev/null; then
            ok "$FPM_DIENST restarted." "$FPM_DIENST neu gestartet."
        elif service "$FPM_DIENST" restart >/dev/null 2>&1; then
            ok "$FPM_DIENST restarted." "$FPM_DIENST neu gestartet."
        else
            hinweis "Could not restart $FPM_DIENST. Please do it yourself: systemctl restart $FPM_DIENST" "$FPM_DIENST ließ sich nicht neu starten — bitte selbst: systemctl restart $FPM_DIENST"
        fi

        # Kurz warten: der Socket entsteht erst beim Start des Pools
        for _ in 1 2 3 4 5 6 7 8 9 10; do
            [ -S "$PANEL_SOCKET" ] && break
            sleep 1
        done

        if [ -S "$PANEL_SOCKET" ]; then
            ok "Socket of the panel: $PANEL_SOCKET" "Socket der Oberfläche: $PANEL_SOCKET"
        else
            hinweis "The socket $PANEL_SOCKET is not there yet. The virtual host points to it anyway;" "Socket $PANEL_SOCKET ist noch nicht da. Der vHost zeigt trotzdem darauf;"
            hinweis "it works as soon as $FPM_DIENST has started." "nach einem erfolgreichen Start von $FPM_DIENST greift er."
        fi
    fi
fi

if [ -d /run/systemd/system ]; then
    # shellcheck source=deploy/fpm-sandbox.sh
    . "$PROJEKT/deploy/fpm-sandbox.sh"
    mapfile -t FPM_LAUFEND < <(systemctl list-units --type=service --state=running --no-legend --plain 2>/dev/null | awk '$1 ~ /^php([0-9.]+)?-fpm\.service$/ {print $1}')
    fpm_freigeben ${FPM_LAUFEND[@]+"${FPM_LAUFEND[@]}"} || hinweis "The PHP service could not be changed, see the system check in the panel." "Der PHP-Dienst ließ sich nicht umstellen, siehe Systemprüfung im Panel."
fi

PANEL_URL=""

if [ "$OHNE_PANEL" -eq 1 ]; then
    schritt "Virtual host of the panel" "vHost für die Oberfläche"
    hinweis "Skipped (--no-panel)." "Übersprungen (--no-panel)."
else
    schritt "Virtual host of the panel" "vHost für die Oberfläche"

    # Den Socket von PHP-FPM suchen. Der eigene Pool der Oberfläche hat
    # Vorrang; er ist der Grund, warum sie unter eigenem Benutzer läuft.
    FPM_SOCKET=""
    if [ -r "$PROJEKT/vendor/autoload.php" ]; then
        FPM_SOCKET="$("$PHPBIN" -r '
            $root = $argv[1];
            require $root . "/vendor/autoload.php";
            \Sernuvio\Core\App::init($root);
            echo \Sernuvio\Core\Hosting::fpmSocket("");
        ' -- "$PROJEKT" 2>/dev/null || true)"
        [ -S "$FPM_SOCKET" ] || FPM_SOCKET=""
    fi
    if [ -z "$FPM_SOCKET" ]; then
        for kandidat in /run/php/php*-fpm.sock /run/php-fpm/www.sock /var/run/php/php*-fpm.sock; do
            [ -S "$kandidat" ] && FPM_SOCKET="$kandidat"
        done
    fi

    if [ -n "$PANEL_SOCKET" ]; then
        FPM_SOCKET="$PANEL_SOCKET"
    fi

    if [ -z "$FPM_SOCKET" ]; then
        hinweis "No PHP-FPM socket found. The virtual host is skipped." "Kein PHP-FPM-Socket gefunden — der vHost wird übersprungen."
        hinweis "After installing php-fpm, run sudo ./install.sh again." "Nach der Installation von php-fpm: sudo ./install.sh erneut starten."
    else
        ok "PHP-FPM: $FPM_SOCKET"

        # Verschlüsselung für die Oberfläche. Ohne sie gingen die Passwörter
        # der Kunden im Klartext über die Leitung — auch im eigenen Netz.
        PANEL_TLS=0
        PANEL_CERT="/etc/sernuvio/panel/cert.pem"
        PANEL_KEY="/etc/sernuvio/panel/key.pem"

        if [ "$PANEL_HTTP" -eq 1 ]; then
            hinweis "Panel without HTTPS (--panel-http)." "Oberfläche ohne HTTPS (--panel-http)."
        elif ! command -v openssl >/dev/null 2>&1; then
            hinweis "openssl is missing. For now the panel runs without HTTPS." "openssl fehlt — die Oberfläche läuft vorerst ohne HTTPS."
        else
            PANEL_TLS=1
            install -d -o root -g root -m 0755 /etc/sernuvio/panel

            # Anlegen und aktuell halten übernimmt deploy/sernuvio-panel-cert, auch für den
            # täglichen Cron-Lauf: höchstens 825 Tage, serverAuth, erneuert 30 Tage vor Ablauf.
            # Sonst lehnt iOS das Zertifikat auch nach Vertrauen ab (iOS-App: -1200).
            # Ein Zertifikat einer echten Stelle bleibt unberührt.
            install -o root -g root -m 0755 "$PROJEKT/deploy/sernuvio-panel-cert" /usr/local/sbin/sernuvio-panel-cert
            PANEL_ERGEBNIS=0
            PANEL_AUSGABE="$(/usr/local/sbin/sernuvio-panel-cert ${PANEL_HOST:+--host "$PANEL_HOST"} 2>&1)" || PANEL_ERGEBNIS=$?
            if [ "$PANEL_ERGEBNIS" -eq 0 ]; then
                ok "The certificate of the panel exists and stays unchanged." "Zertifikat für die Oberfläche liegt vor — bleibt unverändert."
            elif [ "$PANEL_ERGEBNIS" -eq 10 ]; then
                printf '%s\n' "$PANEL_AUSGABE" | head -1 | while IFS= read -r zeile; do ok "$zeile"; done
                hinweis "New fingerprint: browsers and the app ask once more." "Neuer Fingerabdruck — Browser und iOS-App fragen einmal neu nach."
                FINGERABDRUCK="$(openssl x509 -in "$PANEL_CERT" -noout -fingerprint -sha256 2>/dev/null | cut -d= -f2)"
            else
                fehler "The certificate could not be created: $PANEL_AUSGABE" "Das Zertifikat ließ sich nicht erzeugen: $PANEL_AUSGABE"
                if [ ! -s "$PANEL_CERT" ] || [ ! -s "$PANEL_KEY" ]; then
                    hinweis "The panel stays on HTTP." "Die Oberfläche bleibt bei HTTP."
                    PANEL_TLS=0
                fi
            fi
            # Täglich prüfen und rechtzeitig erneuern, ohne dass install.sh laufen muss
            if [ -d /etc/cron.daily ]; then
                printf '#!/bin/sh\n# Von Sernuvio geschrieben: Zertifikat der Oberfläche aktuell halten\n[ -x /usr/local/sbin/sernuvio-panel-cert ] || exit 0\n/usr/local/sbin/sernuvio-panel-cert --reload --quiet\n[ $? -eq 1 ] && exit 1\nexit 0\n' \
                    > /etc/cron.daily/sernuvio-panel-cert
                chown root:root /etc/cron.daily/sernuvio-panel-cert
                chmod 0755 /etc/cron.daily/sernuvio-panel-cert
                ok "Daily check of the certificate set up (/etc/cron.daily/sernuvio-panel-cert)." "Tägliche Prüfung des Zertifikats eingerichtet (/etc/cron.daily/sernuvio-panel-cert)."
            else
                hinweis "No /etc/cron.daily. The certificate is only renewed when install.sh runs." "Kein /etc/cron.daily — Zertifikat wird nur bei install.sh erneuert."
            fi
        fi

        if [ -n "$PANEL_HOST" ]; then
            if [ "$PANEL_TLS" -eq 1 ]; then
                LAUSCHT="443"; SERVERNAME="$PANEL_HOST"; PANEL_URL="https://$PANEL_HOST/"
            else
                LAUSCHT="80"; SERVERNAME="$PANEL_HOST"; PANEL_URL="http://$PANEL_HOST/"
            fi
        else
            LAUSCHT="$PANEL_PORT"; SERVERNAME="_"
            PANEL_URL="$([ "$PANEL_TLS" -eq 1 ] && echo https || echo http)://<server>:$PANEL_PORT/"
        fi

        # Ohne IPv6 auf dem Server lehnt nginx ein "listen [::]" rundweg ab —
        # und zwar die gesamte Konfiguration, nicht nur diesen einen vHost.
        if [ -f /proc/net/if_inet6 ]; then
            LAUSCHT6="    listen [::]:$LAUSCHT$([ "$PANEL_TLS" -eq 1 ] && echo ' ssl');"
        else
            LAUSCHT6=""
            hinweis "No IPv6 on this server. The virtual host only listens on IPv4." "Kein IPv6 auf diesem Server — der vHost lauscht nur auf IPv4."
        fi

        if [ "$WEBSERVER" = "nginx" ]; then
            if [ -d /etc/nginx/sites-available ]; then
                ZIEL="/etc/nginx/sites-available/sernuvio.conf"; VERKNUEPFUNG="/etc/nginx/sites-enabled/sernuvio.conf"
            else
                ZIEL="/etc/nginx/conf.d/sernuvio.conf"; VERKNUEPFUNG=""
            fi

            if [ -f "$ZIEL" ]; then
                ok "$(basename "$ZIEL") already exists and stays unchanged." "$(basename "$ZIEL") besteht bereits — bleibt unverändert."
                panel_socket_nachziehen "$ZIEL"
                panel_wellknown_nachziehen "$ZIEL"
                panel_auslieferung_nachziehen "$ZIEL"
                # shellcheck source=deploy/panel-ipv6.sh
                . "$PROJEKT/deploy/panel-ipv6.sh"
                panel_ipv6_tls "$ZIEL" && ok "The panel now also uses TLS over IPv6 (backup: $(basename "$ZIEL").vor-ipv6-tls)" "Die Oberfläche läuft jetzt auch über IPv6 mit TLS (Sicherung: $(basename "$ZIEL").vor-ipv6-tls)"
                panel_http_host "$ZIEL" && ok "The panel now knows its port behind nginx (backup: $(basename "$ZIEL").vor-http-host)" "Die Oberfläche kennt hinter nginx jetzt ihren Port (Sicherung: $(basename "$ZIEL").vor-http-host)"
            else
                if [ "$PANEL_TLS" -eq 1 ]; then
                    TLS_ZEILEN="    ssl_certificate $PANEL_CERT;
    ssl_certificate_key $PANEL_KEY;
    ssl_protocols TLSv1.2 TLSv1.3;
    ssl_prefer_server_ciphers off;

    # Wer versehentlich http:// auf diesem Port aufruft, bekommt von nginx
    # sonst eine unverständliche Fehlermeldung. 497 ist genau dieser Fall.
    error_page 497 =301 https://\$host:$LAUSCHT\$request_uri;"
                    TLS_SCHALTER=" ssl"
                else
                    TLS_ZEILEN=""
                    TLS_SCHALTER=""
                fi

                cat > "$ZIEL" <<VHOST
# Sernuvio — Oberfläche. Von install.sh angelegt.
server {
    listen $LAUSCHT$TLS_SCHALTER;
$LAUSCHT6
    server_name $SERVERNAME;

$TLS_ZEILEN

    root $PROJEKT/public;
    index index.php;

    access_log /var/log/nginx/sernuvio-access.log;
    error_log  /var/log/nginx/sernuvio-error.log;

    client_max_body_size 64m;

    # Die Oberfläche liefert rund 230 KB CSS und JavaScript aus. nginx
    # komprimiert von Haus aus nur text/html; ohne diese Zeilen ginge alles
    # unkomprimiert über die Leitung.
    # sernuvio-auslieferung
    gzip on;
    gzip_vary on;
    gzip_min_length 1024;
    gzip_types text/css application/javascript application/json image/svg+xml;

    # Die Adressen tragen den Änderungszeitpunkt als Marke, darum darf der
    # Browser die Dateien lange behalten: nach einem Update ändert sich die
    # Adresse und er holt sie von selbst neu.
    location /assets/ {
        add_header Cache-Control "public, max-age=2592000, immutable";
        try_files \$uri =404;
    }

    location / {
        try_files \$uri /index.php\$is_args\$args;
    }

    location ~ ^/index\.php(/|\$) {
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_split_path_info ^(.+\.php)(/.*)\$;
        include fastcgi_params;
        # Mit Port; neuere nginx-Pakete lassen ihn sonst weg
        fastcgi_param HTTP_HOST \$http_host;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_param DOCUMENT_ROOT \$document_root;
        fastcgi_read_timeout 120;
    }

    # Nichts anderes darf als PHP laufen
    location ~ \.php\$ { return 404; }

    # Versteckte Dateien bleiben versteckt. Ausgenommen .well-known: dort
    # liegen die Beschreibung des Anmeldedienstes
    # (/.well-known/openid-configuration) und die Nachweise für Let's Encrypt.
    location ~ /\.(?!well-known) { deny all; }
}
VHOST
                [ -n "$VERKNUEPFUNG" ] && ln -sf "$ZIEL" "$VERKNUEPFUNG"
                ok "$ZIEL created." "$ZIEL angelegt."
            fi

            if nginx -t >/dev/null 2>&1; then
                systemctl reload nginx >/dev/null 2>&1 || service nginx reload >/dev/null 2>&1 || true
                ok "nginx checked and reloaded." "nginx geprüft und neu geladen."
            else
                fehler "nginx rejects the configuration:" "nginx lehnt die Konfiguration ab:"
                nginx -t || true
            fi
        else
            if [ -d /etc/apache2/sites-available ]; then
                ZIEL="/etc/apache2/sites-available/sernuvio.conf"
            else
                ZIEL="/etc/httpd/conf.d/sernuvio.conf"
            fi

            if [ -f "$ZIEL" ]; then
                ok "$(basename "$ZIEL") already exists and stays unchanged." "$(basename "$ZIEL") besteht bereits — bleibt unverändert."
                panel_socket_nachziehen "$ZIEL"
                panel_wellknown_nachziehen "$ZIEL"
                panel_auslieferung_nachziehen "$ZIEL"
            else
                if [ "$PANEL_TLS" -eq 1 ]; then
                    TLS_ZEILEN="    SSLEngine on
    SSLCertificateFile $PANEL_CERT
    SSLCertificateKeyFile $PANEL_KEY
    SSLProtocol -all +TLSv1.2 +TLSv1.3"
                else
                    TLS_ZEILEN=""
                fi

                cat > "$ZIEL" <<VHOST
# Sernuvio — Oberfläche. Von install.sh angelegt.
Listen $LAUSCHT

<VirtualHost *:$LAUSCHT>
    ServerName $SERVERNAME
    DocumentRoot $PROJEKT/public

$TLS_ZEILEN

    <Directory $PROJEKT/public>
        AllowOverride All
        Require all granted
    </Directory>

    <FilesMatch \.php\$>
        SetHandler "proxy:unix:$FPM_SOCKET|fcgi://localhost"
    </FilesMatch>

    # Die Oberfläche liefert rund 230 KB CSS und JavaScript aus. Ohne diese
    # Zeilen geht alles unkomprimiert über die Leitung, und der Browser holt
    # die Dateien bei jedem Seitenaufruf neu. Die Adressen tragen den
    # Änderungszeitpunkt als Marke, darum darf er sie lange behalten.
    <IfModule mod_deflate.c>
        AddOutputFilterByType DEFLATE text/css application/javascript application/json image/svg+xml
    </IfModule>
    <IfModule mod_expires.c>
        ExpiresActive On
        <LocationMatch "^/assets/">
            ExpiresDefault "access plus 30 days"
            Header set Cache-Control "public, max-age=2592000, immutable"
        </LocationMatch>
    </IfModule>

    ErrorLog \${APACHE_LOG_DIR}/sernuvio-error.log
    CustomLog \${APACHE_LOG_DIR}/sernuvio-access.log combined
</VirtualHost>
VHOST
                ok "$ZIEL created." "$ZIEL angelegt."
            fi

            command -v a2enmod >/dev/null 2>&1 && { a2enmod proxy_fcgi setenvif rewrite deflate expires headers >/dev/null 2>&1 || true; }
            [ "$PANEL_TLS" -eq 1 ] && command -v a2enmod >/dev/null 2>&1 && { a2enmod ssl >/dev/null 2>&1 || true; }
            command -v a2ensite >/dev/null 2>&1 && { a2ensite sernuvio >/dev/null 2>&1 || true; }

            if apachectl configtest >/dev/null 2>&1; then
                systemctl reload apache2 >/dev/null 2>&1 || systemctl reload httpd >/dev/null 2>&1 || true
                ok "Apache checked and reloaded." "Apache geprüft und neu geladen."
            else
                fehler "Apache rejects the configuration:" "Apache lehnt die Konfiguration ab:"
                apachectl configtest || true
            fi
        fi
    fi
fi

# Aus dieser Adresse baut das Panel den Link „Passwort vergessen“. Eine eingetragene bleibt stehen
if [ -n "$PANEL_HOST" ] && [ "${PANEL_TLS:-0}" -eq 1 ] \
    && [ -z "$(sudo -u "$PANELUSER" "$PHPBIN" -r 'require $argv[1] . "/vendor/autoload.php"; Sernuvio\Core\App::init($argv[1]); echo Sernuvio\Core\App::config("url", "");' "$PROJEKT" 2>/dev/null)" ]; then
    sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/settings.php" --set "url=https://$PANEL_HOST" >/dev/null \
        && ok "Address of the panel stored: https://$PANEL_HOST" "Adresse der Oberfläche eingetragen: https://$PANEL_HOST"
fi

# --- Auffang-Server für Port 443 -------------------------------------------
# Ohne ihn landet https://<neue-domain> ohne eigenes Zertifikat auf einer anderen Webseite.

schritt "Fallback server for unknown names" "Auffang-Server für unbekannte Namen"

# shellcheck source=deploy/default-vhost.sh
. "$PROJEKT/deploy/default-vhost.sh"
dv_einrichten || true

# --- Erstes Administratorkonto ---------------------------------------------

schritt "Administrator account" "Administratorkonto"

BENUTZER_VORHANDEN="$(sudo -u "$PANELUSER" "$PHPBIN" -r '
require "'"$PROJEKT"'/vendor/autoload.php";
Sernuvio\Core\App::init("'"$PROJEKT"'");
try {
    echo (int) Sernuvio\Core\Database::connection()->query("SELECT COUNT(*) FROM users")->fetchColumn();
} catch (Throwable) { echo "0"; }
' 2>/dev/null || echo 0)"

if [ "$OHNE_ADMIN" -eq 1 ]; then
    hinweis "Skipped (--no-admin)." "Übersprungen (--no-admin)."
elif [ "${BENUTZER_VORHANDEN:-0}" -gt 0 ]; then
    ok "There are already $BENUTZER_VORHANDEN account(s). No account is created." "Es gibt bereits $BENUTZER_VORHANDEN Konto/Konten — es wird keines angelegt."
else
    if [ -z "$ADMIN_MAIL" ] && [ "$JA" -eq 0 ] && [ -t 0 ]; then
        printf '    %s: ' "$(txt "E-mail for the first account" "E-Mail für das erste Konto")"
        read -r ADMIN_MAIL </dev/tty || true
    fi

    if [ -z "$ADMIN_MAIL" ]; then
        hinweis "No e-mail given. Create the account later with:" "Keine E-Mail angegeben. Konto später anlegen mit:"
        printf '      sudo -u %s php %s/bin/create-user.php <email> "<name>" - admin\n' \
            "$PANELUSER" "$PROJEKT"
    else
        if [ -z "$ADMIN_PASSWORT" ] && [ -t 0 ]; then
            printf '    %s: ' "$(txt "Password (stays hidden)" "Passwort (bleibt unsichtbar)")"
            read -rs ADMIN_PASSWORT </dev/tty || true
            printf '\n'
        fi

        if [ -z "$ADMIN_PASSWORT" ]; then
            ADMIN_PASSWORT="$("$PHPBIN" -r 'echo substr(str_replace(["+","/","="], "", base64_encode(random_bytes(18))), 0, 16);')"
            ERZEUGT=1
        else
            ERZEUGT=0
        fi

        if sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/create-user.php" \
                "$ADMIN_MAIL" "$ADMIN_NAME" - admin "$ADMIN_BENUTZER" >/dev/null <<<"$ADMIN_PASSWORT"; then
            ok "Account created: $ADMIN_MAIL" "Konto angelegt: $ADMIN_MAIL"
            [ "$ERZEUGT" -eq 1 ] && printf '    %s%s: %s%s  (%s)\n' "$F_FETT" "$(txt Password Passwort)" "$ADMIN_PASSWORT" "$F_AUS" \
                "$(txt "please write it down, it is not shown again" "bitte notieren, es wird nicht wieder angezeigt")"
        else
            fehler "The account could not be created." "Das Konto ließ sich nicht anlegen."
        fi
    fi
fi

# --- Spieleserver (optional) -----------------------------------------------

# In einer Untershell: Fehlt etwa der DNS-Eintrag des Spiele-Panels, sollen DNS, Mail und
# Serverschutz trotzdem eingerichtet werden. Nicht mit ||, das schaltete set -e darin ab.
set +e
( set -e; spiele_installieren )
SPIELE_ERGEBNIS=$?
set -e
if [ "$SPIELE_ERGEBNIS" -ne 0 ]; then
    PROBLEME=$((PROBLEME + 1))
    hinweis "The game servers are not completely set up. Fix the problem and simply start again." "Die Spieleserver sind nicht fertig eingerichtet. Nach dem Beheben einfach noch einmal starten."
fi

# DNS und Mail vor dem Serverschutz: die Firewall gibt frei, was dann schon lauscht.
# Ein Fehler hier bricht die Einrichtung nicht ab; er steht in der Ausgabe und zählt als Problem.
if [ "$MIT_DNS" -eq 1 ] || [ "$MIT_MAIL" -eq 1 ]; then
    # shellcheck source=deploy/mail-dns.sh
    . "$PROJEKT/deploy/mail-dns.sh"
    # shellcheck source=deploy/sieve-port.sh
    . "$PROJEKT/deploy/sieve-port.sh"
    if [ "$MIT_DNS" -eq 1 ]; then
        dns_einrichten || true
    fi
    if [ "$MIT_MAIL" -eq 1 ]; then
        mail_einrichten || true
    fi
    if [ "$MIT_WEBMAIL" -eq 1 ]; then
        webmail_einrichten || true
    fi
    md_dns_info_schreiben || true
    if [ "$MIT_MAIL" -eq 1 ] && [ "$MIT_KALENDER" -eq 1 ]; then
        # shellcheck source=deploy/calendar.sh
        . "$PROJEKT/deploy/calendar.sh"
        kalender_einrichten || true
    fi
fi

# shellcheck source=deploy/memory.sh
. "$PROJEKT/deploy/memory.sh"
speicher_sparen || true

# Einmal eingerichtet, bleibt es dabei: neue PHP-Versionen bekommen so die Erweiterung
if [ "$MIT_POSTGRES" -eq 1 ] || [ -e /etc/sernuvio/postgres.json ]; then
    # shellcheck source=deploy/postgres.sh
    . "$PROJEKT/deploy/postgres.sh"
    pg_einrichten || true
fi

# Statistik nach dem vHost der Oberfläche: Matomo hängt sich dort unter /analytics/ ein
if [ "$MIT_ANALYTICS" -eq 1 ]; then
    # shellcheck source=deploy/analytics.sh
    . "$PROJEKT/deploy/analytics.sh"
    analytics_einrichten || true
fi

if [ "$MIT_HARDENING" -eq 1 ]; then
    # shellcheck source=deploy/wireguard-port.sh
    . "$PROJEKT/deploy/wireguard-port.sh"
    # shellcheck source=deploy/hardening.sh
    . "$PROJEKT/deploy/hardening.sh"
    hd_installieren || true
fi

if [ "$MIT_QUOTA" = auto ]; then
    MIT_QUOTA=0
    if [ ! -e /etc/sernuvio/installed ] || [ -e /etc/sernuvio/disk-quota ]; then MIT_QUOTA=1; fi
fi
if [ "$MIT_QUOTA" -eq 1 ]; then
    schritt "Disk space per website" "Speicherplatz je Webseite"
    # shellcheck source=deploy/disk-quota.sh
    . "$PROJEKT/deploy/disk-quota.sh"
    if grund="$(dq_einrichten)"; then
        ok "The file system enforces the limits, also for FTP." "Das Dateisystem setzt die Grenzen durch, auch bei FTP."
        [ -z "$grund" ] || hinweis "$grund"
    else
        # Kein Fehler: Ohne Quote prüft das Panel den Speicherplatz wie bisher selbst
        hinweis "The file system cannot enforce the limits: $grund" "Das Dateisystem kann die Grenzen nicht durchsetzen: $grund"
    fi
fi

# Nach dem Serverschutz: Erst dann sind Firewall und Fail2ban da, in die der Dienst sich einträgt
if [ "$MIT_FTP" -eq 1 ]; then
    schritt "SFTP and FTP for websites" "SFTP und FTP für Webseiten"
    if [ "$OHNE_PAKETE" -eq 1 ] && [ ! -x /usr/sbin/proftpd ]; then
        hinweis "Skipped because packages are deselected. Later: sudo sernuvio-ftp --setup" "Übersprungen, weil Pakete abgewählt sind. Später: sudo sernuvio-ftp --setup"
    elif /usr/local/sbin/sernuvio-ftp --setup; then
        ok "Create accounts in the website under “Access”." "Zugänge legt man bei der Webseite unter „Zugänge“ an."
    else
        fehler "The service could not be set up. Try again with: sudo sernuvio-ftp --setup" "Der Dienst ließ sich nicht einrichten. Noch einmal versuchen: sudo sernuvio-ftp --setup"
    fi
fi

# --- Abschluss -------------------------------------------------------------

if [ -d /run/systemd/system ]; then
    webdienst=nginx
    if [ "$WEBSERVER" = apache ]; then
        webdienst=apache2
        command -v apache2 >/dev/null 2>&1 || webdienst=httpd
    fi
    if ! systemctl is-active --quiet "$webdienst"; then
        systemctl reset-failed "$webdienst" >/dev/null 2>&1 || true
        if systemctl start "$webdienst" >/dev/null 2>&1; then
            hinweis "$webdienst was not running and has been started." "$webdienst lief nicht und wurde gestartet."
        else
            fehler "$webdienst does not start:" "$webdienst startet nicht:"
            journalctl -u "$webdienst" -n 8 --no-pager -o cat 2>/dev/null | sed 's/^/        /' >&2 || true
        fi
    fi
fi

schritt "Recording the setup" "Einrichtung festhalten"

{
    echo "Sernuvio eingerichtet am $(date '+%Y-%m-%d %H:%M:%S %Z')"
    echo "Version: $("$PHPBIN" -r 'require $argv[1]; echo Sernuvio\Core\Version::NUMBER;' "$PROJEKT/src/Core/Version.php" 2>/dev/null || echo '?')"
    echo "Projekt: $PROJEKT"
    echo "Webserver: $WEBSERVER, Benutzer: $WEBUSER"
    echo "Oberflaeche: $PANELUSER:$PANELGRUPPE"
    # Bewusst abgewählt: Die Web-Einrichtung schlägt es beim Reparieren nicht wieder vor
    if [ "$OHNE_MYSQL" -eq 1 ] && [ ! -e /etc/sernuvio/mysql.json ]; then echo "Datenbank: ohne"; fi
} > /etc/sernuvio/installed
chmod 0644 /etc/sernuvio/installed
ok "/etc/sernuvio/installed written." "/etc/sernuvio/installed geschrieben."

# Bestehende Sync-Zielserver können ihren Socket noch für den alten Benutzer führen.
BRIDGE_UNIT=/etc/systemd/system/sernuvio-sync-bridge.socket
if [ "$PANELUSER" != "$WEBUSER" ] && [ -f "$BRIDGE_UNIT" ] && [ ! -L "$BRIDGE_UNIT" ] \
    && [ "$(stat -c %u "$BRIDGE_UNIT")" = 0 ] && grep -Fxq "SocketUser=$WEBUSER" "$BRIDGE_UNIT"; then
    cp -p "$BRIDGE_UNIT" "$BRIDGE_UNIT.vor-panel-benutzer"
    sed -i "s/^SocketUser=$WEBUSER\$/SocketUser=$PANELUSER/" "$BRIDGE_UNIT"
    if systemctl daemon-reload && systemctl restart sernuvio-sync-bridge.socket \
        && sudo -u "$PANELUSER" -- test -w /run/sernuvio-sync-bridge.sock; then
        ok "Sync socket set up for $PANELUSER." "Sync-Socket für $PANELUSER eingerichtet."
    else
        cp -p "$BRIDGE_UNIT.vor-panel-benutzer" "$BRIDGE_UNIT"
        systemctl daemon-reload && systemctl restart sernuvio-sync-bridge.socket || true
        fehler "The sync socket could not be changed to $PANELUSER." "Der Sync-Socket konnte nicht auf $PANELUSER umgestellt werden."
    fi
fi

schritt "System check" "Systemprüfung"
if ! sudo -u "$PANELUSER" "$PHPBIN" "$PROJEKT/bin/doctor.php"; then
    fehler "The system check reported a critical error." "Die Systemprüfung hat einen zwingenden Fehler gemeldet."
fi

if [ "$PROBLEME" -eq 0 ]; then
    printf '\n%s%s%s\n' "$F_FETT" "$(txt "Done." "Fertig.")" "$F_AUS"
else
    printf '\n%s%s%s\n' "$F_FETT" "$(txt "Done, but with $PROBLEME problem(s), see above." "Fertig, aber mit $PROBLEME Problem(en), siehe oben.")" "$F_AUS"
fi

if [ -n "$PANEL_URL" ]; then
    printf '  %s: %s\n' "$(txt "The panel runs at" "Die Oberfläche läuft auf")" "$PANEL_URL"

    if [ "${PANEL_TLS:-0}" -eq 1 ]; then
        printf '  %s\n' "$(txt "The certificate is self-signed, so the browser warns once." "Das Zertifikat ist selbst ausgestellt, der Browser warnt deshalb einmal.")"
        [ -n "${FINGERABDRUCK:-}" ] && printf '  %s: %s\n' "$(txt "Fingerprint to compare" "Fingerabdruck zum Abgleich")" "$FINGERABDRUCK"
        printf '  %s\n' "$(txt "For a certificate without a warning, create a website with a real host name in Sernuvio," "Für ein Zertifikat ohne Warnung: in Sernuvio eine Webseite mit einem echten Hostnamen anlegen,")"
        printf '  %s\n' "$(txt "request a certificate there and put it into /etc/sernuvio/panel/." "dort ein Zertifikat holen und es in /etc/sernuvio/panel/ eintragen.")"
    else
        printf '  %s%s%s\n' "$F_GELB" "$(txt "Without HTTPS, passwords are sent in plain text." "Ohne HTTPS gehen Passwörter im Klartext über die Leitung.")" "$F_AUS"
    fi
fi

printf '  %s: sudo -u %s php %s/bin/doctor.php\n' "$(txt "You can check this at any time with" "Prüfen lässt sich das jederzeit mit")" "$PANELUSER" "$PROJEKT"

if [ -n "$BEITRITT" ]; then
    schritt "Joining the cluster" "Aufnahme in den Verbund"
    /usr/local/sbin/sernuvio-cluster --join="$BEITRITT" --panel-port="$PANEL_PORT" || {
        printf '\n  %s\n  sudo sernuvio-cluster --join=%s\n' "$(txt "Sernuvio is installed. Only joining failed; once the cause is fixed, this is enough:" "Sernuvio ist installiert, nur die Aufnahme hat nicht geklappt. Ist die Ursache behoben, genügt:")" "$BEITRITT"
        exit 1
    }
fi
