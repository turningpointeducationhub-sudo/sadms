#!/usr/bin/env bash
# P28b SCHEMA ROLLBACK (optional, only after tools/9_rollback.sh) — removes M12. The rollback SQL itself refuses once
# any P28b record exists (expected returns, damaged records, receipts with a batch or godown, or a trip completed under
# P28b): those are business records and stay. Restores the pre-M12 definition exactly and deletes the ledger row.
#   bash tools/9b_rollback_m12.sh
set -euo pipefail
APP_ROOT="${APP_ROOT:-$HOME/domains/sadms.shop}"
PKG="$(cd "$(dirname "$0")/.." && pwd)"
FILE="$PKG/migrations/2026_10_13_trip_return_expectations.ROLLBACK.sql"
[ "$(sha256sum "$FILE" | cut -d' ' -f1)" = "$(cut -d' ' -f1 "$PKG/migrations/M12_ROLLBACK.sha256")" ] || { echo "REFUSED: rollback file checksum mismatch" >&2; exit 2; }
BASE="$(sed -n 's#  \./src/routes.php$##p' "$PKG/backend/BASELINE_FILES.sha256")"
[ "$(sha256sum "$APP_ROOT/src/routes.php" | cut -d' ' -f1)" = "$BASE" ] || { echo "REFUSED: run tools/9_rollback.sh first (P28b code is still installed)" >&2; exit 2; }
envval() { grep -E "^$1=" "$APP_ROOT/.env" | tail -1 | cut -d= -f2- | sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//' -e "s/^[\"']//" -e "s/[\"']\$//"; }
umask 077; CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
{ echo "[client]"; echo "host=$(envval DB_HOST)"; p="$(envval DB_PORT)"; [ -n "$p" ] && echo "port=$p"; echo "user=$(envval DB_USER)"; echo "password=$(envval DB_PASS)"; [ "${SIM_SKIP_SSL:-0}" = 1 ] && echo "skip-ssl"; } > "$CNF"
CLIENT="$(command -v mariadb || command -v mysql)"
"$CLIENT" --defaults-extra-file="$CNF" "$(envval DB_NAME)" < "$FILE"
"$CLIENT" --defaults-extra-file="$CNF" -N "$(envval DB_NAME)" -e "SELECT CONCAT('trip_return_expectations: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_return_expectations'; SELECT CONCAT('trip_reconciliation_control: ', COUNT(*)) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'trip_reconciliation_control'; SELECT CONCAT('ledger total: ', COUNT(*)) FROM schema_migrations;"
echo "EXPECTED: trip_return_expectations 0 · trip_reconciliation_control 0 · ledger total 30"
