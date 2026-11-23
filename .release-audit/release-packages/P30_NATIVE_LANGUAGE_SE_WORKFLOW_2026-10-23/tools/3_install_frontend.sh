#!/usr/bin/env bash
# P30 STEP 3 — INSTALL THE FRONTEND (after STEP 2). New assets first, index.html last by atomic rename, every file 644;
# previous builds' assets stay. Phones that still have the P32 page keep working (same backend).
#   bash tools/3_install_frontend.sh
set -euo pipefail
. "$(dirname "$0")/_p30.sh"
DIST="$PKG/frontend/dist"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
ls -d "$HOME"/sadms_release_backups/pre_p30_* >/dev/null 2>&1 || { echo "REFUSED: run tools/2_backup_before_release.sh first" >&2; exit 2; }
[ "$(h16 "$PUB/index.html")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P32 build $OLD_INDEX…" >&2; exit 2; }
[ "$(src_diff "$PKG/backend/EXPECTED_LIVE_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P32 state" >&2; exit 2; }
added=0; same=0
while read -r sum file; do f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }; same=$((same+1)); continue; fi
  mkdir -p "$(dirname "$PUB/$f")"; cp "$DIST/$f" "$PUB/$f.p30.tmp"; chmod 644 "$PUB/$f.p30.tmp"; mv -f "$PUB/$f.p30.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp "$DIST/index.html" "$PUB/index.html.p30.tmp"; chmod 644 "$PUB/index.html.p30.tmp"; mv -f "$PUB/index.html.p30.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… at $(date -u +%H:%M:%SZ)"
