#!/usr/bin/env bash
# P27 STEP 4 — INSTALL BACKEND (no step 3: no migration). Run BEFORE step 5 (frontend).
#   bash tools/4_install_backend.sh
# Three files. All are verified against their baseline, staged and syntax-checked first; then installed by atomic
# rename back to back, so the old and new layout files are mixed for well under a second:
#   1. CaSalesExportProfile.php   the 44-column CA template layout, version ca-sales-v3 (the one mapping definition)
#   2. CaSalesExportWorkbook.php  no header cell for unnamed columns, width only for AJ..AR, never writes blank columns
#   3. CaSalesExportService.php   blank template columns always null; CESS_NOT_EXPORTABLE message wording
# Saved batches are not touched: their stored files are served as they are.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
ORDER="src/Domain/CaSalesExportProfile.php src/Domain/CaSalesExportWorkbook.php src/Domain/CaSalesExportService.php"
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
for f in $ORDER; do
  want="$(grep "  \./$f\$" "$PKG/backend/BASELINE_FILES.sha256" | cut -d' ' -f1)"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }
done
for f in $ORDER; do
  dst="$APP_ROOT/$f"
  cp -p "$SRC/$f" "$dst.p27.tmp"
  [ "$(sha256sum "$dst.p27.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; rm -f "$APP_ROOT"/src/Domain/*.p27.tmp; exit 3; }
  php -l "$dst.p27.tmp" >/dev/null || { echo "php -l failed: $f" >&2; rm -f "$APP_ROOT"/src/Domain/*.p27.tmp; exit 3; }
done
for f in $ORDER; do mv -f "$APP_ROOT/$f.p27.tmp" "$APP_ROOT/$f"; done
for f in $ORDER; do echo "installed $f $(date -u +%H:%M:%SZ)"; done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed files = package"
