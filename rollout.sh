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

„build“ erstellt ein Paket für vorhandene Installationen. Das
Paket per SFTP nach /root/sernuvio-update.run laden und als root ausführen:

  bash /root/sernuvio-update.run --dry-run
  bash /root/sernuvio-update.run

  ./rollout.sh package [ORDNER]

„package“ baut die vier Dateien für sernuvio.de: das Paket für neue Server, das
Paket für bestehende (beide ohne Unterlagen für Entwickler), den vollständigen
Quellcode und latest.json. Sie gehören nach storage/releases/ der Webseite.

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
        printf '%s\n' install.sh composer.json config/routes.php README.md docs/demo.md
        # Braucht nur, wer entwickelt; steckt im Quellarchiv
        if [ -z "${oeffentlich:-}" ]; then printf '%s\n' rollout.sh AGENTS.md; fi
        for file in LICENSE NOTICE composer.lock; do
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
        cat "$root/deploy/release-paths.sh" "$root/deploy/lang.sh"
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
    build|deploy|package) shift ;;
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

if [ "$mode" = package ]; then
    [ "$#" -le 1 ] || fail 'Genau ein Ausgabeordner erwartet.'
    ordner="${1:-/tmp/sernuvio-release}"
    oeffentlich=1
    version="$(sed -nE "s/.*NUMBER = '([0-9.]+)'.*/\\1/p" "$root/src/Core/Version.php")"
    [[ "$version" =~ ^[0-9][0-9.]{0,20}$ ]] || fail "Ungültige Version $version"
    mkdir -p "$ordner"
    build "$ordner/sernuvio-$version.run"
    chmod 0644 "$ordner/sernuvio-$version.run"
    if grep -rqE '^[A-Za-z0-9+/]{64}$' "$work/package" --include='*' --exclude-dir=vendor; then fail 'Im Paket steht ein privater Schlüssel.'; fi
    mkdir -p "$work/neu/sernuvio/config" "$work/neu/sernuvio/storage"
    cp -Rp "$work/package/." "$work/neu/sernuvio/"
    cp "$root/config/app.php" "$work/neu/sernuvio/config/app.php"
    : > "$work/neu/sernuvio/storage/.gitkeep"
    chmod -R u+rwX,go+rX,go-w "$work/neu/sernuvio"
    COPYFILE_DISABLE=1 tar --format=ustar -czf "$ordner/sernuvio-$version.tar.gz" -C "$work/neu" sernuvio
    chmod 0644 "$ordner/sernuvio-$version.tar.gz"
    # Der ganze Quellcode samt Tests und Bauskripten, für sernuvio.de/quellcode (AGPL-3.0)
    mkdir -p "$work/quelle/sernuvio-$version"
    while IFS= read -r file; do
        [[ "$file" =~ ^[a-zA-Z0-9._/@-]+$ && "$file" != .claude/* && "$file" != *.tmp && "$file" != *.local.* && -f "$root/$file" && ! -L "$root/$file" ]] || continue
        mkdir -p "$work/quelle/sernuvio-$version/$(dirname "$file")"
        cp -p "$root/$file" "$work/quelle/sernuvio-$version/$file"
    done < <(git -C "$root" ls-files)
    [ -f "$work/quelle/sernuvio-$version/install.sh" ] || fail 'Das Quellarchiv ist leer.'
    if grep -rqE '^[A-Za-z0-9+/]{64}$' "$work/quelle"; then fail 'Im Quellarchiv steht ein privater Schlüssel.'; fi
    chmod -R u+rwX,go+rX,go-w "$work/quelle"
    COPYFILE_DISABLE=1 tar --format=ustar -czf "$ordner/sernuvio-$version-source.tar.gz" -C "$work/quelle" "sernuvio-$version"
    chmod 0644 "$ordner/sernuvio-$version-source.tar.gz"
    if [ -z "${SERNUVIO_RELEASE_KEY:-}" ] && [ -r "$HOME/.config/sernuvio/release.key" ]; then
        SERNUVIO_RELEASE_KEY="$(cat "$HOME/.config/sernuvio/release.key")"
    fi
    [ -n "${SERNUVIO_RELEASE_KEY:-}" ] || fail 'Der Schlüssel zum Unterschreiben fehlt (SERNUVIO_RELEASE_KEY oder ~/.config/sernuvio/release.key).'
    SERNUVIO_RELEASE_KEY="$SERNUVIO_RELEASE_KEY" php -r '
        [, $ordner, $v, $klasse] = $argv; $d = [];
        foreach (["" => ".tar.gz", "update_" => ".run", "source_" => "-source.tar.gz"] as $p => $endung) {
            $f = "sernuvio-$v$endung";
            $d += [$p . "file" => $f, $p . "sha256" => hash_file("sha256", "$ordner/$f"), $p . "size" => filesize("$ordner/$f")];
        }
        $text = json_encode(["version" => $v, "date" => date("Y-m-d"), "notes" => mb_strcut(trim((string) getenv("SERNUVIO_NOTES")), 0, 8000)] + $d, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $geheim = base64_decode(trim((string) getenv("SERNUVIO_RELEASE_KEY")), true);
        // Ein falscher Schlüssel fiele sonst erst auf, wenn jedes Panel das Update ablehnt
        if (!is_string($geheim) || strlen($geheim) !== 64 || !str_contains((string) file_get_contents($klasse), base64_encode(sodium_crypto_sign_publickey_from_secretkey($geheim)))) {
            fwrite(STDERR, "Rollout: Der Schlüssel zum Unterschreiben passt nicht zum Panel." . PHP_EOL);
            exit(1);
        }
        file_put_contents("$ordner/latest.json", json_encode(["manifest" => base64_encode($text),
            "signature" => base64_encode(sodium_crypto_sign_detached("sernuvio-release-v1\n" . $text, $geheim))]) . "\n");
    ' "$ordner" "$version" "$root/src/Core/PanelUpdate.php"
    chmod 0644 "$ordner/latest.json"
    printf 'Pakete für sernuvio.de: %s\n' "$ordner"
    ls -l "$ordner"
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
