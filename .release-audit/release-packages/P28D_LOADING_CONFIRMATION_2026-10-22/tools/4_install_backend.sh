#!/usr/bin/env bash
# P28d STEP 4 — SWITCH THE LOADING GATE ON, THEN INSTALL THE BACKEND (only after STEP 3, M14).
#  1. Records the loading gate's go-live (trip_reconciliation_control.loading_gate_go_live_at, once, logged). From this moment
#     the DATABASE refuses (M14 triggers trg_vp_loading_gate / trg_orders_loading_gate) every dispatch of a vehicle plan without
#     a current Matched loading check written in the same statement — whatever PHP code a web worker is running: a stale
#     opcache entry, or a request that was already running, uses P28c code that never writes that evidence, so its whole
#     dispatch is rolled back. Fail-closed: until the new code answers, plan dispatch is refused (orders on no vehicle plan,
#     deliveries, receipts and every other action are unaffected).
#  2. Installs two new files, then the six replaced files, routes.php LAST, each staged, checksum-verified, syntax-checked
#     and set to mode 644 before its atomic rename.
#  3. Waits until the web server answers with the new code (P28d route 401). If it does not within 60 s the tool stops with
#     the gate ON: retry the check with  bash tools/4_install_backend.sh --verify-only  or roll back with tools/9_rollback.sh.
# Plans already dispatched stay "Loading not recorded". This tool never creates an emergency bypass window.
#   bash tools/4_install_backend.sh
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
SRC="$PKG/backend/files"
ORDER="$NEW_FILES $MODIFIED"
cleanup() { for f in $ORDER; do rm -f "${APP_ROOT:?}/${f:?}.p28d.tmp"; done; }
(cd "$SRC" && sha256sum -c --quiet ../DEPLOY_FILES.sha256) || { echo "REFUSED: package backend checksum mismatch" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "${CNF:?}"; cleanup' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
[ "$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM schema_migrations WHERE filename = '$M14.sql'")" = 1 ] || { echo "REFUSED: run tools/3_apply_m14.sh first (M14 not found)" >&2; exit 2; }
[ "$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_vp_loading_gate','trg_orders_loading_gate')")" = 2 ] || { echo "REFUSED: the M14 loading-gate triggers are missing" >&2; exit 2; }
if [ "${1:-}" != "--verify-only" ]; then
  while read -r want file; do f="${file#./}"; [ "$(sha256sum "$APP_ROOT/$f" | cut -d' ' -f1)" = "$want" ] || { echo "REFUSED: live $f is not the expected baseline" >&2; exit 2; }; done < "$PKG/backend/BASELINE_FILES.sha256"
  for f in $NEW_FILES; do [ ! -e "$APP_ROOT/$f" ] || { echo "REFUSED: $f already exists" >&2; exit 2; }; done
  for f in $ORDER; do
    dst="$APP_ROOT/$f"; cp "$SRC/$f" "$dst.p28d.tmp"; chmod 644 "$dst.p28d.tmp"
    [ "$(sha256sum "$dst.p28d.tmp" | cut -d' ' -f1)" = "$(sha256sum "$SRC/$f" | cut -d' ' -f1)" ] || { echo "copy mismatch: $f" >&2; exit 3; }
    php -l "$dst.p28d.tmp" >/dev/null || { echo "php -l failed: $f" >&2; exit 3; }
  done
  # 1. gate ON first (fail-closed), 2. then the files
  "$CLIENT" --defaults-extra-file="$CNF" "$DB" -e "
    INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via)
      SELECT 'loading_gate_go_live_at', NULL, DATE_FORMAT(UTC_TIMESTAMP(3), '%Y-%m-%d %H:%i:%s.%f'), 'P28d install: loading check required before dispatch from now on (database-enforced)', 'tools/4_install_backend.sh (P28d)'
        FROM trip_reconciliation_control WHERE id = 1 AND loading_gate_go_live_at IS NULL;
    UPDATE trip_reconciliation_control SET loading_gate_go_live_at = UTC_TIMESTAMP(3) WHERE id = 1 AND loading_gate_go_live_at IS NULL;"
  echo "loading gate ON at $("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT loading_gate_go_live_at FROM trip_reconciliation_control WHERE id = 1") UTC (database-enforced from now on)"
  for f in $ORDER; do mv -f "$APP_ROOT/$f.p28d.tmp" "$APP_ROOT/$f"; echo "installed $f $(date -u +%H:%M:%SZ)"; done
fi
(cd "$APP_ROOT" && sed 's#  \./#  #' "$PKG/backend/DEPLOY_FILES.sha256" > "$HOME/.p28d_df" && sha256sum -c --quiet "$HOME/.p28d_df" >/dev/null 2>&1 && rm -f "${HOME:?}/.p28d_df") && echo "installed files = package (mode 644)" || { echo "REFUSED: the installed backend is not the package" >&2; exit 2; }
echo "waiting until the web server answers with the new code (PHP opcache revalidation)…"
c=000; for i in $(seq 1 60); do c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks"); [ "$c" = 401 ] && break; sleep 1; done
[ "$c" = 401 ] || { echo "STOPPED: the new P28d route does not answer yet (HTTP $c). The loading gate is ON, so plan dispatch stays refused by the database (fail-closed). Retry: bash tools/4_install_backend.sh --verify-only  — or roll back: bash tools/9_rollback.sh <backup dir>" >&2; exit 6; }
echo "new code answering after ${i} s · bypass windows: $("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT COUNT(*) FROM loading_gate_bypass_windows") (must be 0)"
