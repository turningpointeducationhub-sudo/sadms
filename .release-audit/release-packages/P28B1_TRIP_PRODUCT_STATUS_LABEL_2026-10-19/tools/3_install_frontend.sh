#!/usr/bin/env bash
# P28b1 STEP 3 — INSTALL THE FRONTEND (the only change). Permanent Vite rules: complete build, new assets first,
# index.html last by atomic rename, previous build's assets left in place, no .map files. Every file mode 644.
#   bash tools/3_install_frontend.sh <backup-dir-from-step-2>
set -euo pipefail
. "$(dirname "$0")/_common.sh"
BK="${1:?usage: 3_install_frontend.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: run tools/2_backup_before_release.sh first (backup does not verify)" >&2; exit 2; }
DIST="$PKG/frontend/dist"
(cd "$DIST" && sha256sum -c --quiet ../UPLOAD_FILES.sha256) || { echo "REFUSED: frontend checksum mismatch" >&2; exit 2; }
[ "$(h16 "$PUB/index.html")" = "$OLD_INDEX" ] || { echo "REFUSED: live index.html is not the P28b build $OLD_INDEX…" >&2; exit 2; }
[ "$(src_diff)" = 0 ] || { echo "REFUSED: live src/ is not the deployed P28b state" >&2; exit 2; }
added=0; same=0
while read -r sum file; do
  f="${file#./}"; [ "$f" = "index.html" ] && continue
  if [ -e "$PUB/$f" ]; then
    [ "$(sha256sum "$PUB/$f" | cut -d' ' -f1)" = "$sum" ] || { echo "REFUSED: $f exists with different content" >&2; exit 3; }
    same=$((same+1)); continue
  fi
  mkdir -p "$(dirname "$PUB/$f")"
  cp "$DIST/$f" "$PUB/$f.p28b1.tmp"; chmod 644 "$PUB/$f.p28b1.tmp"; mv -f "$PUB/$f.p28b1.tmp" "$PUB/$f"; added=$((added+1))
done < "$PKG/frontend/UPLOAD_FILES.sha256"
echo "assets: $added added, $same already identical"
cp "$DIST/index.html" "$PUB/index.html.p28b1.tmp"; chmod 644 "$PUB/index.html.p28b1.tmp"; mv -f "$PUB/index.html.p28b1.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… at $(date -u +%H:%M:%SZ)"
