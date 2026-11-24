#!/usr/bin/env bash
# P28c SCHEMA ROLLBACK (optional, only after tools/9_rollback.sh) — removes M13. The SQL itself refuses once any P28c record
# or RETURN_CORRECTION movement exists.
#   bash tools/9b_rollback_m13.sh
set -euo pipefail
. "$(dirname "$0")/_p28c.sh"
FILE="$PKG/migrations/$M13.ROLLBACK.sql"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$PKG/migrations/M13_ROLLBACK.sha256")" ] || { echo "REFUSED: rollback file checksum mismatch" >&2; exit 2; }
[ ! -e "$APP_ROOT/src/Domain/TripReconciliationActionsService.php" ] || { echo "REFUSED: run tools/9_rollback.sh first (P28c code is still installed)" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "$CNF"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"
"$CLIENT" --defaults-extra-file="$CNF" "$(envval DB_NAME)" < "$FILE"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT CONCAT('P28c tables: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('trip_return_shortages','trip_shortage_withdrawals','trip_loss_recoveries','damaged_goods_decisions','trip_reconciliation_signoffs','trip_reconciliation_corrections'); SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: P28c tables 0 · ledger total 31"
