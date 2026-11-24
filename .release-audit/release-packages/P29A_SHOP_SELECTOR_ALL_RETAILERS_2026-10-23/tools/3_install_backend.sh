#!/usr/bin/env bash
# P29a STEP 3 — INSTALL THE BACKEND (after STEP 2). Replaces exactly two P29 files — ShopOrderReportService first (the P29
# controller keeps working with it: only a method is added), then ShopOrderReportController — each staged, checksum-verified,
# syntax-checked and set to mode 644 before its atomic rename. routes.php is NOT touched (verified before and after). No
# migration, no data change. Then all four report routes must answer 401 (signed out) in ROUTE_ROUNDS (5) consecutive rounds,
# ROUTE_INTERVAL (2) s apart; any other answer resets the count and is printed with evidence; ROUTE_TIMEOUT (180) s without
# that = exit 6 = deployment failure → tools/9_rollback.sh <backup dir> --check, then the rollback only if the check passes.
#   bash tools/3_install_backend.sh
set -euo pipefail
. "$(dirname "$0")/_p29a.sh"
SRC="$PKG/backend/files"
ORDER="$MODIFIED"
cleanup() { for f in $ORDER; do rm -f "${APP_ROOT:?}/${f:?}.p29a.tmp"; done; }
trap cleanup EXIT
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
if [ "${1:-}" != "--verify-only" ]; then
  ls -d "$HOME"/sadms_release_backups/pre_p29a_* >/dev/null 2>&1 || { echo "REFUSED: run tools/2_backup_before_release.sh first" >&2; exit 2; }
  while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the P29 baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
  [ "$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P28d + P29 state" >&2; exit 2; }
  for f in $ORDER; do
    dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p29a.tmp"; chmod 644 "$dst.p29a.tmp"
    [ "$(sha256sum "$dst.p29a.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
    php -l "$dst.p29a.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
  done
  for f in $ORDER; do mv -f "$APP_ROOT/$f.p29a.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
fi
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p29a_df" && sha256sum -c --quiet "$HOME/.p29a_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p29a_df") && echo "installed files = package (mode 644)" || { echo "REFUSED: the installed backend is not the package" >&2; exit 2; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && echo "routes.php unchanged (05dd55a2…)" || { echo "STOPPED: routes.php is not 05dd55a2 — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
echo "waiting until ALL FOUR report routes answer 401 (signed out) in $ROUTE_ROUNDS consecutive rounds, every $ROUTE_INTERVAL s, timeout $ROUTE_TIMEOUT s…"
t0=$(date +%s); streak=0; rounds=0; lastbad=""
while :; do
  rounds=$((rounds+1)); bad=""
  for r in $P29_ROUTES; do c=$(http_code "$SITE_URL/api/v1$r"); [ "$c" = 401 ] || bad="$bad $r=$c"; done
  if [ -z "$bad" ]; then streak=$((streak+1)); else
    [ "$streak" -gt 0 ] && echo "  round $rounds: streak reset after $streak good round(s)"
    streak=0; if [ "$bad" != "$lastbad" ]; then echo "  round $rounds ($(( $(date +%s) - t0 )) s): not ready:$bad"; for x in $bad; do http_diag "$SITE_URL/api/v1${x%%=*}"; done; lastbad="$bad"; fi
  fi
  [ "$streak" -ge "$ROUTE_ROUNDS" ] && { echo "all four report routes answered 401 in $ROUTE_ROUNDS consecutive rounds (round $rounds, $(( $(date +%s) - t0 )) s after install)"; exit 0; }
  [ $(( $(date +%s) - t0 )) -ge "$ROUTE_TIMEOUT" ] && { echo "STOPPED: the report routes were not consistently answering 401 within $ROUTE_TIMEOUT s (last:${bad:- none}). This is a deployment failure: run  bash tools/9_rollback.sh <backup dir> --check  and, only if it passes,  bash tools/9_rollback.sh <backup dir>" >&2; exit 6; }
  sleep "$ROUTE_INTERVAL"
done
