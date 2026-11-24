#!/usr/bin/env bash
# P37 STEP 4 — INSTALL THE FRONTEND, only after STEP 3. New assets first, index.html last by atomic rename, every file 644;
# previous builds' assets stay in place; no .map files. Refuses unless the live index.html is still P36's (so any other
# frontend deployed meanwhile is never overwritten) and the P37 backend is installed.
#   bash tools/4_install_frontend.sh
set -euo pipefail
. "$(dirname "$0")/_p37.sh"
DIST="$PKG/frontend/dist"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
[ "$(h64 "$PUB/index.html")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P36 build $OLD_INDEX" >&2; exit 2; }
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p37_df" && sha256sum -c --quiet "$HOME/.p37_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p37_df") || { echo "REFUSED: run tools/3_install_backend.sh first" >&2; exit 2; }
added=0; same=0
while read -r sum file; do f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }; same=$((same+1)); continue; fi
  mkdir -p "$(dirname "$PUB/$f")"; cp "$DIST/$f" "$PUB/$f.p37.tmp"; chmod 644 "$PUB/$f.p37.tmp"; mv -f "$PUB/$f.p37.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp "$DIST/index.html" "$PUB/index.html.p37.tmp"; chmod 644 "$PUB/index.html.p37.tmp"; mv -f "$PUB/index.html.p37.tmp" "$PUB/index.html"
echo "index.html -> $(h64 "$PUB/index.html")… at $(date -u +%H:%M:%SZ)"
