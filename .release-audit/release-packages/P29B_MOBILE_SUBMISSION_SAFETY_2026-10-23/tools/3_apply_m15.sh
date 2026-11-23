#!/usr/bin/env bash
# P29b STEP 3 — APPLY MIGRATION M15 (after STEP 1 ALL PASS and STEP 2 printed a verified backup). Additive: one nullable
# column + one unique index (tenant_id, submission_key) on orders, the same on retailers. No existing row changes (checked:
# row counts and a fingerprint of every existing order/retailer before = after). Re-runnable. The P29a code still running
# at this point never names the column, so it keeps working unchanged.
#   bash tools/3_apply_m15.sh <backup-dir>
set -euo pipefail
. "$(dirname "$0")/_p29b.sh"
BK="${1:?usage: 3_apply_m15.sh <backup dir>}"
(cd "$BK" && sha256sum -c --quiet BACKUP_SHA256SUMS) || { echo "REFUSED: run tools/2_backup_before_release.sh first (backup does not verify)" >&2; exit 2; }
FILE="$PKG/migrations/$M15.sql"
EXPECT="$(cut -d' ' -f1 "$PKG/migrations/M15.sha256")"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$EXPECT" ] || { echo "REFUSED: migration file checksum mismatch" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
# Fingerprint of every existing row last changed before M15 starts (T0): ALTER TABLE never touches updated_at, so these must
# come out identical. Rows created or updated by normal use during the run are after T0 and are left out of the comparison.
T0="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT UTC_TIMESTAMP(3)")"
FP="SET SESSION group_concat_max_len = 1073741824; SET time_zone = '+00:00';
  SELECT CONCAT_WS(' ',
    (SELECT COUNT(*) FROM orders WHERE updated_at < '$T0'), (SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',id,order_number,status,total_amount,updated_at,deleted_at) ORDER BY id SEPARATOR ',')) FROM orders WHERE updated_at < '$T0'),
    (SELECT COUNT(*) FROM retailers WHERE updated_at < '$T0'), (SELECT MD5(GROUP_CONCAT(CONCAT_WS('|',id,code,shop_name,updated_at,deleted_at) ORDER BY id SEPARATOR ',')) FROM retailers WHERE updated_at < '$T0'))"
sleep 1
before="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$FP")"
echo "applying M15 (${EXPECT:0:16}…) to $DB at $(date -u +%H:%M:%SZ)"
{ cat "$FILE"; echo "INSERT INTO schema_migrations (filename, applied_at, verified_at, verified_via, notes)
    SELECT '$M15.sql', UTC_TIMESTAMP(3), UTC_TIMESTAMP(3), 'production execution (lock_wait_timeout=10) + 3_apply_m15.sh post-check (P29b)', 'sha256 $EXPECT'
    FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM schema_migrations WHERE filename = '$M15.sql');"; } | "$CLIENT" --defaults-extra-file="$CNF" "$DB" > /dev/null
after="$("$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "$FP")"
[ "$before" = "$after" ] && echo "existing orders/retailers unchanged (rows last changed before $T0 UTC: counts + fingerprint identical)" || { echo "STOPPED: existing rows (last changed before $T0) differ before/after M15 — investigate before continuing" >&2; exit 6; }
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "
  SELECT CONCAT('submission_key columns: ', COUNT(*)) FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'submission_key' AND table_name IN ('orders','retailers') AND is_nullable = 'YES';
  SELECT CONCAT('unique index columns: ', COUNT(*)) FROM information_schema.statistics WHERE table_schema = DATABASE() AND non_unique = 0 AND index_name IN ('uq_orders_submission','uq_retailers_submission');
  SELECT CONCAT('rows carrying a key: ', (SELECT COUNT(*) FROM orders WHERE submission_key IS NOT NULL) + (SELECT COUNT(*) FROM retailers WHERE submission_key IS NOT NULL));
  SELECT CONCAT('loading-gate triggers: ', COALESCE(GROUP_CONCAT(trigger_name ORDER BY trigger_name), '-')) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_orders_loading_gate','trg_vp_loading_gate');
  SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: submission_key columns 2 · unique index columns 4 · rows carrying a key 0 · loading-gate triggers trg_orders_loading_gate,trg_vp_loading_gate · ledger total 34"
