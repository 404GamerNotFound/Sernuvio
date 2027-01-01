#!/usr/bin/env bash
# ClamAV für die Schadcode-Suche einrichten: Programm und Signaturen, ohne den ständig laufenden Scanner (clamd), der dauerhaft
# mehr als 1 GB belegt. Aufgerufen von sernuvio-update, wiederholbar. Nur Debian und Ubuntu.
set -u
. "$(dirname "${BASH_SOURCE[0]}")/lang.sh"
sprache_waehlen
MEMINFO="${SERNUVIO_MEMINFO:-/proc/meminfo}"
mb="$(awk '/^(MemTotal|SwapTotal):/ { s += $2 } END { print int(s / 1024) }' "$MEMINFO")"
# Dieselbe Grenze wie MalwareScan::CLAM_MEMORY_MB
if [ "${mb:-0}" -lt 2400 ]; then
    txt "ClamAV needs about 1.5 GB of memory for each scan. This server has $mb MB including swap, at least 2400 MB are required." "ClamAV braucht für jede Suche rund 1,5 GB Arbeitsspeicher. Dieser Server hat samt Auslagerung $mb MB, nötig sind mindestens 2400 MB."
    echo
    exit 1
fi
apt-get update -q || true
apt-get install -y -q -o DPkg::Lock::Timeout=600 --no-install-recommends clamav clamav-freshclam || exit 1
# Der Dienst hält die Signaturen aktuell, sperrt dabei aber den ersten Abruf von Hand
systemctl stop clamav-freshclam >/dev/null 2>&1 || true
geladen=0
freshclam --stdout && geladen=1
systemctl enable --now clamav-freshclam >/dev/null 2>&1 || true
if [ "$geladen" -ne 1 ]; then
    txt "ClamAV is installed, but the signatures could not be loaded. The service clamav-freshclam keeps trying." "ClamAV ist installiert, aber die Signaturen ließen sich nicht laden. Der Dienst clamav-freshclam versucht es weiter."
    echo
    exit 1
fi
txt "ClamAV is ready. The malware scan uses it from now on." "ClamAV ist bereit. Die Schadcode-Suche nutzt es ab jetzt mit."
echo
