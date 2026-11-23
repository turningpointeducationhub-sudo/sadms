#!/usr/bin/env bash
# P32 STEP 3 — INSTALL THE BACKEND (after STEP 2). Replaces exactly three P29b files — Clock, then OrderController, then
# DashboardController — each staged, checksum-verified, syntax-checked and set to mode 644 before its atomic rename.
# routes.php is NOT touched (verified). No migration, no data change. The P29b page still live at this point ignores the new
# fields (todayBookings, meta.totalAmount), so it behaves exactly as before. Then the dashboard, orders, P29 report and P28d
# loading-check routes must answer 401 (signed out) in ROUTE_ROUNDS (5) consecutive rounds, ROUTE_INTERVAL (2) s apart, and
# the installed code must pass the read-only functional check (tools/p32_check.php). ROUTE_TIMEOUT (180) s without that, or a
# failed functional check = exit 6 = deployment failure → tools/9_rollback.sh <backup dir> --check, then the rollback only if
# the check passes.
#   bash tools/3_install_backend.sh
set -euo pipefail
. "$(dirname "$0")/_p32.sh"
SRC="$PKG/backend/files"
cleanup() { for f in $MODIFIED; do rm -f "${APP_ROOT:?}/${f:?}.p32.tmp"; done; }
trap cleanup EXIT
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
if [ "${1:-}" != "--verify-only" ]; then
  ls -d "$HOME"/sadms_release_backups/pre_p32_* >/dev/null 2>&1 || { echo "REFUSED: run tools/2_backup_before_release.sh first" >&2; exit 2; }
  while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the P29b baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
  [ "$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P28d + P29 + P29a + P29b state" >&2; exit 2; }
  for f in $MODIFIED; do
    dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p32.tmp"; chmod 644 "$dst.p32.tmp"
    [ "$(sha256sum "$dst.p32.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
    php -l "$dst.p32.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
  done
  for f in $MODIFIED; do mv -f "$APP_ROOT/$f.p32.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
fi
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p32_df" && sha256sum -c --quiet "$HOME/.p32_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p32_df") && echo "installed files = package (mode 644)" || { echo "REFUSED: the installed backend is not the package" >&2; exit 2; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && echo "routes.php unchanged (05dd55a2…)" || { echo "STOPPED: routes.php is not 05dd55a2 — deployment failure (rollback per MANIFEST §5)" >&2; exit 6; }
echo "waiting until $CHECK_ROUTES answer 401 in $ROUTE_ROUNDS consecutive rounds, every $ROUTE_INTERVAL s, timeout $ROUTE_TIMEOUT s…"
t0=$(date +%s); streak=0; rounds=0; lastbad=""
while :; do
  rounds=$((rounds+1)); r0=$(date +%s); bad="$(routes_401)"; rs=$(( $(date +%s) - r0 ))
  [ "$rs" -gt 10 ] && echo "  round $rounds took $rs s (slow answers; ${bad:-all 401})"
  if [ -z "$bad" ]; then streak=$((streak+1)); else
    [ "$streak" -gt 0 ] && echo "  round $rounds: streak reset after $streak good round(s)"
    streak=0; if [ "$bad" != "$lastbad" ]; then echo "  round $rounds ($(( $(date +%s) - t0 )) s): not ready:$bad"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; lastbad="$bad"; fi
  fi
  [ "$streak" -ge "$ROUTE_ROUNDS" ] && { echo "all checked routes answered 401 in $ROUTE_ROUNDS consecutive rounds (round $rounds, $(( $(date +%s) - t0 )) s after install)"; break; }
  [ $(( $(date +%s) - t0 )) -ge "$ROUTE_TIMEOUT" ] && { echo "STOPPED: routes not consistently 401 within $ROUTE_TIMEOUT s ($rounds round(s), $streak consecutive good; last:${bad:- none}). Deployment failure: bash tools/9_rollback.sh <backup dir> --check, then bash tools/9_rollback.sh <backup dir> only if it passes" >&2; exit 6; }
  sleep "$ROUTE_INTERVAL"
done
echo "read-only functional check of the installed code:"
code_check || { echo "STOPPED: the installed code does not answer as P32 must (above). Deployment failure: bash tools/9_rollback.sh <backup dir> --check, then the rollback only if it passes" >&2; exit 6; }
echo "backend installed and verified"
