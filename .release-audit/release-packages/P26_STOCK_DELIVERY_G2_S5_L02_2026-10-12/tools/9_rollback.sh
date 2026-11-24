#!/usr/bin/env bash
# P26 ROLLBACK — frontend entry point first, then the five backend files in reverse dependency order.
#   bash tools/9_rollback.sh <backup-dir-from-step-2>
# No database change is involved: P26 has no migration and its refusals write nothing. Rows created while P26 was live
# (closures, releases and their OUT_FOR_DELIVERY status step, ordinary returns and stock movements) are valid states of
# the P24 code too and are NOT undone; the database dump is NEVER restored for this rollback. The new assets stay on
# disk, unreferenced and harmless.
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
[ "$(sha256sum "$BK/index.html.bak_before_p26" | cut -c1-16)" = "77d24c99ee5b8b1b" ] || { echo "REFUSED: backup index is not 77d24c99…" >&2; exit 2; }
(cd "$BK/replaced_files" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) || { echo "REFUSED: backup files are not the P24 baseline" >&2; exit 2; }
cp -p "$BK/index.html.bak_before_p26" "$APP_ROOT/public_html/index.html.rb.tmp"; mv -f "$APP_ROOT/public_html/index.html.rb.tmp" "$APP_ROOT/public_html/index.html"
echo "index.html -> $(sha256sum "$APP_ROOT/public_html/index.html" | cut -c1-16)… (expected 77d24c99ee5b8b1b)"
for f in src/Http/Controllers/ProductController.php src/Domain/DeliveryReturnService.php src/Domain/VehiclePlanService.php src/Domain/DeliveryReconciliationService.php src/Domain/OrderService.php; do
  cp -p "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null
  mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f -> $(sha256sum "$APP_ROOT/$f" | cut -c1-16)…"
done
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/BASELINE_FILES.sha256" | sha256sum -c --quiet) && echo "Rolled back to the P24 files. No database change was made or undone."
