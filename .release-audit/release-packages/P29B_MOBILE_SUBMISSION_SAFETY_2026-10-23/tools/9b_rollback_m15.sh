#!/usr/bin/env bash
# P29b SCHEMA ROLLBACK (optional, only after tools/9_rollback.sh) — removes M15: the two unique indexes and the two
# submission_key columns, and its ledger row. No order or retailer value changes (the keys are retry tokens only).
# Refuses while P29b code is installed (it would fail without the columns once a page sends a key).
#   bash tools/9b_rollback_m15.sh
set -euo pipefail
. "$(dirname "$0")/_p29b.sh"
FILE="$PKG/migrations/$M15.ROLLBACK.sql"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$PKG/migrations/M15_ROLLBACK.sha256")" ] || { echo "REFUSED: rollback file checksum mismatch" >&2; exit 2; }
grep -q 'function findSubmission' "$APP_ROOT/src/Domain/OrderService.php" && { echo "REFUSED: run tools/9_rollback.sh first (P29b code is still installed)" >&2; exit 2; }
grep -q 'function findSubmission' "$APP_ROOT/src/Http/Controllers/RetailerController.php" && { echo "REFUSED: run tools/9_rollback.sh first (P29b code is still installed)" >&2; exit 2; }
CNF="$(dbcnf)"; trap 'rm -f "${CNF:?}"' EXIT; CLIENT="$(command -v mariadb || command -v mysql)"; DB="$(envval DB_NAME)"
"$CLIENT" --defaults-extra-file="$CNF" "$DB" < "$FILE"
"$CLIENT" --defaults-extra-file="$CNF" "$DB" -e "DELETE FROM schema_migrations WHERE filename = '$M15.sql'"
"$CLIENT" --defaults-extra-file="$CNF" -N "$DB" -e "SELECT CONCAT('submission_key columns: ', COUNT(*)) FROM information_schema.columns WHERE table_schema = DATABASE() AND column_name = 'submission_key' AND table_name IN ('orders','retailers'); SELECT CONCAT('loading-gate triggers: ', COUNT(*)) FROM information_schema.triggers WHERE trigger_schema = DATABASE() AND trigger_name IN ('trg_vp_loading_gate','trg_orders_loading_gate'); SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: submission_key columns 0 · loading-gate triggers 2 · ledger total 33"
