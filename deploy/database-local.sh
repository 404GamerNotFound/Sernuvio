#!/usr/bin/env bash
#
# Der Datenbankserver auf diesem Rechner: ist er da, läuft er, kommt root hinein?
# Geladen von install.sh, benutzt auch von game-panel.sh und analytics.sh.
#
# Gefragt wird nach dem Dienst, nicht nach dem Programm: mariadbd steckt in
# mariadb-server-core und liegt auch dann da, wenn mariadb-server selbst nicht
# eingespielt wurde (etwa weil die Platte voll war). Dann gibt es keinen Dienst.

# Name des Dienstes; Rückgabe 1, wenn es keinen gibt.
db_dienst() {
    local dienst
    for dienst in mariadb mysql mysqld; do
        if systemctl cat "$dienst.service" >/dev/null 2>&1; then
            printf '%s' "$dienst"
            return 0
        fi
    done
    return 1
}

# Ein von Hand gestarteter Server ohne Dienst zählt auch.
db_vorhanden() {
    db_dienst >/dev/null || pgrep -x 'mariadbd|mysqld' >/dev/null 2>&1
}

# Dienst starten und warten, bis root über den lokalen Zugang hineinkommt.
db_starten() {
    local dienst versuch
    if dienst="$(db_dienst)"; then
        systemctl enable --now "$dienst" >/dev/null 2>&1 || true
    fi
    for versuch in 1 2 3 4 5 6 7 8 9 10; do
        mysql -u root -NBe 'SELECT 1' >/dev/null 2>&1 && return 0
        [ "$versuch" -eq 10 ] || sleep "${DB_PAUSE:-1}"
    done
    return 1
}
