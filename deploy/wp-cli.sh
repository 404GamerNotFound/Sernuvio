#!/usr/bin/env bash
# shellcheck shell=bash
# WP-CLI aus dem offiziellen Build-Archiv, geprüft gegen die SHA-512-Summe, die daneben veröffentlicht wird. Schützt gegen
# eine unterwegs veränderte Datei; ein übernommenes Archiv erkennt es nicht. Geladen von install.sh, allein aufgerufen von sernuvio-update.

if ! declare -F ok >/dev/null 2>&1; then
    . "$(dirname "${BASH_SOURCE[0]}")/lang.sh"
    sprache_waehlen
    ok()      { printf '    ✓ %s\n' "$(txt "$@")"; }
    hinweis() { printf '    • %s\n' "$(txt "$@")"; }
fi

wp_cli_einrichten() {
    if [ -x /usr/local/bin/wp ]; then
        ok "Found WP-CLI: /usr/local/bin/wp" "WP-CLI gefunden: /usr/local/bin/wp"
        return 0
    fi
    if ! command -v curl >/dev/null 2>&1; then
        hinweis "WP-CLI needs curl. Without WP-CLI the WordPress management stays empty." "Für WP-CLI fehlt curl. Ohne WP-CLI bleibt die WordPress-Verwaltung leer."
        return 1
    fi
    local tmp url=https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar code=0
    tmp="$(mktemp -d)"
    if curl -fsSL --max-time 120 -o "$tmp/wp-cli.phar" "$url" \
        && curl -fsSL --max-time 30 -o "$tmp/wp-cli.phar.sha512" "$url.sha512" \
        && [ "$(sha512sum "$tmp/wp-cli.phar" | cut -d' ' -f1)" = "$(tr -d '[:space:]' < "$tmp/wp-cli.phar.sha512")" ]; then
        install -o root -g root -m 0755 "$tmp/wp-cli.phar" /usr/local/bin/wp
        ok "WP-CLI installed (checksum matches)." "WP-CLI installiert (Prüfsumme stimmt)."
    else
        hinweis "WP-CLI could not be downloaded or the checksum does not match. Without WP-CLI the WordPress management stays empty." "WP-CLI ließ sich nicht laden oder die Prüfsumme passt nicht. Ohne WP-CLI bleibt die WordPress-Verwaltung leer."
        code=1
    fi
    rm -rf "$tmp"
    return "$code"
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    wp_cli_einrichten
fi
