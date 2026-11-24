#!/usr/bin/env bash
# P22+P23 STEP 5 — INSTALL THE ONE COMBINED FRONTEND (index cd58d40b…). Permanent Vite rules: complete build, all
# assets first, index.html last by atomic rename, previous build's assets left in place, no .map files.
#   bash tools/5_install_frontend.sh
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$PKG/frontend/dist"; PUB="$APP_ROOT/public_html"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$DIST/index.html" | cut -c1-16)" = "cd58d40b97eea253" ] || { echo "REFUSED: not the combined P22+P23 build" >&2; exit 2; }
added=0; same=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then
    [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }
    same=$((same+1)); continue
  fi
  cp -p "$DIST/$f" "$PUB/$f.p22p23.tmp"; mv -f "$PUB/$f.p22p23.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp -p "$DIST/index.html" "$PUB/index.html.p22p23.tmp"; mv -f "$PUB/index.html.p22p23.tmp" "$PUB/index.html"
echo "index.html -> $(sha256sum "$PUB/index.html" | cut -c1-16)… at $(date -u +%H:%M:%SZ)"
