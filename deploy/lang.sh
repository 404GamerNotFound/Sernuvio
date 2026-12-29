# shellcheck shell=bash
# Sprache der Ausgaben im Terminal: Englisch (Vorgabe) oder Deutsch.
#
# Gewählt wird mit --lang=de oder SERNUVIO_LANG=de. install.sh merkt sich die Wahl in
# /etc/sernuvio/language, damit Helfer, Updates und spätere Läufe dieselbe Sprache nehmen.
#
#   txt "English" "Deutsch"      gibt den Text der gewählten Sprache aus. Mit nur einer
#                                Angabe gilt sie für beide.

sprache_waehlen() { # [en|de]
    local wahl="${1:-${SERNUVIO_LANG:-}}"
    [ -n "$wahl" ] || wahl="$(head -c 2 /etc/sernuvio/language 2>/dev/null || true)"
    case "$wahl" in de*) SV_LANG=de ;; *) SV_LANG=en ;; esac
    export SERNUVIO_LANG="$SV_LANG"
}

txt() {
    if [ "${SV_LANG:-en}" = de ] && [ "$#" -gt 1 ]; then printf '%s' "$2"; else printf '%s' "$1"; fi
}
