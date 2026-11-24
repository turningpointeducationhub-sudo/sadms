#!/usr/bin/env bash
# P28b STEP 5 — INSTALL THE FRONTEND, ONLY AFTER STEP 4. Permanent Vite rules: complete build, all assets first,
# index.html last by atomic rename, previous build's assets left in place, no .map files.
#   bash tools/5_install_frontend.sh
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$PKG/frontend/dist"; PUB="$APP_ROOT/public_html"
WANT="$(grep '  \./index.html$' "$PKG/frontend/UPLOAD_FILES.sha256" | cut -c1-16)"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$DIST/index.html" | cut -c1-16)" = "$WANT" ] || { echo "REFUSED: not the P28b build" >&2; exit 2; }
BASEIDX="$(cat "$PKG/frontend/LIVE_INDEX_BEFORE.txt")"
[ "$(sha256sum "$PUB/index.html" | cut -c1-16)" = "${BASEIDX:0:16}" ] || { echo "REFUSED: live index.html is not the P28a build ${BASEIDX:0:16}…" >&2; exit 2; }
# The new screen calls the new endpoint; install the backend (STEP 4) first.
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet >/dev/null 2>&1) || { echo "REFUSED: run tools/4_install_backend.sh first" >&2; exit 2; }
added=0; same=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then
    [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }
    same=$((same+1)); continue
  fi
  cp -p "$DIST/$f" "$PUB/$f.p28b.tmp"; chmod 644 "$PUB/$f.p28b.tmp"; mv -f "$PUB/$f.p28b.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp -p "$DIST/index.html" "$PUB/index.html.p28b.tmp"; chmod 644 "$PUB/index.html.p28b.tmp"; mv -f "$PUB/index.html.p28b.tmp" "$PUB/index.html"
echo "index.html -> $(sha256sum "$PUB/index.html" | cut -c1-16)… at $(date -u +%H:%M:%SZ)"
