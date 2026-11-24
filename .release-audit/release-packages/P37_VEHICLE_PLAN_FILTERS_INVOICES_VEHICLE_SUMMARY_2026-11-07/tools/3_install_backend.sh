#!/usr/bin/env bash
# P37 STEP 3 — INSTALL THE BACKEND (after STEP 2). Replaces exactly three P36 files — VehiclePlanController, VehiclePlanSummaryController,
# then routes.php — each staged, checksum-verified, syntax-checked and set to mode 644 before its atomic rename. No migration, no data
# change. Then the checked routes must answer 401 (signed out) in ROUTE_ROUNDS (5) consecutive rounds, ROUTE_INTERVAL (2) s apart, and
# the installed code must pass the read-only functional check (tools/p37_check.php). ROUTE_TIMEOUT (180) s without that, or a failed
# functional check = exit 6 = deployment failure → tools/9_rollback.sh <backup dir> --check, then the rollback only if the check passes.
#   bash tools/3_install_backend.sh "$BK"
set -euo pipefail
. "$(dirname "$0")/_p37.sh"
BK="${1:?usage: 3_install_backend.sh <backup dir>}"
SRC="$PKG/backend/files"
cleanup() { for f in $MODIFIED; do rm -f "${APP_ROOT:?}/${f:?}.p37.tmp"; done; }
trap cleanup EXIT
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: $BK is not a verified P37 backup (run tools/2_backup_before_release.sh first)" >&2; exit 2; }
while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the P36 baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
[ "$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P36 state" >&2; exit 2; }
for f in $MODIFIED; do
  dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p37.tmp"; chmod 644 "$dst.p37.tmp"
  [ "$(sha256sum "$dst.p37.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
  php -l "$dst.p37.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
done
for f in $MODIFIED; do mv -f "$APP_ROOT/$f.p37.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p37_df" && sha256sum -c --quiet "$HOME/.p37_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p37_df") && echo "installed files = package (mode 644)" || { echo "STOPPED: the installed backend is not the package — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_AFTER" ] && echo "routes.php = P37 (${ROUTES_AFTER:0:8}…)" || { echo "STOPPED: routes.php is not the P37 file — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
echo "waiting until $CHECK_ROUTES answer 401 in $ROUTE_ROUNDS consecutive rounds, every $ROUTE_INTERVAL s, timeout $ROUTE_TIMEOUT s…"
t0=$(date +%s); streak=0; rounds=0; lastbad=""
while :; do
  rounds=$((rounds+1)); bad="$(routes_401)"
  if [ -z "$bad" ]; then streak=$((streak+1)); else
    streak=0; if [ "$bad" != "$lastbad" ]; then echo "  round $rounds ($(( $(date +%s) - t0 )) s): not ready:$bad"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; lastbad="$bad"; fi
  fi
  [ "$streak" -ge "$ROUTE_ROUNDS" ] && { echo "all checked routes answered 401 in $ROUTE_ROUNDS consecutive rounds (round $rounds, $(( $(date +%s) - t0 )) s after install)"; break; }
  [ $(( $(date +%s) - t0 )) -ge "$ROUTE_TIMEOUT" ] && { echo "STOPPED: routes not consistently 401 within $ROUTE_TIMEOUT s (last:${bad:- none}). Deployment failure: bash tools/9_rollback.sh $BK --check, then bash tools/9_rollback.sh $BK only if it passes" >&2; exit 6; }
  sleep "$ROUTE_INTERVAL"
done
echo "read-only functional check of the installed code:"
code_check || { echo "STOPPED: the installed code does not answer as P37 must (above). Deployment failure: bash tools/9_rollback.sh $BK --check, then the rollback only if it passes" >&2; exit 6; }
echo "backend installed and verified"
