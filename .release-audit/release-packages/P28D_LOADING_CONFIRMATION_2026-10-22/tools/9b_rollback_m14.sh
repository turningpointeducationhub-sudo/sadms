#!/usr/bin/env bash
# P28d SCHEMA ROLLBACK (optional, only after tools/9_rollback.sh) — removes M14. The SQL itself refuses once any loading
# check, bypass window, confirmed/bypassed dispatch or LOADED_CONFIRMED expectation exists, and while the gate is on.
#   bash tools/9b_rollback_m14.sh
set -euo pipefail
. "$(dirname "$0")/_p28d.sh"
FILE="$PKG/migrations/$M14.ROLLBACK.sql"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$PKG/migrations/M14_ROLLBACK.sha256")" ] || { echo "REFUSED: rollback file checksum mismatch" >&2; exit 2; }
[ ! -e "$APP_ROOT/src/Domain/TripLoadingService.php" ] || { echo "REFUSED: run tools/9_rollback.sh first (P28d code is still installed)" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "${CNF:?}"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"
"$CLIENT" --defaults-extra-file="$CNF" "$(envval DB_NAME)" < "$FILE"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT CONCAT('P28d tables: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('vehicle_plan_loading_checks','vehicle_plan_loading_check_lines','loading_gate_bypass_windows'); SELECT CONCAT('loading-gate triggers: ', COUNT(*)) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_vp_loading_gate','trg_orders_loading_gate'); SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: P28d tables 0 · loading-gate triggers 0 · ledger total 32"
