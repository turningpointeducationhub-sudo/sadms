#!/usr/bin/env bash
# P27 ROLLBACK — frontend entry point first, then the three backend files (Service, Workbook, Profile).
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# No database change is involved: P27 has no migration and writes nothing itself. Batches generated while P27 was
# live keep their stored v3 (44-column) file and version and still re-download as generated; they are NOT deleted
# or regenerated, and the database dump is NEVER restored for this rollback. New downloads go back to the 21-column
# v2 layout. The new assets stay on disk, unreferenced and harmless.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$BK/index.html.bak_before_p27" | cut -c1-16)" = "8d4902b0f8dbc67b" ] || { echo "REFUSED: backup index is not 8d4902b0…" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "REFUSED: backup files are not the P26 baseline" >&2; exit 2; }
cp -p "$BK/index.html.bak_before_p27" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected 8d4902b0f8dbc67b)"
ORDER="src/Domain/CaSalesExportService.php src/Domain/CaSalesExportWorkbook.php src/Domain/CaSalesExportProfile.php"
for f in $ORDER; do cp -p "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; done
for f in $ORDER; do mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f -> $(sha256sum "$APP_ROOT/$f" | cut -c1-16)…"; done
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) && echo "Rolled back to the P26 files. No database change was made or undone."
