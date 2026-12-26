#!/usr/bin/env bash
#
# Den Helfer sernuvio-php mit nachgebautem apt prüfen. Ändert nichts am System.
#
#   bash tests/php-versions.sh
#
set -uo pipefail
PROJEKT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d "${TMPDIR:-/tmp}/sernuvio-php.XXXXXX")"; T="$(cd "$T" && pwd -P)"
trap 'rm -rf -- "$T"' EXIT
ZAHL=0; FEHLER=0
hat() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  ok     %s\n' "$1"; else printf '  FEHLER %s: »%s« fehlt in »%s«\n' "$1" "$2" "$3"; FEHLER=$((FEHLER+1)); fi; }
hat_nicht() { ZAHL=$((ZAHL+1)); if grep -qF -- "$2" <<<"$3"; then printf '  FEHLER %s: »%s« steht da\n' "$1" "$2"; FEHLER=$((FEHLER+1)); else printf '  ok     %s\n' "$1"; fi; }

mkdir -p "$T"/{bin,jobs,run,usr/bin,usr/share/keyrings,etc/sernuvio,etc/apt/sources.list.d,etc/apt/apt.conf.d}
printf 'ID=debian\nVERSION_CODENAME=trixie\n' > "$T/etc/os-release"
printf 'jobs_dir = %s\nprofile = debian\nupdate_first = 1\nallowed_versions = auto\nmin_version = 8.1\nallowed_extensions = mysql, opcache, redis, zip\n' "$T/jobs" > "$T/etc/sernuvio/php.conf"
touch "$T/usr/bin/php8.4" "$T/usr/bin/php8.5"; ln -s "$T/usr/bin/php8.4" "$T/usr/bin/php"
# Der Helfer mit Pfaden im Prüfordner und ohne die Frage nach root
sed -E "s#'/(etc|usr|run)/#'$T/\1/#g; s#\\^/usr/bin/php#^$T/usr/bin/php#; s#posix_geteuid\(\) !== 0#false#; s#\\\$stat\['uid'\] !== 0#false#" "$PROJEKT/deploy/sernuvio-php" > "$T/helfer"
export T PATH="$T/bin:$PATH"
cat > "$T/bin/apt-get" <<'X'
#!/usr/bin/env bash
echo "apt-get $*" >> "$T/aufrufe"
case "$*" in
    update*) [ ! -e "$T/kaputt" ] || [ ! -e "$T/etc/apt/sources.list.d/sernuvio-php.sources" ] || exit 100 ;;
    *-s*8.5-opcache*) exit 100 ;;
    install\ -y*8.5-cli*) ln -sfn "$T/usr/bin/php8.5" "$T/usr/bin/php" ;;
esac
X
cat > "$T/bin/apt-cache" <<'X'
#!/usr/bin/env bash
printf 'php8.4-fpm - x\nphp8.5-fpm - x\n'
X
cat > "$T/bin/dpkg-query" <<'X'
#!/usr/bin/env bash
case "${@: -1}" in php8.4-mysql|php8.4-opcache|php8.4-zip) printf installed ;; *) exit 1 ;; esac
X
cat > "$T/bin/update-alternatives" <<'X'
#!/usr/bin/env bash
echo "update-alternatives $*" >> "$T/aufrufe"; ln -sfn "$3" "$T/usr/bin/php"
X
cat > "$T/bin/curl" <<'X'
#!/usr/bin/env bash
case "$*" in *apt.gpg*) cat "$T/schluessel" ;; esac
X
printf '#!/usr/bin/env bash\nexit 0\n' > "$T/bin/systemctl"; chmod +x "$T"/bin/*

NR=0
auftrag() { # JSON; danach stehen LOG, STAND und AUFRUFE bereit
    NR=$((NR+1)); local id; id="20260101-000000-$(printf %06x $NR)"; : > "$T/aufrufe"
    printf '%s' "$1" > "$T/jobs/$id.json"; php "$T/helfer" > "$T/aus" 2>&1
    LOG="$(cat "$T/jobs/$id.log" 2>/dev/null) $(cat "$T/aus")"; STAND="$(ls "$T/jobs" | grep "$id")"; AUFRUFE="$(cat "$T/aufrufe")"
}

echo 'Neue Version'
auftrag '{"version":"8.5","extensions":[],"fpm":true,"like":"8.4"}'
hat 'fertig' .done "$STAND"
hat 'FPM, CLI und die Erweiterungen der alten Version' "'php8.5-fpm' 'php8.5-cli' 'php8.5-mysql' 'php8.5-zip'" "$(sed "s/ php/ 'php/g; s/\(php8[^ ]*\)/\1'/g" <<<"$AUFRUFE" | grep -- '-y')"
hat 'fehlendes Paket nur gemeldet' 'kein Paket php8.5-opcache' "$LOG"
hat_nicht 'nicht vorhandene Erweiterung bleibt weg' redis "$AUFRUFE"
hat 'der Befehl php bleibt bei der alten Version' "update-alternatives --set php $T/usr/bin/php8.4" "$AUFRUFE"
auftrag '{"version":"9.9","fpm":true}';                    hat 'unbekannte Version' .failed "$STAND"; hat_nicht 'ohne Installation' '-y' "$AUFRUFE"
auftrag '{"version":"8.5","extensions":["mysql;id"]}';     hat 'fremde Erweiterung' .failed "$STAND"
auftrag '{"version":"8.5","extensions":["opcache"]}';      hat 'nichts übrig' .failed "$STAND"

echo 'Paketquelle'
Q="$T/etc/apt/sources.list.d/sernuvio-php.sources"
schluessel() { php -r '$k = "\x04" . str_repeat($argv[1], 300); echo "\x99" . pack("n", strlen($k)) . $k;' "$1"; }
finger() { php -r '$k = "\x04" . str_repeat($argv[1], 300); echo strtoupper(sha1("\x99" . pack("n", strlen($k)) . $k));' "$1"; }
sed -i.alt "s/^const SOURCE_KEY = .*/const SOURCE_KEY = '$(finger A)';/" "$T/helfer"
schluessel B > "$T/schluessel";                    auftrag '{"source":true}'; hat 'falscher Schlüssel' .failed "$STAND"; hat 'mit Grund' 'nicht der erwartete' "$LOG"
{ schluessel A; schluessel B; } > "$T/schluessel"; auftrag '{"source":true}'; hat 'zusätzlicher Schlüssel' .failed "$STAND"
echo '<html>' > "$T/schluessel";                   auftrag '{"source":true}'; hat 'gar kein Schlüssel' .failed "$STAND"
hat_nicht 'nichts angelegt' sernuvio "$(ls "$T/etc/apt/sources.list.d"; ls "$T/etc/apt/apt.conf.d")"
schluessel A > "$T/schluessel"; touch "$T/kaputt"; auftrag '{"source":true}'; hat 'Paketliste lädt nicht' .failed "$STAND"
hat_nicht 'alles wieder weg' sury "$(ls -R "$T/etc/apt" "$T/usr/share/keyrings")"
rm "$T/kaputt"; auftrag '{"source":true,"url":"https://example.org/"}'
hat 'eingerichtet' .done "$STAND"; hat 'fester Name' 'URIs: https://packages.sury.org/php/' "$(cat "$Q")"; hat 'passende Ausgabe' 'Suites: trixie' "$(cat "$Q")"
hat 'an den Schlüssel gebunden' "Signed-By: $T/usr/share/keyrings/debsuryorg-archive-keyring.gpg" "$(cat "$Q")"
hat 'automatische Updates' 'origin=deb.sury.org' "$(cat "$T/etc/apt/apt.conf.d/53sernuvio-php")"
mv "$Q" "$T/etc/apt/sources.list.d/php.sources"; auftrag '{"source":true}'; hat 'vorhandene Quelle bleibt' 'schon eingerichtet' "$LOG"
hat_nicht 'keine zweite' sernuvio-php "$(ls "$T/etc/apt/sources.list.d")"
printf 'ID=fedora\n' > "$T/etc/os-release"; auftrag '{"source":true}'; hat 'anderes System' .failed "$STAND"

echo "$ZAHL Prüfungen, $FEHLER fehlgeschlagen"
[ "$FEHLER" -eq 0 ]
