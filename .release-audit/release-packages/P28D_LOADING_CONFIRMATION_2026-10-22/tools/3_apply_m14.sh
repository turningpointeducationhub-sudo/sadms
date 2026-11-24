#!/usr/bin/env bash
# P28d STEP 3 — APPLY MIGRATION M14 (after STEP 1 ALL PASS and STEP 2 printed a verified backup). Additive: three tables,
# six vehicle_plans columns, one control-row column, LOADED_CONFIRMED appended to quantity_basis. It does NOT switch the
# loading gate on (step 4 does, after the backend is installed) and creates no bypass window. Re-runnable. The P28c code
# still running at this point ignores everything M14 adds.
#   bash tools/3_apply_m14.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
BK="${1:?usage: 3_apply_m14.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: run tools/2_backup_before_release.sh first (backup does not verify)" >&2; exit 2; }
FILE="$PKG/migrations/$M14.sql"
EXPECT="$(cut -d' ' -f1 "$PKG/migrations/M14.sha256")"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$EXPECT" ] || { echo "REFUSED: migration file checksum mismatch" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
echo "applying M14 (${EXPECT:0:16}…) to $DB"
{ cat "$FILE"; echo "INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
    SELECT '$M14.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'production execution (lock_wait_timeout=10) + 3_apply_m14.sh post-check (P28d)', 'sha256 $EXPECT'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM schema_migrations WHERE filename = '$M14.sql');"; } | "$CLIENT" --defaults-extra-file="$CNF" "$DB" > /dev/null
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "
  SELECT CONCAT('new tables: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('vehicle_plan_loading_checks','vehicle_plan_loading_check_lines','loading_gate_bypass_windows');
  SELECT CONCAT('new columns: ', COUNT(*)) FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name = 'vehicle_plans' AND column_name IN ('content_version','loading_evidence','dispatch_loading_check_id','dispatch_bypass_window_id','dispatch_idempotency_key','dispatch_request_fingerprint')) OR (table_name = 'trip_reconciliation_control' AND column_name = 'loading_gate_go_live_at'));
  SELECT CONCAT('quantity_basis has LOADED_CONFIRMED: ', column_type LIKE '%LOADED_CONFIRMED%') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations' AND column_name = 'quantity_basis';
  SELECT CONCAT('existing plans unchanged: ', COUNT(*), ' (with loading evidence ', COALESCE(SUM(loading_evidence IS NOT NULL), 0), ', version <> 0 ', COALESCE(SUM(content_version <> 0), 0), ')') FROM vehicle_plans;
  SELECT CONCAT('loading gate: ', COALESCE(loading_gate_go_live_at, 'off')) FROM trip_reconciliation_control WHERE id = 1;
  SELECT CONCAT('loading-gate triggers: ', COALESCE(GROUP_CONCAT(trigger_name ORDER BY trigger_name), '-')) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table IN ('vehicle_plans','orders');
  SELECT CONCAT('bypass windows: ', COUNT(*)) FROM loading_gate_bypass_windows;
  SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: new tables 3 · new columns 7 · LOADED_CONFIRMED 1 · existing plans unchanged (0 / 0) · loading-gate triggers trg_orders_loading_gate,trg_vp_loading_gate (inactive while the gate is off) · loading gate off · bypass windows 0 · ledger total 33"
