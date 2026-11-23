#!/usr/bin/env bash
# P29b STEP 4 — INSTALL THE BACKEND (after STEP 3). Replaces exactly three P29a files — OrderService, then OrderController,
# then RetailerController — each staged, checksum-verified, syntax-checked and set to mode 644 before its atomic rename.
# routes.php is NOT touched (verified). Requires M15 (the new code stores the key only when a page sends one; the P29a
# frontend still live at this point sends none, so it behaves exactly as before). Then POST /orders, POST /retailers, the
# P29 report and the P28d loading-check route must answer 401 (signed out) in ROUTE_ROUNDS (5) consecutive rounds,
# ROUTE_INTERVAL (2) s apart; ROUTE_TIMEOUT (180) s without that = exit 6 = deployment failure → guarded rollback (MANIFEST §6).
#   bash tools/4_install_backend.sh
set -euo pipefail
. "$(dirname "$0")/_p29b.sh"
SRC="$PKG/backend/files"
cleanup() { for f in $MODIFIED; do rm -f "${APP_ROOT:?}/${f:?}.p29b.tmp"; done; }
trap cleanup EXIT
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
if [ "${1:-}" != "--verify-only" ]; then
  ls -d "$HOME"/sadms_release_backups/pre_p29b_* >/dev/null 2>&1 || { echo "REFUSED: run tools/2_backup_before_release.sh first" >&2; exit 2; }
  CNF="$(dbcnf)"; CLIENT="$(command -v mariadb || command -v mysql)"
  m15=$("$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT COUNT(*) FROM schema_migrations WHERE filename = '$M15.sql'"); rm -f "${CNF:?}"
  [ "$m15" = 1 ] || { echo "REFUSED: run tools/3_apply_m15.sh first (M15 not in the ledger)" >&2; exit 2; }
  while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the P29a baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
  [ "$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256")" = 0 ] || { echo "REFUSED: live src/ is not the deployed P28d + P29 + P29a state" >&2; exit 2; }
  for f in $MODIFIED; do
    dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p29b.tmp"; chmod 644 "$dst.p29b.tmp"
    [ "$(sha256sum "$dst.p29b.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
    php -l "$dst.p29b.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
  done
  for f in $MODIFIED; do mv -f "$APP_ROOT/$f.p29b.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
fi
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p29b_df" && sha256sum -c --quiet "$HOME/.p29b_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p29b_df") && echo "installed files = package (mode 644)" || { echo "REFUSED: the installed backend is not the package" >&2; exit 2; }
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$ROUTES_SHA" ] && echo "routes.php unchanged (05dd55a2…)" || { echo "STOPPED: routes.php is not 05dd55a2 — deployment failure (rollback per MANIFEST §6)" >&2; exit 6; }
echo "waiting until POST /orders, POST /retailers, the report and loading-check routes answer 401 in $ROUTE_ROUNDS consecutive rounds, every $ROUTE_INTERVAL s, timeout $ROUTE_TIMEOUT s…"
t0=$(date +%s); streak=0; rounds=0; lastbad=""
while :; do
  rounds=$((rounds+1)); bad="$(routes_401)"
  if [ -z "$bad" ]; then streak=$((streak+1)); else
    [ "$streak" -gt 0 ] && echo "  round $rounds: streak reset after $streak good round(s)"
    streak=0; [ "$bad" != "$lastbad" ] && { echo "  round $rounds ($(( $(date +%s) - t0 )) s): not ready:$bad"; lastbad="$bad"; }
  fi
  [ "$streak" -ge "$ROUTE_ROUNDS" ] && { echo "all checked routes answered 401 in $ROUTE_ROUNDS consecutive rounds (round $rounds, $(( $(date +%s) - t0 )) s after install)"; exit 0; }
  [ $(( $(date +%s) - t0 )) -ge "$ROUTE_TIMEOUT" ] && { echo "STOPPED: routes not consistently 401 within $ROUTE_TIMEOUT s (last:${bad:- none}). Deployment failure: bash tools/9_rollback.sh <backup dir> --check, then bash tools/9_rollback.sh <backup dir> only if it passes" >&2; exit 6; }
  sleep "$ROUTE_INTERVAL"
done
