#!/usr/bin/env bash
set -euo pipefail
umask 077

root="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
source "$root/deploy/release-paths.sh"

usage() {
    cat <<'HELP'
Sernuvio-Rollout

  ./rollout.sh build [PAKET.run]
  ./rollout.sh deploy [--dry-run] root@SERVER [root@WEITERER-SERVER ...]

„build“ erstellt ein Paket für vorhandene Installationen. In NeoServer das
Paket per SFTP nach /root/sernuvio-update.run laden und als root ausführen:

  bash /root/sernuvio-update.run --dry-run
  bash /root/sernuvio-update.run

„deploy“ baut dasselbe Paket und überträgt es über den vorhandenen OpenSSH-
Zugang. Die Hostschlüssel müssen bereits hinterlegt sein. Ohne Hostargumente
findet kein Rollout statt.
HELP
}

fail() { printf 'Rollout: %s\n' "$*" >&2; exit 1; }

build() {
    local output="$1" file hash temp
    [ ! -d "$output" ] || fail "Ausgabepfad ist ein Verzeichnis: $output"
    mkdir -p "$work/package"
    (
        cd "$root"
        find bin database deploy lang public resources src templates -type f -print
        printf '%s\n' install.sh rollout.sh composer.json config/routes.php AGENTS.md README.md
        for file in LICENSE composer.lock; do
            if [ -f "$file" ]; then printf '%s\n' "$file"; fi
        done
    ) | LC_ALL=C sort -u > "$work/candidates"
    while IFS= read -r file; do
        release_path "$file" || continue
        [ -f "$root/$file" ] && [ ! -L "$root/$file" ] || fail "Ungültige Quelldatei $file"
        mkdir -p "$work/package/$(dirname "$file")"
        cp -p "$root/$file" "$work/package/$file"
    done < "$work/candidates"
    command -v composer >/dev/null || fail 'Composer wird auf dem Rechner benötigt, der das Paket baut.'
    (
        cd "$work/package"
        composer dump-autoload --no-plugins --no-scripts --quiet
        find . -type f -print | cut -c3- | LC_ALL=C sort > "$work/files"
    )
    while IFS= read -r file; do
        release_path "$file" || fail "Datei außerhalb des Programmcodes $file"
    done < "$work/files"
    COPYFILE_DISABLE=1 tar --format=ustar -czf "$work/payload" -C "$work/package" -T "$work/files"
    if command -v sha256sum >/dev/null; then
        hash="$(sha256sum "$work/payload" | awk '{print $1}')"
    else
        hash="$(shasum -a 256 "$work/payload" | awk '{print $1}')"
    fi

    temp="$(mktemp "$(dirname "$output")/.sernuvio-release.XXXXXX")"
    {
        printf '#!/usr/bin/env bash\nrelease_sha256=%s\n' "$hash"
        cat "$root/deploy/release-paths.sh"
        tail -n +2 "$root/deploy/apply-release.sh"
        printf '\n__SERNUVIO_RELEASE_ARCHIVE__\n'
        cat "$work/payload"
    } > "$temp"
    chmod 0700 "$temp"
    mv -f -- "$temp" "$output"
}

mode="${1:---help}"
case "$mode" in
    -h|--help|help) usage; exit 0 ;;
    build|deploy) shift ;;
    *) usage >&2; exit 1 ;;
esac
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
if [ "$mode" = build ]; then
    [ "$#" -le 1 ] || fail 'Genau ein Ausgabepfad erwartet.'
    output="${1:-/tmp/sernuvio-update.run}"
    build "$output"
    printf 'Rollout-Paket %s\n' "$output"
    exit 0
fi

remote_mode=''
if [ "${1:-}" = --dry-run ]; then remote_mode=--dry-run; shift; fi
[ "$#" -gt 0 ] || fail 'Mindestens einen SSH-Zielserver angeben.'
for host in "$@"; do
    [[ "$host" =~ ^([a-zA-Z0-9_][a-zA-Z0-9_.-]*@)?[a-zA-Z0-9_][a-zA-Z0-9_.:-]*$ ]] || fail "Ungültiger SSH-Zielserver $host"
done
build "$work/sernuvio-update.run"
failures=''
for host in "$@"; do
    printf '\n==> %s\n' "$host"
    if ! ssh -T -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=10 "$host" "
        set -eu
        umask 077
        packet=\$(mktemp)
        trap 'rm -f -- \"\$packet\"' EXIT
        cat > \"\$packet\"
        bash \"\$packet\" $remote_mode
    " < "$work/sernuvio-update.run"; then
        failures="$failures $host"
    fi
done
if [ -n "$failures" ]; then
    fail "Auf diesen Servern fehlgeschlagen:$failures"
fi
