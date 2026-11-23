#!/usr/bin/env bash
# P34 STEP 3 — INSTALL THE BACKEND (after STEP 2). Installs SalesReportService, then SalesReportController (both new; nothing
# references them yet), then routes.php LAST — each staged, checksum-verified, syntax-checked and set to mode 644 before its
# atomic rename. No migration, no data change. The P33 page still live at this point keeps using the legacy /reports/sales
# (unchanged). Then the existing routes AND the four new routes must answer 401 (signed out) in ROUTE_ROUNDS (5)
# consecutive rounds, ROUTE_INTERVAL (2) s apart, and the installed code must pass the read-only functional check
# (tools/p34_check.php). ROUTE_TIMEOUT (180) s without that, or a failed functional check = exit 6 = deployment failure →
# tools/9_rollback.sh <backup dir> --check, then the rollback only if the check passes.
#   bash tools/3_install_backend.sh "$BK"
set -euo pipefail
. "$(dirname "$0")/_p34.sh"
BK="${1:?usage: 3_install_backend.sh <backup dir>}"
SRC="$PKG/backend/files"
cleanup() { for f in $INSTALL_ORDER; do rm -f "${APP_ROOT:?}/${f:?}.p34.tmp"; done; }
trap cleanup EXIT
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) && [ -f "$BK/index.html.bak_before_p34" ] || { echo "REFUSED: $BK is not a verified P34 backup (run tools/2_backup_before_release.sh first)" >&2; exit 2; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] || { echo "REFUSED: live routes.php is not the baseline 05dd55a2" >&2; exit 2; }
[ "$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P33 state" >&2; exit 2; }
for f in $INSTALL_ORDER; do
  dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p34.tmp"; chmod 644 "$dst.p34.tmp"
  [ "$(sha256sum "$dst.p34.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
  php -l "$dst.p34.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
done
for f in $INSTALL_ORDER; do mv -f "$APP_ROOT/$f.p34.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
backend_installed && echo "installed files = package (mode 644)" || { echo "STOPPED: the installed backend is not the package — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
[ "$(src_diff "$PKG/backend/EXPECTED_SRC_AFTER_P34.sha256")" = 0 ] && echo "whole src/ = expected after P34 (106 files)" || { echo "STOPPED: src/ is not the expected P34 state — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
ALL="$CHECK_ROUTES $NEW_ROUTES"
echo "waiting until $ALL answer 401 in $ROUTE_ROUNDS consecutive rounds, every $ROUTE_INTERVAL s, timeout $ROUTE_TIMEOUT s…"
t0=$(date +%s); streak=0; rounds=0; lastbad=""
while :; do
  rounds=$((rounds+1)); bad="$(routes_401 "$ALL")"
  if [ -z "$bad" ]; then streak=$((streak+1)); else
    streak=0; if [ "$bad" != "$lastbad" ]; then echo "  round $rounds ($(( $(date +%s) - t0 )) s): not ready:$bad"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; lastbad="$bad"; fi
  fi
  [ "$streak" -ge "$ROUTE_ROUNDS" ] && { echo "all checked routes answered 401 in $ROUTE_ROUNDS consecutive rounds (round $rounds, $(( $(date +%s) - t0 )) s after install)"; break; }
  [ $(( $(date +%s) - t0 )) -ge "$ROUTE_TIMEOUT" ] && { echo "STOPPED: routes not consistently 401 within $ROUTE_TIMEOUT s (last:${bad:- none}). Deployment failure: bash tools/9_rollback.sh $BK --check, then bash tools/9_rollback.sh $BK only if it passes" >&2; exit 6; }
  sleep "$ROUTE_INTERVAL"
done
echo "read-only functional check of the installed code:"
code_check || { echo "STOPPED: the installed code does not answer as P34 must (above). Deployment failure: bash tools/9_rollback.sh $BK --check, then the rollback only if it passes" >&2; exit 6; }
echo "backend installed and verified"
