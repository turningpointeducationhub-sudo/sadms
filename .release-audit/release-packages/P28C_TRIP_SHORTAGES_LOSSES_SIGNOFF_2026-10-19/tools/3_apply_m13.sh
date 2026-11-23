#!/usr/bin/env bash
# P28c STEP 3 — APPLY MIGRATION M13 (after STEP 1 ALL PASS and STEP 2 printed a verified backup). Additive: six tables, four
# nullable columns, RETURN_CORRECTION appended to stock_movements.type, one trigger. Re-runnable. The P28b code still
# running at this point ignores everything M13 adds.
#   bash tools/3_apply_m13.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
BK="${1:?usage: 3_apply_m13.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: run tools/2_backup_before_release.sh first (backup does not verify)" >&2; exit 2; }
FILE="$PKG/migrations/$M13.sql"
EXPECT="$(cut -d' ' -f1 "$PKG/migrations/M13.sha256")"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$EXPECT" ] || { echo "REFUSED: migration file checksum mismatch" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
echo "applying M13 (${EXPECT:0:16}…) to $DB"
{ cat "$FILE"; echo "INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
    SELECT '$M13.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'production execution (lock_wait_timeout=10) + 3_apply_m13.sh post-check (P28c)', 'sha256 $EXPECT'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM schema_migrations WHERE filename = '$M13.sql');"; } | "$CLIENT" --defaults-extra-file="$CNF" "$DB" > /dev/null
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "
  SELECT CONCAT('new tables: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('trip_return_shortages','trip_shortage_withdrawals','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections');
  SELECT CONCAT('new columns: ', COUNT(*)) FROM information_schema.columns WHERE table_schema = DATABASE() AND ((table_name = 'delivery_rejection_returns' AND column_name IN ('shortage_id','correction_movement_id')) OR (table_name = 'vehicle_plans' AND column_name IN ('stock_reconciled_at','stock_reconciled_by_user_id')));
  SELECT CONCAT('stock_movements.type has RETURN_CORRECTION: ', column_type LIKE '%RETURN_CORRECTION%') FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'stock_movements' AND column_name = 'type';
  SELECT CONCAT('triggers on delivery_rejection_returns: ', GROUP_CONCAT(trigger_name ORDER BY action_order)) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND event_object_table = 'delivery_rejection_returns';
  SELECT CONCAT('existing return records unchanged: ', COUNT(*), ' (shortage_id set on ', COALESCE(SUM(shortage_id IS NOT NULL), 0), ')') FROM delivery_rejection_returns;
  SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: new tables 6 · new columns 4 · RETURN_CORRECTION 1 · triggers trg_drr_source_id,trg_drr_loss_needs_shortage · shortage_id set on 0 · ledger total 32"
