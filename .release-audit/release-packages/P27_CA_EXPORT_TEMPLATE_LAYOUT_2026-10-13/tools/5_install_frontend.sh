#!/usr/bin/env bash
# P27 STEP 5 — INSTALL THE FRONTEND (index 0d0b13e447054eed…), ONLY AFTER STEP 4. Permanent Vite rules: complete build,
# all assets first, index.html last by atomic rename, previous build's assets left in place, no .map files.
#   bash tools/5_install_frontend.sh
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$PKG/frontend/dist"; PUB="$APP_ROOT/public_html"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$DIST/index.html" | cut -c1-16)" = "0d0b13e447054eed" ] || { echo "REFUSED: not the P27 build" >&2; exit 2; }
[ "$(sha256sum "$PUB/index.html" | cut -c1-16)" = "8d4902b0f8dbc67b" ] || { echo "REFUSED: live index.html is not the P26 build 8d4902b0…" >&2; exit 2; }
# The preview shows the server's profile; install the backend (STEP 4) first so the screen and the file agree.
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) || { echo "REFUSED: run tools/4_install_backend.sh first" >&2; exit 2; }
added=0; same=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then
    [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }
    same=$((same+1)); continue
  fi
  cp -p "$DIST/$f" "$PUB/$f.p27.tmp"; mv -f "$PUB/$f.p27.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp -p "$DIST/index.html" "$PUB/index.html.p27.tmp"; mv -f "$PUB/index.html.p27.tmp" "$PUB/index.html"
echo "index.html -> $(sha256sum "$PUB/index.html" | cut -c1-16)… at $(date -u +%H:%M:%SZ)"
