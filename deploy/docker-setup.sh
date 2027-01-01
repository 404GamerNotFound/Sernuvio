#!/usr/bin/env bash
# Docker über den Knopf im Panel einrichten (Auftrag „tools“ an sernuvio-update).
set -euo pipefail
hier="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
install -o root -g root -m 0755 "$hier/sernuvio-docker" /usr/local/sbin/sernuvio-docker
/usr/local/sbin/sernuvio-docker --setup
