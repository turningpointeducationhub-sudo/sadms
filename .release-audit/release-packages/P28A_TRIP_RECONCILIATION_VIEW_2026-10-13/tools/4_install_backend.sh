#!/usr/bin/env bash
# P28a STEP 4 — INSTALL BACKEND (no step 3: no migration). Run BEFORE step 5 (frontend).
#   bash tools/4_install_backend.sh
# Six files. Four replace verified baselines, two are new. All are staged and syntax-checked first, then installed by
# atomic rename in dependency order — new classes first, routes.php LAST — so no request can reach a route whose
# controller is missing:
#   1. src/Domain/TripStockReconciliationService.php            NEW  read-only trip model
#   2. src/Http/Controllers/TripStockReconciliationController.php NEW  GET view + Excel report
#   3. src/Domain/DeliveryReconciliationService.php             additive fields (unitDecimals, breaksWholeUnitRule)
#   4. src/Domain/DeliveryReturnService.php                     whole-unit rule on Receive Rejected Return
#   5. src/Domain/VehiclePlanService.php                        clearer re-plan refusal message (same rule)
#   6. src/routes.php                                           two GET routes
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
SRC="$PKG/backend/files"
ORDER="src/Domain/TripStockReconciliationService.php src/Http/Controllers/TripStockReconciliationController.php src/Domain/DeliveryReconciliationService.php src/Domain/DeliveryReturnService.php src/Domain/VehiclePlanService.php src/routes.php"
cleanup() { for f in $ORDER; do rm -f "$APP_ROOT/$f.p28a.tmp"; done; }
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
while read -r want file; do
  f="${file#./}"
  [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }
done < "$PKG/backend/BASELINE_FILES.sha256"
while read -r _ file; do f="${file#./}"; [ ! -e "$APP_ROOT/$f" ] || { echo "REFUSED: $f already exists" >&2; exit 2; }; done < "$PKG/backend/NEW_FILES.sha256"
for f in $ORDER; do
  dst="$APP_ROOT/$f"
  cp -p "$SRC/$f" "$dst.p28a.tmp"
  [ "$(sha256sum "$dst.p28a.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; cleanup; exit 3; }
  php -l "$dst.p28a.tmp" >/dev/null || { echo "php -l failed: $f" >&2; cleanup; exit 3; }
done
for f in $ORDER; do mv -f "$APP_ROOT/$f.p28a.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
echo "verify:"; (cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" | sha256sum -c --quiet) && echo "installed files = package"
