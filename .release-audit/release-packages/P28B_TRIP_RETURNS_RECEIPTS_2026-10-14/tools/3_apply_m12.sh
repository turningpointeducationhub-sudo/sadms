#!/usr/bin/env bash
# P28b STEP 3 — APPLY MIGRATION M12 (only after STEP 1 = ALL PASS and STEP 2 printed a backup directory).
#   bash tools/3_apply_m12.sh
# New table trip_return_expectations; delivery_rejection_returns gains trip_return_expectation_id, source_id,
# receiving_godown_id, receipt_batch_id (+ checks, the widened unique key, disposition DAMAGED_RECEIVED) and the
# trg_drr_source_id trigger; vehicle_plans gains trip_returns_recorded_at. No existing value is changed except filling the
# new source_id column of existing return records with their attempt-line id. Re-runnable (every step checks first).
# The P28a code still running at this point keeps working on the new schema (the trigger fills source_id).
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
FILE="$PKG/migrations/2026_10_13_trip_return_expectations.sql"
EXPECT="$(cut -d' ' -f1 "$PKG/migrations/M12.sha256")"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$EXPECT" ] || { echo "REFUSED: migration file checksum mismatch" >&2; exit 2; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
DB_NAME="$(envval DB_NAME)"
umask 077; CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"   # SIM_SKIP_SSL: local rehearsal only
CLIENT="$(command -v mariadb || command -v mysql)"
echo "applying M12 (${EXPECT:0:16}…) to $DB_NAME"
{ cat "$FILE";
  echo "INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
        SELECT '2026_10_13_trip_return_expectations.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3),
               'production execution (lock_wait_timeout=10) + 3_apply_m12.sh post-check (P28b)', 'sha256 $EXPECT'
        FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM schema_migrations WHERE filename = '2026_10_13_trip_return_expectations.sql');"
} | "$CLIENT" --defaults-extra-file="$CNF" "$DB_NAME"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB_NAME" -e "
  SELECT CONCAT('table trip_return_expectations: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations';
  SELECT CONCAT('new columns: ', COUNT(*)) FROM information_schema.columns WHERE table_schema = DATABASE()
     AND ((table_name = 'delivery_rejection_returns' AND column_name IN ('trip_return_expectation_id','source_id','receiving_godown_id','receipt_batch_id'))
       OR (table_name = 'vehicle_plans' AND column_name = 'trip_returns_recorded_at'));
  SELECT CONCAT('unique key uq_drr_idem_source columns: ', COUNT(*)) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'delivery_rejection_returns' AND index_name = 'uq_drr_idem_source';
  SELECT CONCAT('trigger trg_drr_source_id: ', COUNT(*)) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name = 'trg_drr_source_id';
  SELECT CONCAT('records with source_id filled: ', COALESCE(SUM(source_id IS NOT NULL), 0), ' of ', COUNT(*)) FROM delivery_rejection_returns;
  SELECT CONCAT('control row: go-live ', COALESCE(go_live_at, 'not recorded'), ', writes ', writes_mode, ', legacy exception ', legacy_cancel_exception) FROM trip_reconciliation_control WHERE id = 1;
  SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: table 1 · new columns 5 · unique key columns 4 · trigger 1 · every record filled · control row: go-live not recorded, writes ACTIVE, legacy exception DISABLED · ledger total 31"
