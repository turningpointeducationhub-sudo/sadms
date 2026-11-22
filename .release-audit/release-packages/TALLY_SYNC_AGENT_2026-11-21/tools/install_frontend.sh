#!/usr/bin/env bash
# Frontend install for the Tally sync release. Run ON THE SERVER, from the package folder, after the backend (README §3):
#
#   bash tools/install_frontend.sh assets [APP_ROOT]        1. copy the new assets in; never overwrites or deletes anything
#   bash tools/install_frontend.sh verify-https [BASE_URL]  2. every JS/CSS/font of this build served correctly (default
#                                                              https://sadms.shop); can also be run from any other machine
#   bash tools/install_frontend.sh index [APP_ROOT]         3. switch index.html atomically — only if the live one is still
#                                                              the expected one and every asset is in place
# APP_ROOT defaults to ~/domains/sadms.shop. Files are installed with mode 644 whatever the umask or the staging folder's
# permissions; no existing file or directory is changed.
set -euo pipefail
export LC_ALL=C

HERE="$(cd "$(dirname "$0")" && pwd)"
FE="$(cd "$HERE/.." && pwd)/frontend"
STEP="${1:-}"
UPLOAD="$FE/UPLOAD_LIST_new_assets.txt"
ON_SERVER="$FE/EXPECTED_ON_SERVER_not_uploaded.txt"
DIFFER="$FE/EXPECTED_ON_SERVER_bytes_differ.txt"    # same name on the server, other bytes: source maps only
RELEASE_INDEX="$(sed -n 1p "$FE/INDEX_HTML.txt" | awk '{print $NF}')"
LIVE_BEFORE="$(sed -n 2p "$FE/INDEX_HTML.txt" | awk '{print $NF}')"

( cd "$FE/dist" && sha256sum -c --quiet ../DIST_FILES.sha256 ) || { echo "The staged build does not match DIST_FILES.sha256 — stop." >&2; exit 1; }
[ ! -s "$DIFFER" ] || ! grep -qv '\.map$' "$DIFFER" || { echo "Only source maps may differ from the server — stop." >&2; exit 1; }

# (FILENAME == ARGV[1], not NR == FNR: an empty first list must still work)
# sha256 lines of DIST_FILES.sha256 for the asset names in list $1 (exact names)
lines_for() { awk 'FILENAME == ARGV[1] { want[$1]; next } ($2 in want)' "$1" "$FE/DIST_FILES.sha256"; }
# every asset of this build that must be byte-identical on the server: all except the "bytes differ" source maps
must_match() { awk 'FILENAME == ARGV[1] { skip[$1]; next } $2 ~ /^assets\// && !($2 in skip)' "$DIFFER" "$FE/DIST_FILES.sha256"; }

case "$STEP" in
  assets)
    WEB="${2:-$HOME/domains/sadms.shop}/public_html"
    [ -d "$WEB/assets" ] || { echo "Not found: $WEB/assets" >&2; exit 1; }
    bad=0
    # A name to upload that exists already is accepted only with this build's bytes (a re-run after an interruption).
    while read -r sum f; do
      [ ! -e "$WEB/$f" ] || [ "$(sha256sum "$WEB/$f" | cut -c1-64)" = "$sum" ] || { echo "Already on the server with other bytes: $f" >&2; bad=1; }
    done < <(lines_for "$UPLOAD")
    while read -r f; do [ -e "$WEB/$f" ] || { echo "Expected on the server but missing: $f" >&2; bad=1; }; done < "$ON_SERVER"
    [ "$bad" = 0 ] || { echo "Production differs from what this package expects — nothing copied; stop." >&2; exit 1; }
    n=0
    while read -r f; do
      [ -e "$WEB/$f" ] || { install -m 644 "$FE/dist/$f" "$WEB/$f"; n=$((n + 1)); }
    done < "$UPLOAD"
    ( cd "$WEB" && lines_for "$UPLOAD" | sha256sum -c --quiet )
    ( cd "$WEB" && lines_for "$ON_SERVER" | awk 'FILENAME == ARGV[1] { skip[$1]; next } !($2 in skip)' "$DIFFER" - | sha256sum -c --quiet )
    echo "Copied $n new assets; all $(wc -l < "$UPLOAD") verified; the $(wc -l < "$ON_SERVER") already there are as expected. index.html not changed."
    echo "Next: bash tools/install_frontend.sh verify-https"
    ;;
  verify-https)
    BASE="${2:-https://sadms.shop}"
    BODY="$(mktemp)"
    trap 'rm -f "$BODY"' EXIT
    n=0
    while read -r sum name; do
      case "$name" in *.map) continue ;; esac
      got="$(curl -fsS --max-time 30 -o "$BODY" -w '%{http_code} %{content_type}' "$BASE/$name")" || { echo "FAIL $name: not served" >&2; exit 1; }
      served="$(sha256sum "$BODY" | cut -c1-64)"
      case "$name" in
        *.js) [[ "$got" == "200 "*javascript* ]] || { echo "FAIL $name: $got" >&2; exit 1; } ;;
        *.css) [[ "$got" == "200 text/css"* ]] || { echo "FAIL $name: $got" >&2; exit 1; } ;;
        *) [[ "$got" == "200 "* ]] || { echo "FAIL $name: $got" >&2; exit 1; } ;;
      esac
      [ "$served" = "$sum" ] || { echo "FAIL $name: served bytes differ" >&2; exit 1; }
      n=$((n + 1))
    done < <(must_match)
    echo "All $n JS/CSS/font files of this build are served from $BASE with the right type and bytes."
    echo "Next: bash tools/install_frontend.sh index"
    ;;
  index)
    WEB="${2:-$HOME/domains/sadms.shop}/public_html"
    ( cd "$WEB" && must_match | sha256sum -c --quiet ) || { echo "Not every asset of this build is in place — index.html not changed." >&2; exit 1; }
    live="$(sha256sum "$WEB/index.html" | cut -c1-64)"
    [ "$live" = "$LIVE_BEFORE" ] || { echo "Live index.html is $live, expected $LIVE_BEFORE — not changed." >&2; exit 1; }
    install -m 644 "$FE/dist/index.html" "$WEB/index.html.new_tallysync"
    [ "$(sha256sum "$WEB/index.html.new_tallysync" | cut -c1-64)" = "$RELEASE_INDEX" ] \
      || { rm -f "$WEB/index.html.new_tallysync"; echo "Staged index.html has the wrong checksum — not changed." >&2; exit 1; }
    mv -f "$WEB/index.html.new_tallysync" "$WEB/index.html"
    echo "index.html switched to $RELEASE_INDEX at $(date -u +%Y-%m-%dT%H:%M:%SZ). Roll back: restore it from the backup's replaced/public_html/index.html."
    ;;
  *)
    echo "usage: bash tools/install_frontend.sh assets [APP_ROOT] | verify-https [BASE_URL] | index [APP_ROOT]" >&2
    exit 2
    ;;
esac
