#!/usr/bin/env bash
# P26 STEP 4 — INSTALL BACKEND (no step 3: no migration). Run BEFORE step 5 (frontend).
#   bash tools/4_install_backend.sh
# Five files, each verified against its baseline and installed by atomic rename, in dependency order:
#   1. OrderService.php                   adds isDispatchedWithAttempt() / advanceAttemptedDispatch()   (L-02)
#   2. DeliveryReconciliationService.php  close remaining from DISPATCHED + attempt — calls (1)          (L-02)
#   3. VehiclePlanService.php             release for re-planning from DISPATCHED + attempt — calls (1) (L-02)
#   4. DeliveryReturnService.php          refuses returns against a CANCELLED order                     (G2)
#   5. ProductController.php              movement type must match the quantity's sign                 (S5)
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
ORDER="src/Domain/OrderService.php src/Domain/DeliveryReconciliationService.php src/Domain/VehiclePlanService.php src/Domain/DeliveryReturnService.php src/Http/Controllers/ProductController.php"
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
for f in $ORDER; do
  want="$(grep "  \./$f\$" "$PKG/backend/BASELINE_FILES.sha256" | cut -d' ' -f1)"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }
done
for f in $ORDER; do
  dst="$APP_ROOT/$f"
  cp -p "$SRC/$f" "$dst.p26.tmp"
  [ "$(sha256sum "$dst.p26.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; rm -f "$dst.p26.tmp"; exit 3; }
  php -l "$dst.p26.tmp" >/dev/null || { echo "php -l failed: $f" >&2; rm -f "$dst.p26.tmp"; exit 3; }
  mv -f "$dst.p26.tmp" "$dst"; echo "installed $f $(date -u +%H:%M:%SZ)"
done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed files = package"
