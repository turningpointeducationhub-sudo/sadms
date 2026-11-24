#!/usr/bin/env bash
# P28d CODE ROLLBACK — ONLY while ZERO P28d records exist (no loading check, no bypass window, no confirmed or bypassed
# dispatch, no expected return recorded on confirmed loading); no override. Switches the loading gate off (logged), then
# restores the six P28c files and the previous index.html from the step-2 backup and removes the two new files. M14 stays
# (tools/9b_rollback_m14.sh). Once any P28d record exists: keep P28d and fix forward — see RECOVERY.md (the emergency
# bypass, tools/7_loading_bypass.sh, is the owner-authorised way to keep dispatching meanwhile).
#   bash tools/9_rollback.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
BK="${1:?usage: 9_rollback.sh <backup dir>}"
CNF="$(dbcnf)"; trap 'rm -f "${CNF:?}"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
recs="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$P28D_RECORDS_SQL")"
echo "P28d records: $recs"
[ "$recs" = 0 ] || { echo "REFUSED: P28d records exist (loading checks, bypass windows or confirmed dispatches). Keep P28d and fix forward (RECOVERY.md)." >&2; exit 4; }
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: backup checksum mismatch" >&2; exit 2; }
is_old_index "$(h16 "$BK/index.html.bak_before_p28d")" || { echo "REFUSED: backup index is neither the P28c nor the P28c1 build" >&2; exit 2; }
"$CLIENT" --defaults-extra-file="$CNF" "$DB" -e "
  INSERT INTO trip_reconciliation_control_log (field, old_value, new_value, note, changed_via)
    SELECT 'loading_gate_go_live_at', DATE_FORMAT(loading_gate_go_live_at, '%Y-%m-%d %H:%i:%s.%f'), NULL, 'P28d rolled back (no P28d records): loading gate off', 'tools/9_rollback.sh (P28d)'
      FROM trip_reconciliation_control WHERE id = 1 AND loading_gate_go_live_at IS NOT NULL;
  UPDATE trip_reconciliation_control SET loading_gate_go_live_at = NULL WHERE id = 1;"
echo "loading gate off"
cp "$BK/index.html.bak_before_p28d" "$PUB/index.html.rb.tmp"; chmod 644 "$PUB/index.html.rb.tmp"; mv -f "$PUB/index.html.rb.tmp" "$PUB/index.html"
echo "index.html -> $(h16 "$PUB/index.html")… (as before P28d)"
for f in src/routes.php src/Http/Controllers/VehiclePlanController.php src/Http/Controllers/TripStockReconciliationController.php src/Domain/TripStockReconciliationService.php src/Domain/VehiclePlanService.php src/Domain/OrderService.php; do
  cp "$BK/replaced_files/$f" "$APP_ROOT/$f.rb.tmp"; chmod 644 "$APP_ROOT/$f.rb.tmp"; php -l "$APP_ROOT/$f.rb.tmp" >/dev/null; mv -f "$APP_ROOT/$f.rb.tmp" "$APP_ROOT/$f"; echo "restored $f"
done
for f in $NEW_FILES; do mkdir -p "$BK/removed_by_rollback/$(dirname "$f")"; mv -f "$APP_ROOT/$f" "$BK/removed_by_rollback/$f"; echo "removed $f (kept in the backup directory)"; done
n=$(src_diff "$PKG/backend/EXPECTED_PRODUCTION_SRC.sha256"); [ "$n" = 0 ] || { echo "FAILED: src/ is not the P28c state ($n differences)" >&2; exit 5; }
c=000; for i in $(seq 1 60); do c=$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$SITE_URL/api/v1/vehicle-plans/00000000-0000-4000-8000-000000000000/loading-checks"); [ "$c" = 404 ] && break; sleep 1; done
[ "$c" = 404 ] && { echo "web server answering with the P28c code after ${i} s; waiting 10 s more for every restored file"; sleep 10; } || echo "WARNING: the P28d route still answers (HTTP $c) — check again in a minute"
echo "Rolled back to P28c (src/ = P28c, 100 files; frontend as before P28d). M14 left in place (tools/9b_rollback_m14.sh)."
