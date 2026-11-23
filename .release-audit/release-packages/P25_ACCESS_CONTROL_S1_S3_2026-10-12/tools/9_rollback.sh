#!/usr/bin/env bash
# P25 ROLLBACK — restores the three replaced files from the STEP 2 backup, in reverse dependency order:
# index.php first (stops calling AuthController::retailerPortalOpen), then AuthController, then RetailerController.
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# No database change is involved: P25 has no migration. Sessions revoked while P25 was live STAY revoked (those
# retailers simply sign in again if their portal is on); the database dump is NEVER restored for this rollback.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "REFUSED: backup files are not the P24 baseline" >&2; exit 2; }
for f in public_html/index.php src/Http/Controllers/AuthController.php src/Http/Controllers/RetailerController.php; do
  cp -p "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null
  mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f -> $(sha256sum "$APP_ROOT/$f" | cut -c1-16)…"
done
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) && echo "Rolled back to the P24 baseline files. No database change was made or undone."
